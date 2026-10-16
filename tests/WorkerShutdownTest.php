<?php

use EasySwoole\Task\Config;
use EasySwoole\Task\Task;
use EasySwoole\Task\Worker;
use EasySwoole\Component\Process\Socket\UnixProcessConfig;
use PHPUnit\Framework\TestCase;
use Swoole\Process;
use Swoole\Atomic\Long;
use Swoole\Table;

final class WorkerShutdownTest extends TestCase
{
    public function testWorkerStartCallbackReceivesStartedWorker(): void
    {
        $processConfig = new UnixProcessConfig();
        $processConfig->setSocketFile('/tmp/es-task-start-' . getmypid() . '.sock');
        $worker = new Worker($processConfig);
        $infoTable = new Table(1);
        $infoTable->column('accepting', Table::TYPE_INT, 1);
        $infoTable->column('running', Table::TYPE_INT, 8);
        $infoTable->column('success', Table::TYPE_INT, 8);
        $infoTable->column('fail', Table::TYPE_INT, 8);
        $infoTable->column('pid', Table::TYPE_INT, 8);
        $infoTable->column('startUpTime', Table::TYPE_INT, 8);
        $infoTable->create();
        $config = new Config();
        $callbackWorker = null;
        $config->setOnWorkerStart(static function (Worker $startedWorker) use (&$callbackWorker): void {
            $callbackWorker = $startedWorker;
            throw new RuntimeException('worker-started');
        });

        try {
            $worker->run([
                'workerIndex' => 0,
                'infoTable' => $infoTable,
                'taskIdAtomic' => new Long(),
                'taskConfig' => $config,
            ]);
            self::fail('worker start callback was not invoked');
        } catch (RuntimeException $exception) {
            self::assertSame('worker-started', $exception->getMessage());
        }

        self::assertSame($worker, $callbackWorker);
        self::assertSame(1, $infoTable->get('0', 'accepting'));
    }

    public function testShutdownBeforeSocketInitializationIsSafe(): void
    {
        $config = new UnixProcessConfig();
        $config->setSocketFile('/tmp/es-task-not-started-' . getmypid() . '.sock');
        $worker = new Worker($config);

        // 模拟子进程刚启动、socketServer 尚未初始化时收到 SIGTERM。
        $worker->onShutDown();

        $property = new ReflectionProperty($worker, 'isShutDown');
        self::assertTrue($property->getValue($worker));
    }

    public function testBusyWorkerStopsAcceptingBeforeItsStatusRowIsRemoved(): void
    {
        $config = new UnixProcessConfig();
        $config->setSocketFile('/tmp/es-task-draining-' . getmypid() . '.sock');
        $worker = new Worker($config);
        $table = new Table(1);
        $table->column('accepting', Table::TYPE_INT, 1);
        $table->column('running', Table::TYPE_INT, 8);
        $table->create();
        $table->set('0', ['accepting' => 1, 'running' => 1]);
        (new ReflectionProperty($worker, 'workerIndex'))->setValue($worker, 0);
        (new ReflectionProperty($worker, 'infoTable'))->setValue($worker, $table);

        $worker->onShutDown();

        self::assertTrue($table->exist('0'));
        self::assertSame(0, $table->get('0', 'accepting'));
        self::assertSame(1, $table->get('0', 'running'));
    }

    public function testWorkerExitsAndCleansResourcesOnSigterm(): void
    {
        $tempDir = '/tmp/es-task-' . getmypid() . '-' . bin2hex(random_bytes(3));
        self::assertTrue(mkdir($tempDir, 0700));

        $config = new Config();
        $config->setWorkerNum(1);
        $config->setServerName('ShutdownTest' . bin2hex(random_bytes(3)));
        $config->setTempDir($tempDir);
        $task = new Task($config);
        $worker = $task->__initProcess()[0];
        $pid = $worker->getProcess()->start();
        $socketFile = $tempDir . '/' . $config->getServerName() . '.TaskWorker.0.sock';

        try {
            self::assertTrue($this->waitUntil(static fn (): bool => file_exists($socketFile)));
            self::assertTrue(Process::kill($pid, SIGTERM));
            self::assertTrue($this->waitForProcess($pid), 'Worker did not exit after SIGTERM');
            self::assertFileDoesNotExist($socketFile);
            self::assertSame([], $task->status());
        } finally {
            if (Process::kill($pid, 0)) {
                Process::kill($pid, SIGKILL);
                Process::wait(false);
            }
            if (file_exists($socketFile)) {
                unlink($socketFile);
            }
            if (is_dir($tempDir)) {
                rmdir($tempDir);
            }
        }
    }

    private function waitForProcess(int $pid): bool
    {
        $deadline = microtime(true) + 3;
        do {
            $result = Process::wait(false);
            if (is_array($result) && $result['pid'] === $pid) {
                return true;
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);

        return false;
    }

    private function waitUntil(callable $condition): bool
    {
        $deadline = microtime(true) + 3;
        do {
            if ($condition()) {
                return true;
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);

        return false;
    }
}
