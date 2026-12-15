<?php


namespace EasySwoole\Task;


use EasySwoole\Component\Process\Socket\AbstractUnixProcess;
use EasySwoole\Task\AbstractInterface\TaskInterface;
use Swoole\Atomic\Long;
use Swoole\Coroutine\Socket;
use Swoole\Table;

class Worker extends AbstractUnixProcess
{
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

    function onAccept(Socket $socket): void
    {
        try {
            // 监听关闭与客户端协程之间存在调度竞态，进入处理前再次检查退出状态。
            if ($this->isShutDown) {
                return;
            }
            $this->handleAccept($socket);
        } finally {
            // 每个连接由对应的处理协程负责释放，不在 shutdown 中跨协程强制关闭。
            if (!$socket->isClosed()) {
                $socket->close();
            }
        }
    }

    private function handleAccept(Socket $socket): void
    {
        // 收取包头4字节计算包长度 收不到4字节包头丢弃该包
        $header = $socket->recvAll(4, 1);
        if (strlen($header) != 4) {
            $socket->sendAll(Protocol::pack($this->encodeStatus(TaskStatus::ERROR_PROTOCOL_ERROR)));
            $socket->close();
            return;
        }
        $allLength = Protocol::packDataLength($header);
        if (!$this->isPackageLengthValid($allLength)) {
            $error = $allLength + 4 > $this->taskConfig->getMaxPackageSize()
                ? TaskStatus::ERROR_PACKAGE_TOO_LARGE->value
                : TaskStatus::ERROR_PROTOCOL_ERROR->value;
            $socket->sendAll(Protocol::pack($this->encodeStatus(TaskStatus::from($error))));
            $socket->close();
            return;
        }
        $data = $socket->recvAll($allLength, 1);
        if (strlen($data) != $allLength) {
            $socket->sendAll(Protocol::pack($this->encodeStatus(TaskStatus::ERROR_PROTOCOL_ERROR)));
            $socket->close();
            return;
        }
        try {
            // 任务内部可能包含 DTO 等对象，完整还原后再按可选任务注册表检查顶层任务类型。
            $package = Protocol::decode($data, true);
        } catch (\Throwable) {
            $socket->sendAll(Protocol::pack($this->encodeStatus(TaskStatus::ERROR_ILLEGAL_PACKAGE)));
            $socket->close();
            return;
        }
        if (!$this->isPackageValid($package)) {
            $socket->sendAll(Protocol::pack($this->encodeStatus(TaskStatus::ERROR_ILLEGAL_PACKAGE)));
            $socket->close();
            return;
        }
        /*
           * 在投递一些非协成任务的时候，例如客户端的等待时间是3s，阻塞任务也刚好是趋于2.99999~
           * 因此在进程accept该链接并读取完数据后，客户端刚好到达最大等待时间，客户端返回了null，
           * 因此业务逻辑可能就认定此次投递失败，重新投递，因此进程逻辑也要丢弃该任务。次处逻辑为尽可能避免该种情况发生
           * -1表示忽略此种情况
        */
        if($this->isPackageExpired($package)){
            //本质是进程繁忙
            $socket->sendAll(Protocol::pack($this->encodeStatus(TaskStatus::ERROR_PACKAGE_EXPIRE)));
            $socket->close();
            return;
        }
        if ($this->isShutDown) {
            $socket->sendAll(Protocol::pack($this->encodeStatus(TaskStatus::ERROR_PROCESS_BUSY)));
            return;
        }
        try{
            // incr 是跨进程原子操作。客户端看到的负载只是快照，因此 Worker 必须再次执行并发校验。
            if($this->infoTable->incr($this->workerIndex,'running',1) <= $this->taskConfig->getMaxRunningNum()){
                if ($this->isPackageExpired($package)) {
                    // 排队/调度期间也可能刚好过期，因此真正执行前必须再次检查。
                    $socket->sendAll(Protocol::pack($this->encodeStatus(TaskStatus::ERROR_PACKAGE_EXPIRE)));
                    $socket->close();
                    return;
                }
                $taskId = $this->taskIdAtomic->add(1);
                switch ($package->getType()){
                    case $package::ASYNC:{
                        // 异步调用先返回任务 ID，再在当前 Worker 协程中执行；任务 ID 不代表执行成功。
                        $socket->sendAll(Protocol::pack($this->encodeSuccess($taskId)));
                        $this->runTask($package,$taskId);
                        $socket->close();
                        break;
                    }
                    case $package::SYNC:{
                        // 同步结果在 runTask 内只序列化一次，避免重复调用业务对象的 __serialize()。
                        $encodedReply = $this->runTask($package,$taskId, true);
                        $socket->sendAll(Protocol::pack($this->limitResponseSize($encodedReply)));
                        $socket->close();
                        break;
                    }
                }
            }else{
                // 客户端已按共享状态表选择 Worker；竞态下容量被占满时直接返回繁忙，不再排队或重投。
                $socket->sendAll(Protocol::pack($this->encodeStatus(TaskStatus::ERROR_PROCESS_BUSY)));
                $socket->close();
            }
        }catch (\Throwable $exception){
            if($package->getType() == $package::SYNC){
                $socket->sendAll(Protocol::pack($this->encodeStatus(TaskStatus::ERROR_TASK_ERROR)));
                $socket->close();
            }
            throw $exception;
        }finally{
            $this->releaseRunningSlot();
        }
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

    private function isPackageExpired(Package $package): bool
    {
        // expire 保存绝对截止时间；负数表示调用方明确关闭过期检查。
        return $package->getExpire() > 0
            && microtime(true) - $package->getExpire() >= 0.001;
    }

    private function isPackageLengthValid(int $length): bool
    {
        return $length > 0 && $length + 4 <= $this->taskConfig->getMaxPackageSize();
    }

    private function isPackageValid(mixed $package): bool
    {
        if (!$package instanceof Package) {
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

    private function encodeSuccess(mixed $reply, bool $checkSize = false): string
    {
        try {
            $encoded = Protocol::encodeSuccess($reply);
        } catch (\Throwable) {
            return $this->encodeStatus(TaskStatus::ERROR_TASK_ERROR);
        }
        if ($checkSize && strlen(Protocol::pack($encoded)) > $this->taskConfig->getMaxPackageSize()) {
            return $this->encodeStatus(TaskStatus::ERROR_RESPONSE_TOO_LARGE);
        }
        return $encoded;
    }

    private function limitResponseSize(string $encoded): string
    {
        return strlen(Protocol::pack($encoded)) > $this->taskConfig->getMaxPackageSize()
            ? $this->encodeStatus(TaskStatus::ERROR_RESPONSE_TOO_LARGE)
            : $encoded;
    }

    private function encodeStatus(TaskStatus $status): string
    {
        return Protocol::encodeStatus($status);
    }

    protected function onException(\Throwable $throwable, ...$args): void
    {
        if(is_callable($this->taskConfig->getOnException())){
            call_user_func($this->taskConfig->getOnException(),$throwable,$this->workerIndex);
        }else{
            throw $throwable;
        }
    }

    protected function runTask(Package $package,int $taskId, bool $encodeReply = false): mixed
    {
        try{
            $task = $package->getTask();
            $reply = null;
            $taskFailed = false;
            if($task instanceof TaskInterface){
                try{
                    $reply = $task->run($taskId,$this->workerIndex);
                }catch (\Throwable $throwable){
                    // 任务级异常先交给任务自身处理；其返回值仍可作为同步任务结果。
                    $taskFailed = true;
                    $reply = $task->onException($throwable,$taskId,$this->workerIndex);
                }
            }else{
                throw new \InvalidArgumentException('task must implement TaskInterface');
            }
            if ($encodeReply) {
                // 编码成功后才更新统计；返回编码结果供 Socket 直接发送。
                $reply = Protocol::encodeSuccess($reply);
            }
            $counter = $taskFailed ? 'fail' : 'success';
            $this->infoTable->incr($this->workerIndex,$counter,1);
            return $reply;
        }catch (\Throwable $throwable){
            $this->infoTable->incr($this->workerIndex,'fail',1);
            // 交给 AbstractUnixProcess 的 onAccept 最外层统一触发 Worker 级异常回调，
            // 避免在此处回调后重新抛出而导致同一异常被通知两次。
            throw $throwable;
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
