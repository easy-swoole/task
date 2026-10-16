<?php


namespace EasySwoole\Task;


use EasySwoole\Spl\SplBean;
use EasySwoole\Task\AbstractInterface\TaskInterface;

class Config extends SplBean
{
    public const MAX_WORKER_NUM = 512;
    public const MIN_PACKAGE_SIZE = 512;

    protected string $tempDir;
    protected int $workerNum = 3;
    protected string $serverName = 'EasySwoole';
    protected int $maxRunningNum = 128;
    protected int $maxPackageSize = 1024 * 1024 * 2;//2M
    /**
     * @var float
     */
    protected float $pushTimeOut = 5.0;
    protected mixed $onException = null;

    protected mixed $onWorkerStart = null;
    protected array $taskRegistry = [];

    /**
     * @return float|int
     */
    public function getMaxPackageSize(): int
    {
        return $this->maxPackageSize;
    }

    /**
     * @param float|int $maxPackageSize
     */
    public function setMaxPackageSize(int $maxPackageSize): void
    {
        if ($maxPackageSize < self::MIN_PACKAGE_SIZE) {
            throw new \InvalidArgumentException('max package size must be at least ' . self::MIN_PACKAGE_SIZE . ' bytes');
        }
        $this->maxPackageSize = $maxPackageSize;
    }

    /**
     * @return mixed
     */
    public function getTempDir(): string
    {
        return $this->tempDir;
    }

    /**
     * @param mixed $tempDir
     */
    public function setTempDir(string $tempDir): void
    {
        if (trim($tempDir) === '') {
            throw new \InvalidArgumentException('temp directory cannot be empty');
        }
        $this->tempDir = $tempDir;
    }

    /**
     * @return int
     */
    public function getWorkerNum(): int
    {
        return $this->workerNum;
    }

    /**
     * @param int $workerNum
     */
    public function setWorkerNum(int $workerNum): void
    {
        if ($workerNum < 1 || $workerNum > self::MAX_WORKER_NUM) {
            throw new \InvalidArgumentException('worker number must be between 1 and ' . self::MAX_WORKER_NUM);
        }
        $this->workerNum = $workerNum;
    }

    /**
     * @return string
     */
    public function getServerName(): string
    {
        return $this->serverName;
    }

    /**
     * @param string $serverName
     */
    public function setServerName(string $serverName): void
    {
        if (trim($serverName) === '' || str_contains($serverName, '/')) {
            throw new \InvalidArgumentException('server name cannot be empty or contain a slash');
        }
        $this->serverName = $serverName;
    }

    /**
     * @return int
     */
    public function getMaxRunningNum(): int
    {
        return $this->maxRunningNum;
    }

    /**
     * @param int $maxRunningNum
     */
    public function setMaxRunningNum(int $maxRunningNum): void
    {
        if ($maxRunningNum < 1) {
            throw new \InvalidArgumentException('max running number must be greater than zero');
        }
        $this->maxRunningNum = $maxRunningNum;
    }

    /**
     * @return float
     */
    public function getPushTimeOut(): float
    {
        return $this->pushTimeOut;
    }

    /**
     * @param float $pushTimeOut
     */
    public function setPushTimeOut(float $pushTimeOut): void
    {
        if (!is_finite($pushTimeOut)) {
            throw new \InvalidArgumentException('push timeout must be finite');
        }
        $this->pushTimeOut = $pushTimeOut;
    }

    /**
     * @return mixed
     */
    public function getOnException(): callable|null
    {
        return $this->onException;
    }

    public function setOnException(callable $onException): void
    {
        $this->onException = $onException;
    }

    function setOnWorkerStart(callable $onWorkerStart): void
    {
        $this->onWorkerStart = $onWorkerStart;
    }

    function getOnWorkerStart(): callable|null
    {
        return $this->onWorkerStart;
    }

    public function getTaskRegistry(): array
    {
        return $this->taskRegistry;
    }

    public function addRegistryTask(string $taskClass): void
    {
        // 注册表只保存 TaskInterface 实现类的类名；重复添加保持幂等。
        if (!is_subclass_of($taskClass, TaskInterface::class)) {
            throw new \InvalidArgumentException('registry task must implement TaskInterface');
        }
        if (!in_array($taskClass, $this->taskRegistry, true)) {
            $this->taskRegistry[] = $taskClass;
        }
    }

    public function isTaskAllowed(string $taskClass): bool
    {
        // 注册表为空表示关闭白名单；一旦配置，就只允许明确登记的任务类。
        return $this->taskRegistry === [] || in_array($taskClass, $this->taskRegistry, true);
    }

    protected function initialize(): void
    {
        if(empty($this->tempDir)){
            // 保持历史默认行为；目录较深时应由应用显式改为 /tmp 等短路径。
            $currentDirectory = getcwd();
            if ($currentDirectory === false) {
                throw new \RuntimeException('unable to determine current working directory');
            }
            $this->tempDir = $currentDirectory;
        }
    }
}
