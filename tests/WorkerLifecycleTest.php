<?php

use EasySwoole\Task\AbstractInterface\TaskInterface;
use EasySwoole\Task\Config;
use EasySwoole\Task\Task;
use EasySwoole\Task\TaskStatus;
use EasySwoole\Task\Worker;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Swoole\Atomic;
use Swoole\Coroutine;
use Swoole\Process;

final class LifecycleTask implements TaskInterface
{
    public static Atomic $gate;

    public function __construct(private bool $hold = false)
    {
    }

    public function run(int $taskId, int $workerIndex): array
    {
        if ($this->hold) {
            self::$gate->set(1);
            $end = microtime(true) + 5;
            while (self::$gate->get() === 1 && microtime(true) < $end) {
                Coroutine::sleep(0.005);
            }
            self::$gate->set(3);
        }
        return [getmypid(), umask()];
    }

    public function onException(Throwable $throwable, int $taskId, int $workerIndex): mixed
    {
        throw $throwable;
    }
}

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WorkerLifecycleTest extends TestCase
{
    private string $directory;
    private Task $task;
    private Worker $worker;
    private string $path;
    private ?int $pid = null;

    protected function setUp(): void
    {
        $this->directory = '/tmp/es-life-' . bin2hex(random_bytes(5));
        mkdir($this->directory, 0700);
        $config = new Config();
        $config->setWorkerNum(1);
        $config->setTempDir($this->directory);
        $config->setServerName('Lifecycle');
        $this->task = new Task($config);
        $this->worker = $this->task->__initProcess()[0];
        $this->path = $this->directory . '/Lifecycle.TaskWorker.0.sock';
    }

    protected function tearDown(): void
    {
        if ($this->pid !== null) {
            Process::kill($this->pid, SIGKILL);
            Process::wait();
        }
        foreach (glob($this->directory . '/*') as $path) {
            unlink($path);
        }
        rmdir($this->directory);
    }

    private function start(): void
    {
        $pid = $this->worker->getProcess()->start();
        self::assertGreaterThan(0, $pid);
        $this->pid = $pid;
    }

    private function waitFor(callable $condition): void
    {
        $end = microtime(true) + 3;
        while (!$condition()) {
            if (microtime(true) >= $end) {
                self::fail('Timed out waiting for worker state');
            }
            usleep(5000);
        }
    }

    private function awaitExit(int $signal = 0): void
    {
        $this->waitFor(static function () use (&$result): bool {
            $result = Process::wait(false);
            return is_array($result);
        });
        $pid = $this->pid;
        $this->pid = null;
        self::assertSame($pid, $result['pid']);
        self::assertSame($signal, $result['signal']);
        self::assertSame(0, $result['code']);
        clearstatcache();
    }

    public function testOnlyListeningWorkerAcceptsTasksAndBusinessUsesOriginalUmask(): void
    {
        $gate = new Atomic();
        $this->task->getConfig()->setOnWorkerStart(static function () use ($gate): void {
            $gate->set(1);
            $end = microtime(true) + 5;
            while ($gate->get() === 1 && microtime(true) < $end) {
                Coroutine::sleep(0.005);
            }
        });
        $mask = umask(0027);
        try {
            $this->start();
        } finally {
            umask($mask);
        }
        $this->waitFor(static fn () => $gate->get() === 1);
        self::assertSame(0, $this->task->status()[0]['accepting']);
        self::assertFileDoesNotExist($this->path);
        self::assertSame(TaskStatus::ERROR_PROCESS_BUSY, $this->task->sync(new LifecycleTask()));
        $gate->set(2);
        $this->waitFor(fn () => ($this->task->status()[0]['accepting'] ?? 0) === 1);
        self::assertSame(0600, fileperms($this->path) & 0777);
        Coroutine\run(function () use (&$result): void {
            $result = $this->task->sync(new LifecycleTask());
        });
        self::assertSame([$this->pid, 0027], $result);
        Process::kill($this->pid, SIGTERM);
        $this->awaitExit();
        self::assertSame([], $this->task->status());
        self::assertFileDoesNotExist($this->path);
    }

    public function testShutdownDuringStartupSkipsBinding(): void
    {
        $this->task->getConfig()->setOnWorkerStart(static function (Worker $worker): void {
            $worker->onShutDown();
        });
        $this->worker->run($this->worker->getArg());
        self::assertSame([], $this->task->status());
        self::assertFileDoesNotExist($this->path);
    }

    public function testBindFailureRestoresUmaskAndRemovesStatus(): void
    {
        $this->worker->getConfig()->setSocketFile($this->directory . '/missing/worker.sock');
        $mask = umask(0027);
        try {
            Coroutine\run(function () use (&$error): void {
                try {
                    // 缺失目录时 Swoole 还可能在抛出绑定异常前发出警告。
                    @$this->worker->run($this->worker->getArg());
                } catch (EasySwoole\Component\Process\Exception $exception) {
                    $error = $exception;
                }
            });
            self::assertInstanceOf(EasySwoole\Component\Process\Exception::class, $error);
            self::assertStringContainsString(' bind ', $error->getMessage());
            self::assertSame(0027, umask());
            self::assertSame([], $this->task->status());
        } finally {
            umask($mask);
        }
    }

    public function testStartupAndShutdownPreserveFilesAndSymlinks(): void
    {
        $target = $this->directory . '/target';
        file_put_contents($target, 'keep');
        foreach (['file', 'link', 'dangling'] as $kind) {
            if ($kind === 'file') {
                file_put_contents($this->path, 'keep');
            } else {
                symlink($kind === 'link' ? $target : $target . '-missing', $this->path);
            }
            $failed = new Atomic();
            $this->task->getConfig()->setOnException(static function (Throwable $error) use ($failed): void {
                if ($error instanceof RuntimeException) {
                    $failed->set(1);
                }
            });
            $this->worker = $this->task->__initProcess()[0];
            $this->start();
            $this->waitFor(static fn () => $failed->get() === 1);
            self::assertSame([], $this->task->status());
            Process::kill($this->pid, SIGTERM);
            $this->awaitExit();
            if ($kind === 'file') {
                self::assertSame('keep', file_get_contents($this->path));
            } else {
                self::assertTrue(is_link($this->path));
            }
            unlink($this->path);
        }
        self::assertSame('keep', file_get_contents($target));
    }

    public function testSigtermDrainsAcceptedTaskBeforeRemovingStatus(): void
    {
        LifecycleTask::$gate = new Atomic();
        $this->start();
        $this->waitFor(fn () => ($this->task->status()[0]['accepting'] ?? 0) === 1);
        Coroutine\run(function () use (&$id): void {
            $id = $this->task->async(new LifecycleTask(true));
        });
        self::assertIsInt($id);
        $this->waitFor(static fn () => LifecycleTask::$gate->get() === 1);
        Process::kill($this->pid, SIGTERM);
        $this->waitFor(fn () => ($this->task->status()[0]['accepting'] ?? null) === 0);
        self::assertSame(1, $this->task->status()[0]['running']);
        self::assertSame(TaskStatus::ERROR_PROCESS_BUSY, $this->task->sync(new LifecycleTask()));
        LifecycleTask::$gate->set(2);
        $this->awaitExit();
        self::assertSame(3, LifecycleTask::$gate->get());
        self::assertSame([], $this->task->status());
        self::assertFileDoesNotExist($this->path);
    }

    public function testReplacementReusesFixedPathAfterForcedExit(): void
    {
        $this->start();
        $this->waitFor(fn () => file_exists($this->path));
        Process::kill($this->pid, SIGKILL);
        $this->awaitExit(SIGKILL);
        self::assertSame('socket', filetype($this->path));

        $this->worker = $this->task->__initProcess()[0];
        $this->start();
        $this->waitFor(function (): bool {
            $row = $this->task->status()[0];
            return $row['pid'] === $this->pid && $row['accepting'] === 1;
        });
        Coroutine\run(function () use (&$result): void {
            $result = $this->task->sync(new LifecycleTask());
        });
        self::assertSame($this->pid, $result[0]);
        self::assertSame([$this->path], glob($this->directory . '/*.sock'));
        Process::kill($this->pid, SIGTERM);
        $this->awaitExit();
    }
}
