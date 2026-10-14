<?php


namespace EasySwoole\Task;


use EasySwoole\Component\Process\AbstractProcess;
use EasySwoole\Component\Process\Socket\UnixProcessConfig;
use EasySwoole\Task\AbstractInterface\TaskInterface;
use EasySwoole\Task\Exception\Exception;
use Swoole\Atomic\Long;
use Swoole\Server;
use Swoole\Table;

class Task
{
    public const MAX_UNIX_SOCKET_PATH_LENGTH = 100;

    private Long $taskIdAtomic;
    private Config $config;
    private bool $attachServer = false;
    private Table $table;

    function __construct(Config|null $config = null)
    {
        $this->taskIdAtomic = new Long(0);
        // Table 在父进程创建，Server fork 出来的业务进程和 Task Worker 会共享同一份运行状态。
        // 客户端依赖 accepting 和 running 选择当前可以接单且相对空闲的 Worker。
        $this->table = new Table(512);
        $this->table->column('accepting',Table::TYPE_INT,1);
        $this->table->column('running',Table::TYPE_INT,8);
        $this->table->column('success',Table::TYPE_INT,8);
        $this->table->column('fail',Table::TYPE_INT,8);
        $this->table->column('pid',Table::TYPE_INT,8);
        $this->table->column('startUpTime',Table::TYPE_INT,8);
        $this->table->create();
        if($config){
            $this->config = $config;
        }else{
            $this->config = new Config();
        }
    }

    function getConfig():Config
    {
        return $this->config;
    }

    function status():array
    {
        $ret = [];
        foreach ($this->table as $key => $value){
            $ret[$key] = $value;
        }
        return $ret;
    }



    public function attachToServer(Server $server): bool
    {
        if(!$this->attachServer){
            // 自定义进程必须在 Server 启动前添加；同一个 Task 实例禁止重复挂载。
            $list = $this->__initProcess();
            /** @var AbstractProcess $item */
            foreach ($list as $item){
                $server->addProcess($item->getProcess());
            }
            $this->attachServer = true;
            return true;
        }else{
            throw new Exception('task instance has already been attached to server');
        }

    }

    public function __initProcess():array
    {
        $ret = [];
        $serverName = $this->config->getServerName();
        for($i = 0;$i < $this->config->getWorkerNum();$i++){
            // 每个 Worker 使用独立 Unix Socket，共享任务 ID 原子计数器和状态表。
            $config = new UnixProcessConfig();
            $config->setProcessName("{$serverName}.TaskWorker.{$i}");
            $config->setSocketFile($this->idToUnixName($i));
            $config->setProcessGroup("{$serverName}.TaskWorker");
            $config->setArg([
                'workerIndex'=>$i,
                'taskIdAtomic'=>$this->taskIdAtomic,
                'taskConfig'=>$this->config,
                'infoTable'=>$this->table
            ]);
            $ret[$i] = new Worker($config);
        }
        return  $ret;
    }

    public function async(TaskInterface $task,float|null $pushTimeOut = null): int|TaskStatus
    {
        $package = $this->createPackage($task, Package::ASYNC);
        return $this->sendAndRecv($package,$pushTimeOut);
    }

    /*
     * 同步返回执行结果
     */
    public function sync(TaskInterface $task,float $pushTimeOut = 3.0): mixed
    {
        $package = $this->createPackage($task, Package::SYNC);
        return $this->sendAndRecv($package,$pushTimeOut);
    }

    private function createPackage(TaskInterface $task, int $type): Package
    {
        $package = new Package();
        $package->setType($type);
        // Package 直接持有任务实例，由 PHP 原生序列化跨进程传输。
        $package->setTask($task);
        return $package;
    }

    private function idToUnixName(int $id):string
    {
        $socketFile = $this->config->getTempDir()."/{$this->config->getServerName()}.TaskWorker.{$id}.sock";
        // Unix Domain Socket 的路径长度受 sockaddr_un.sun_path 限制：macOS 通常为 104 字节，
        // Linux 通常为 108 字节，并且还要包含结尾的空字符。为兼容不同系统并预留安全空间，
        // 这里统一将完整 socket 路径限制为 100 字节；长度必须使用 strlen() 按字节计算。
        if (strlen($socketFile) > self::MAX_UNIX_SOCKET_PATH_LENGTH) {
            throw new \InvalidArgumentException(
                'unix socket path must not exceed ' . self::MAX_UNIX_SOCKET_PATH_LENGTH . ' bytes'
            );
        }
        return $socketFile;
    }

    private function sendAndRecv(Package $package,float|null $pushTimeOut = null): mixed
    {
        if($pushTimeOut === null){
            $pushTimeOut = $this->config->getPushTimeOut();
        }
        // 调用级参数也必须校验，避免 NAN 被误判为禁用超时，或把 INF 传给 Swoole Socket。
        if (!is_finite($pushTimeOut)) {
            throw new \InvalidArgumentException('push timeout must be finite');
        }
        // 序列化、连接、发送和接收共享同一个截止时间，避免各阶段重复消耗完整超时时间。
        $deadline = $pushTimeOut > 0 ? microtime(true) + $pushTimeOut : null;
        $package->setExpire($deadline ?? -1);
        try {
            $payload = Protocol::encode($package);
        } catch (\Throwable $throwable) {
            throw new \InvalidArgumentException('task package must be serializable', 0, $throwable);
        }
        $packet = Protocol::pack($payload);
        // maxPackageSize 统一表示完整帧大小，包含 4 字节长度头。
        if (strlen($packet) > $this->config->getMaxPackageSize()) {
            return TaskStatus::ERROR_PACKAGE_TOO_LARGE;
        }
        if ($this->isPushTimedOut($deadline)) {
            return TaskStatus::ERROR_SOCK_TIMEOUT;
        }

        $workerId = $this->selectIdleWorkerId();
        if ($workerId === null) {
            return TaskStatus::ERROR_PROCESS_BUSY;
        }

        // 只向选中的最空闲 Worker 投递一次；任何失败都直接返回，避免隐式二次执行。
        $client = new UnixClient(
            $this->idToUnixName($workerId),
            $this->getConfig()->getMaxPackageSize(),
            $this->remainingPushTime($deadline)
        );
        if (!$client->isConnected()) {
            $client->close();
            return TaskStatus::ERROR_SOCK_TIMEOUT;
        }
        $sentLength = $client->send($packet, $this->remainingPushTime($deadline));
        if ($sentLength !== strlen($packet)) {
            $client->close();
            return TaskStatus::ERROR_SOCK_TIMEOUT;
        }
        $ret = $client->recv($this->remainingPushTime($deadline));
        $client->close();
        if (empty($ret) || $this->isPushTimedOut($deadline)) {
            return TaskStatus::ERROR_SOCK_TIMEOUT;
        }
        try {
            $response = Protocol::decodeResponse(Protocol::unpack($ret));
        } catch (\Throwable) {
            return TaskStatus::ERROR_PROTOCOL_ERROR;
        }

        return $response['status'] ?? $response['data'];
    }

    private function selectIdleWorkerId(): ?int
    {
        $minimumRunning = PHP_INT_MAX;
        $workerIds = [];
        for ($workerId = 0; $workerId < $this->config->getWorkerNum(); $workerId++) {
            $workerInfo = $this->table->get((string) $workerId);
            if (!is_array($workerInfo)) {
                // Worker 尚未启动完成，或已经完成退出清理。
                continue;
            }
            if ((int) $workerInfo['accepting'] !== 1) {
                // 优雅退出中的 Worker 仍可能有任务运行，但不能再接收新任务。
                continue;
            }
            $running = (int) $workerInfo['running'];
            if ($running >= $this->config->getMaxRunningNum()) {
                continue;
            }
            if ($running < $minimumRunning) {
                $minimumRunning = $running;
                $workerIds = [$workerId];
            } elseif ($running === $minimumRunning) {
                $workerIds[] = $workerId;
            }
        }

        if ($workerIds === []) {
            return null;
        }
        // 相同负载时随机选择，避免所有请求长期集中到编号最小的 Worker。
        return $workerIds[array_rand($workerIds)];
    }

    private function isPushTimedOut(?float $deadline): bool
    {
        return $deadline !== null && microtime(true) >= $deadline;
    }

    private function remainingPushTime(?float $deadline): float
    {
        if ($deadline === null) {
            return -1.0;
        }
        return max(0.0, $deadline - microtime(true));
    }

}
