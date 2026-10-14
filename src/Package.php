<?php


namespace EasySwoole\Task;

use EasySwoole\Task\AbstractInterface\TaskInterface;

class Package
{
    const ASYNC = 1;
    const SYNC = 2;
    protected ?int $type = null;
    protected ?TaskInterface $task = null;
    /**
     * @var float
     */
    protected float $expire = -1.0;

    public function getType(): ?int
    {
        return $this->type;
    }

    public function setType(int $type): void
    {
        $this->type = $type;
    }

    public function getTask(): ?TaskInterface
    {
        return $this->task;
    }

    public function setTask(TaskInterface $task): void
    {
        $this->task = $task;
    }

    /**
     * @return float
     */
    public function getExpire(): float
    {
        return $this->expire;
    }

    /**
     * @param float $expire
     */
    public function setExpire(float $expire): void
    {
        $this->expire = $expire;
    }

}
