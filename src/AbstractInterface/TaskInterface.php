<?php


namespace EasySwoole\Task\AbstractInterface;


interface TaskInterface
{
    function run(int $taskId,int $workerIndex): mixed;
    function onException(\Throwable $throwable,int $taskId,int $workerIndex): mixed;
}
