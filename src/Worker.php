<?php


namespace EasySwoole\Task;


use EasySwoole\Component\Process\Socket\AbstractUnixProcess;
use EasySwoole\Task\AbstractInterface\TaskInterface;
use EasySwoole\Task\Internal\Deadline;
use Swoole\Atomic\Long;
use Swoole\Coroutine\Socket;
use Swoole\Table;

class Worker extends AbstractUnixProcess
{
    private const ERROR_RESPONSE_TIMEOUT = 0.05;

    protected int $workerIndex;
    /**
     * @var Table
     */
    protected Table $infoTable;
    /** @var Long */
    protected Long $taskIdAtomic;
    /**
     * @var Config
     */
    protected Config $taskConfig;
    private ?int $previousUmask = null;

    public function run($arg): void
    {
        $this->workerIndex = $arg['workerIndex'];
        $this->infoTable = $arg['infoTable'];
        $this->taskIdAtomic = $arg['taskIdAtomic'];
        $this->taskConfig = $arg['taskConfig'];
        // 重启时先覆盖旧进程留下的状态，监听就绪后再参与调度。
        $this->infoTable->set($this->workerIndex, [
            'accepting' => 0,
            'running' => 0,
            'success' => 0,
            'fail' => 0,
            'pid' => $this->getProcess()->pid,
            'startUpTime' => time(),
        ]);

        try {
            $onStart = $this->taskConfig->getOnWorkerStart();
            if ($onStart !== null) {
                $onStart($this);
            }
            if ($this->isShutDown) {
                return;
            }

            // Component 会在绑定前清理已有路径，只允许替换 Socket。
            $path = $this->getConfig()->getSocketFile();
            clearstatcache(true, $path);
            if (is_link($path) || (file_exists($path) && filetype($path) !== 'socket')) {
                throw new \RuntimeException("Refusing to replace non-socket file {$path}");
            }
            $this->previousUmask = umask(0177);
            parent::run($arg);
        } finally {
            $this->restoreUmask();
            $this->offline();
        }
    }

    protected function onListenReady(): void
    {
        $this->restoreUmask();
        if (!$this->isShutDown) {
            $this->infoTable->set($this->workerIndex, ['accepting' => 1]);
        }
    }

    private function restoreUmask(): void
    {
        if ($this->previousUmask !== null) {
            umask($this->previousUmask);
            $this->previousUmask = null;
        }
    }

    public function onAccept(Socket $socket): void
    {
        try {
            if ($this->isShutDown) {
                return;
            }
            $package = $this->receivePackage($socket);
            if ($package instanceof TaskStatus) {
                $this->sendResponse($socket, $package);
                return;
            }
            $deadline = Deadline::fromExpire($package->getExpire());
            if ($deadline->isExpired()) {
                $this->sendResponse($socket, TaskStatus::ERROR_PACKAGE_EXPIRE);
                return;
            }
            // 收包和反序列化都可能让出协程，接单前重新检查退出状态和容量。
            if ($this->isShutDown || !$this->acquireSlot()) {
                $this->sendResponse($socket, TaskStatus::ERROR_PROCESS_BUSY, $deadline);
                return;
            }
            try {
                $this->execute($socket, $package, $deadline);
            } finally {
                $this->releaseRunningSlot();
            }
        } finally {
            if (!$socket->isClosed()) {
                $socket->close();
            }
        }
    }

    private function receivePackage(Socket $socket): Package|TaskStatus
    {
        $header = $socket->recvAll(4, 1);
        if (!is_string($header) || strlen($header) !== 4) {
            return TaskStatus::ERROR_PROTOCOL_ERROR;
        }
        $length = Protocol::packDataLength($header);
        if ($length === 0) {
            return TaskStatus::ERROR_PROTOCOL_ERROR;
        }
        if ($length + 4 > $this->taskConfig->getMaxPackageSize()) {
            return TaskStatus::ERROR_PACKAGE_TOO_LARGE;
        }
        $data = $socket->recvAll($length, 1);
        if (!is_string($data) || strlen($data) !== $length) {
            return TaskStatus::ERROR_PROTOCOL_ERROR;
        }
        try {
            $package = Protocol::decode($data, true);
        } catch (\Throwable) {
            return TaskStatus::ERROR_ILLEGAL_PACKAGE;
        }
        return $this->isPackageValid($package) ? $package : TaskStatus::ERROR_ILLEGAL_PACKAGE;
    }

    private function acquireSlot(): bool
    {
        $running = $this->infoTable->incr($this->workerIndex, 'running', 1);
        if ($running === false) {
            return false;
        }
        if ($running > $this->taskConfig->getMaxRunningNum()) {
            $this->releaseRunningSlot();
            return false;
        }
        return true;
    }

    private function execute(Socket $socket, Package $package, Deadline $deadline): void
    {
        $taskId = $this->taskIdAtomic->add(1);
        if ($package->getType() === Package::ASYNC) {
            // 分配 ID 后即已接单，调用方断开也要执行，业务结束后才释放并发名额。
            try {
                $this->sendResponse($socket, Protocol::encodeSuccess($taskId), $deadline);
            } finally {
                $socket->close();
                $this->runTask($package, $taskId);
            }
            return;
        }

        try {
            $encoded = $this->runTask($package, $taskId, true);
        } catch (\Throwable $exception) {
            $this->sendResponse($socket, TaskStatus::ERROR_TASK_ERROR, $deadline);
            throw $exception;
        }
        if ($encoded !== null) {
            $this->sendResponse($socket, $encoded, $deadline);
        }
    }

    private function sendResponse(Socket $socket, string|TaskStatus $response, ?Deadline $deadline = null): void
    {
        if ($deadline?->isExpired()) {
            return;
        }
        if (is_string($response) && strlen($response) + 4 > $this->taskConfig->getMaxPackageSize()) {
            $response = TaskStatus::ERROR_RESPONSE_TOO_LARGE;
        }
        $isError = $response instanceof TaskStatus;
        $packet = Protocol::pack($isError ? Protocol::encodeStatus($response) : $response);
        $timeout = $deadline?->remaining() ?? self::ERROR_RESPONSE_TIMEOUT;
        if ($timeout === 0.0) {
            return;
        }
        if ($isError && ($timeout < 0 || $timeout > self::ERROR_RESPONSE_TIMEOUT)) {
            $timeout = self::ERROR_RESPONSE_TIMEOUT;
        }
        $socket->sendAll($packet, $timeout);
    }

    private function releaseRunningSlot(): void
    {
        if (!$this->infoTable->exist((string) $this->workerIndex)) {
            return;
        }
        $running = $this->infoTable->decr($this->workerIndex, 'running', 1);
        // 繁忙退出时不能提前删除状态行，否则执行中协程 decr 会创建负数脏记录。
        if ($this->isShutDown && is_int($running) && $running <= 0) {
            $this->infoTable->delete((string) $this->workerIndex);
        }
    }

    private function isPackageValid(mixed $package): bool
    {
        if (!$package instanceof Package || !is_finite($package->getExpire())) {
            return false;
        }
        if (!in_array($package->getType(), [Package::ASYNC, Package::SYNC], true)) {
            return false;
        }
        $task = $package->getTask();
        if (!$task instanceof TaskInterface) {
            return false;
        }
        // 注册表是可选白名单：未配置时接受任意 TaskInterface 实现，配置后严格匹配顶层任务类。
        return $this->taskConfig->isTaskAllowed($task::class);
    }

    protected function onException(\Throwable $throwable, ...$args): void
    {
        if(is_callable($this->taskConfig->getOnException())){
            call_user_func($this->taskConfig->getOnException(),$throwable,$this->workerIndex);
        }else{
            throw $throwable;
        }
    }

    protected function runTask(Package $package, int $taskId, bool $encodeReply = false): mixed
    {
        $deadline = $encodeReply ? Deadline::fromExpire($package->getExpire()) : null;
        $counter = 'success';
        try {
            $task = $package->getTask();
            if (!$task instanceof TaskInterface) {
                throw new \InvalidArgumentException('task must implement TaskInterface');
            }
            try {
                $reply = $task->run($taskId, $this->workerIndex);
            } catch (\Throwable $throwable) {
                // 任务异常即使被业务处理，也只计一次失败。
                $counter = 'fail';
                $reply = $task->onException($throwable, $taskId, $this->workerIndex);
            }
            if ($deadline === null) {
                return $reply;
            }
            // 已接单的业务照常统计，过期后不再触发结果对象的序列化回调。
            return $deadline->isExpired() ? null : Protocol::encodeSuccess($reply);
        } catch (\Throwable $throwable) {
            $counter = 'fail';
            throw $throwable;
        } finally {
            $this->infoTable->incr($this->workerIndex, $counter, 1);
        }
    }

    public function onShutDown(): void
    {
        $this->offline();
        parent::onShutDown();
    }

    private function offline(): void
    {
        if (!isset($this->infoTable, $this->workerIndex)) {
            return;
        }
        $key = (string) $this->workerIndex;
        $running = $this->infoTable->get($key, 'running');
        if ($running === false) {
            return;
        }
        if ($running > 0) {
            // 运行中的任务仍要更新统计，由最后一个任务释放名额时删除状态行。
            $this->infoTable->set($key, ['accepting' => 0]);
        } else {
            $this->infoTable->delete($key);
        }
    }
}
