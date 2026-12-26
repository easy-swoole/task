<?php


namespace EasySwoole\Task;


use EasySwoole\Process\ProcessRegistry;
use EasySwoole\Process\Socket\UnixProcessConfig;
use EasySwoole\Task\AbstractInterface\TaskInterface;
use EasySwoole\Task\Exception\Exception;
use EasySwoole\Task\Internal\Deadline;
use Swoole\Atomic\Long;
use Swoole\Server;
use Swoole\Table;

class Task
{
    public const MAX_UNIX_SOCKET_PATH_LENGTH = 100;

    private Long $taskIdAtomic;
    private Config $config;
    private ?ProcessRegistry $processRegistry = null;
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
        if ($this->processRegistry !== null) {
            throw new Exception('task instance has already been attached to server');
        }
        $registry = new ProcessRegistry();
        foreach ($this->createProcesses() as $process) {
            $registry->addProcess($process);
        }
        // Server 可能只挂载部分 Worker，开始挂载后就禁止重复登记。
        $this->processRegistry = $registry;
        $registry->attachToServer($server);
        return true;
    }

    public function getProcessRegistry(): ?ProcessRegistry
    {
        return $this->processRegistry;
    }

    /** @return array<int, Worker> 每次创建一组 Worker，交给调用方统一登记和启动。 */
    public function createProcesses(): array
    {
        $ret = [];
        $serverName = $this->config->getServerName();
        for($i = 0;$i < $this->config->getWorkerNum();$i++){
            // 每个 Worker 使用独立 Unix Socket，共享任务 ID 原子计数器和状态表。
            $name = "{$serverName}.TaskWorker.{$i}";
            $config = new UnixProcessConfig($this->idToUnixName($i), $name);
            $config->setProcessName($name);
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

    private function sendAndRecv(Package $package, ?float $pushTimeOut = null): mixed
    {
        $deadline = Deadline::after($pushTimeOut ?? $this->config->getPushTimeOut());
        $package->setExpire($deadline->expire());
        if (UnixClient::isCanceled()) {
            return TaskStatus::ERROR_CANCELED;
        }

        try {
            $payload = Protocol::encode($package);
        } catch (\Throwable $throwable) {
            return $this->interruption($deadline)
                ?? throw new \InvalidArgumentException('task package must be serializable', 0, $throwable);
        }
        // 业务的序列化回调可能让出协程。
        $interrupted = $this->interruption($deadline);
        if ($interrupted !== null) {
            return $interrupted;
        }
        $maxSize = $this->config->getMaxPackageSize();
        if (strlen($payload) + 4 > $maxSize) {
            return TaskStatus::ERROR_PACKAGE_TOO_LARGE;
        }
        $workerId = $this->selectIdleWorkerId();
        if ($workerId === null) {
            return TaskStatus::ERROR_PROCESS_BUSY;
        }

        $packet = Protocol::pack($payload);
        unset($payload);
        $reply = UnixClient::request($this->idToUnixName($workerId), $maxSize, $packet, $deadline);
        unset($packet);
        if ($reply instanceof TaskStatus) {
            return $reply;
        }

        try {
            $response = Protocol::decodeResponse(Protocol::unpack($reply));
        } catch (\Throwable) {
            return $this->interruption($deadline) ?? TaskStatus::ERROR_PROTOCOL_ERROR;
        }
        $status = $this->interruption($deadline) ?? $response['status'];
        if ($status !== null) {
            return $status;
        }
        $data = $response['data'];
        if ($package->getType() === Package::ASYNC && (!is_int($data) || $data <= 0)) {
            return TaskStatus::ERROR_PROTOCOL_ERROR;
        }
        return $data;
    }

    private function interruption(Deadline $deadline): ?TaskStatus
    {
        if (UnixClient::isCanceled()) {
            return TaskStatus::ERROR_CANCELED;
        }
        return $deadline->isExpired() ? TaskStatus::ERROR_SOCK_TIMEOUT : null;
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
}
