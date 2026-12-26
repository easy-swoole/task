<?php

use EasySwoole\Process\ProcessRegistry;
use EasySwoole\Task\AbstractInterface\TaskInterface;
use EasySwoole\Task\Config;
use EasySwoole\Task\Package;
use EasySwoole\Task\Protocol;
use EasySwoole\Task\Task;
use EasySwoole\Task\TaskStatus;
use EasySwoole\Task\Worker;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Swoole\Atomic;
use Swoole\Coroutine;
use Swoole\Coroutine\Socket;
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

final class DeliveryTask implements TaskInterface
{
    public function __construct(
        private int $responseBytes = 0,
        private float $serializeDelay = 0,
        private float $decodeDelay = 0
    ) {
    }

    public function __serialize(): array
    {
        if ($this->serializeDelay > 0) {
            Coroutine::sleep($this->serializeDelay);
        }
        return ['responseBytes' => $this->responseBytes, 'decodeDelay' => $this->decodeDelay];
    }

    public function run(int $taskId, int $workerIndex): mixed
    {
        return $this->decodeDelay > 0
            ? new DelayedResult($this->decodeDelay)
            : str_repeat('x', $this->responseBytes);
    }

    public function onException(Throwable $throwable, int $taskId, int $workerIndex): mixed
    {
        throw $throwable;
    }
}

final class DelayedResult
{
    public static bool $decoding = false;

    public function __construct(private float $delay)
    {
    }

    public function __wakeup(): void
    {
        self::$decoding = true;
        Coroutine::sleep($this->delay);
    }
}

final class TrackedReply
{
    public static Atomic $serializations;

    public function __serialize(): array
    {
        self::$serializations->add();
        return [];
    }
}

final class LateReplyTask implements TaskInterface
{
    public function __construct(private bool $fail = false)
    {
    }

    public function run(int $taskId, int $workerIndex): TrackedReply
    {
        Coroutine::sleep(0.3);
        if ($this->fail) {
            throw new RuntimeException('task failed');
        }
        return new TrackedReply();
    }

    public function onException(Throwable $throwable, int $taskId, int $workerIndex): TrackedReply
    {
        return new TrackedReply();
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
        $registry = new ProcessRegistry(8);
        $this->task->attachRegistry($registry);
        // 单独测试 Worker 的退出行为，不启动注册器的心跳定时器。
        $this->worker = new Worker($registry->getProcess('Lifecycle.TaskWorker.0')->getConfig());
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
        $pid = $this->worker->getSwooleProcess()->start();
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
        $this->worker->run($this->worker->getConfig()->getArg());
        self::assertSame([], $this->task->status());
        self::assertFileDoesNotExist($this->path);
    }

    public function testBindFailureRestoresUmaskAndRemovesStatus(): void
    {
        $config = new EasySwoole\Process\Socket\UnixProcessConfig($this->directory . '/missing/worker.sock');
        $config->setArg($this->worker->getConfig()->getArg());
        $this->worker = new Worker($config);
        $mask = umask(0027);
        try {
            Coroutine\run(function () use (&$error): void {
                try {
                    // 缺失目录时 Swoole 还可能在抛出绑定异常前发出警告。
                    @$this->worker->run($this->worker->getConfig()->getArg());
                } catch (RuntimeException $exception) {
                    $error = $exception;
                }
            });
            self::assertInstanceOf(RuntimeException::class, $error);
            self::assertStringContainsString(' bind ', $error->getMessage());
            self::assertSame(0027, umask());
            self::assertSame([], $this->task->status());
        } finally {
            umask($mask);
        }
    }

    public function testShutdownDuringBindingClosesLateListener(): void
    {
        $this->worker = new class($this->worker->getConfig()) extends Worker {
            protected function createSocket(): Socket
            {
                $this->onShutDown();
                return parent::createSocket();
            }
        };

        $this->start();
        $this->awaitExit();

        self::assertSame([], $this->task->status());
        self::assertFileDoesNotExist($this->path);
    }

    public function testShutdownAfterSocketPathDisappearsDoesNotWarn(): void
    {
        $warnings = new Atomic();
        $this->task->getConfig()->setOnWorkerStart(static function () use ($warnings): void {
            set_error_handler(static function () use ($warnings): bool {
                $warnings->add();
                return true;
            }, E_WARNING);
        });
        $this->start();
        $this->waitFor(fn () => ($this->task->status()[0]['accepting'] ?? 0) === 1);
        unlink($this->path);
        Process::kill($this->pid, SIGTERM);
        $this->awaitExit();
        self::assertSame(0, $warnings->get());
        self::assertSame([], $this->task->status());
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
            $this->worker = new Worker($this->worker->getConfig());
            $this->start();
            $this->waitFor(static fn () => $failed->get() === 1);
            self::assertSame([], $this->task->status());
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

        $this->worker = new Worker($this->worker->getConfig());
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

    private function startSingleSlotWorker(): void
    {
        $this->task->getConfig()->setMaxRunningNum(1);
        LifecycleTask::$gate = new Atomic();
        $this->start();
        $this->waitFor(fn () => ($this->task->status()[0]['accepting'] ?? 0) === 1);
    }

    private function sendPackage(TaskInterface $task, int $type, float $timeout): Socket
    {
        $package = new Package();
        $package->setTask($task);
        $package->setType($type);
        $package->setExpire(microtime(true) + $timeout);
        return $this->sendPacket(Protocol::pack(Protocol::encode($package)));
    }

    private function sendPacket(string $packet): Socket
    {
        $socket = new Socket(AF_UNIX, SOCK_STREAM, 0);
        $socket->connect($this->path, 0, 1);
        $socket->sendAll($packet, 1);
        return $socket;
    }

    private function readResponse(Socket $socket): array
    {
        $length = Protocol::packDataLength($socket->recvAll(4, 1));
        return Protocol::decodeResponse($socket->recvAll($length, 1));
    }

    public function testCancellationBeforeSendSkipsBusiness(): void
    {
        $this->startSingleSlotWorker();
        Coroutine\run(function () use (&$canceled, &$result): void {
            $id = Coroutine::create(function () use (&$result): void {
                $result = $this->task->sync(new DeliveryTask(serializeDelay: 0.3));
            });
            $canceled = Coroutine::cancel($id);
        });
        self::assertTrue($canceled);
        self::assertSame(0, $this->task->status()[0]['success']);
        self::assertSame(TaskStatus::ERROR_CANCELED, $result);
    }

    public function testCancellationAfterAdmissionKeepsSlotUntilBusinessCompletes(): void
    {
        $this->startSingleSlotWorker();
        Coroutine\run(function () use (&$result, &$canceled, &$busy): void {
            $id = Coroutine::create(function () use (&$result): void {
                $result = $this->task->sync(new LifecycleTask(true), 0);
            });
            $end = microtime(true) + 2;
            while (LifecycleTask::$gate->get() !== 1 && microtime(true) < $end) {
                Coroutine::sleep(0.005);
            }
            $canceled = Coroutine::cancel($id);
            $busy = $this->task->sync(new LifecycleTask());
            LifecycleTask::$gate->set(2);
        });
        $this->waitFor(fn () => $this->task->status()[0]['running'] === 0);
        self::assertTrue($canceled);
        self::assertSame(TaskStatus::ERROR_CANCELED, $result);
        self::assertSame(TaskStatus::ERROR_PROCESS_BUSY, $busy);
        self::assertSame(3, LifecycleTask::$gate->get());
        self::assertSame(1, $this->task->status()[0]['success']);
    }

    public function testSerializationAndDecodeShareOneBudget(): void
    {
        $this->startSingleSlotWorker();
        Coroutine\run(function () use (&$results): void {
            $results[] = $this->task->sync(new DeliveryTask(serializeDelay: 0.06), 0.01);
            $results[] = $this->task->sync(new DeliveryTask(serializeDelay: 0.1, decodeDelay: 0.15), 0.2);
            $results[] = $this->task->sync(new DeliveryTask(decodeDelay: 0.05), 0);
            $results[] = $this->task->sync(new DeliveryTask(3), -1);
        });
        self::assertSame(TaskStatus::ERROR_SOCK_TIMEOUT, $results[0]);
        self::assertSame(TaskStatus::ERROR_SOCK_TIMEOUT, $results[1]);
        self::assertInstanceOf(DelayedResult::class, $results[2]);
        self::assertSame('xxx', $results[3]);
        self::assertSame(3, $this->task->status()[0]['success']);
    }

    public function testCancelDuringResultDecodeDiscardsResult(): void
    {
        $this->startSingleSlotWorker();
        Coroutine\run(function () use (&$result, &$canceled): void {
            $id = Coroutine::create(function () use (&$result): void {
                $result = $this->task->sync(new DeliveryTask(decodeDelay: 0.3));
            });
            $end = microtime(true) + 2;
            while (!DelayedResult::$decoding && microtime(true) < $end) {
                Coroutine::sleep(0.005);
            }
            $canceled = Coroutine::cancel($id);
        });
        self::assertTrue(DelayedResult::$decoding);
        self::assertTrue($canceled);
        self::assertSame(TaskStatus::ERROR_CANCELED, $result);
        self::assertSame(1, $this->task->status()[0]['success']);
    }

    public function testExpiredSyncReplySkipsSerializationAndReleasesSlot(): void
    {
        TrackedReply::$serializations = new Atomic();
        $this->startSingleSlotWorker();
        foreach ([false, true] as $fail) {
            Coroutine\run(function () use ($fail, &$result): void {
                $result = $this->task->sync(new LateReplyTask($fail), 0.15);
            });
            self::assertSame(TaskStatus::ERROR_SOCK_TIMEOUT, $result);
            $this->waitFor(fn () => $this->task->status()[0]['running'] === 0);
        }
        self::assertSame(1, $this->task->status()[0]['success']);
        self::assertSame(1, $this->task->status()[0]['fail']);
        self::assertSame(0, TrackedReply::$serializations->get());

        Coroutine\run(function () use (&$next): void {
            $next = $this->task->sync(new LateReplyTask(), 0);
        });
        self::assertInstanceOf(TrackedReply::class, $next);
        self::assertSame(1, TrackedReply::$serializations->get());
    }

    public function testSlowReaderReleasesSlotBeforeDisconnecting(): void
    {
        $this->startSingleSlotWorker();
        Coroutine\run(function () use (&$running, &$next): void {
            $socket = $this->sendPackage(new DeliveryTask(1800000), Package::SYNC, 0.1);
            try {
                // 保持连接且不读响应，直到下一次投递完成。
                Coroutine::sleep(0.35);
                $running = $this->task->status()[0]['running'];
                $next = $this->task->sync(new DeliveryTask(2));
            } finally {
                $socket->close();
            }
        });
        self::assertSame(0, $running);
        self::assertSame('xx', $next);
        self::assertSame(2, $this->task->status()[0]['success']);
    }

    public function testAsyncAckClosesConnectionAndConcurrentRejectionReleasesOnlyItsSlot(): void
    {
        $this->startSingleSlotWorker();
        Coroutine\run(function () use (&$ack, &$eof, &$busy, &$running): void {
            $socket = $this->sendPackage(new LifecycleTask(true), Package::ASYNC, 1);
            try {
                $ack = $this->readResponse($socket);
                $eof = $socket->recv(1, 0.2);
                // 绕过客户端的负载快照，模拟两个调用方同时选中同一个 Worker。
                $other = $this->sendPackage(new LifecycleTask(), Package::SYNC, 1);
                $busy = $this->readResponse($other);
                $other->close();
                $running = $this->task->status()[0]['running'];
            } finally {
                LifecycleTask::$gate->set(2);
                $socket->close();
            }
        });
        $this->waitFor(fn () => $this->task->status()[0]['running'] === 0);
        self::assertIsInt($ack['data']);
        self::assertSame('', $eof);
        self::assertSame(TaskStatus::ERROR_PROCESS_BUSY, $busy['status']);
        self::assertSame(1, $running);
        self::assertSame(1, $this->task->status()[0]['success']);
    }

    public function testResponseSizeIncludesHeaderAndOversizeDoesNotFailBusiness(): void
    {
        $value = str_repeat('x', 600);
        $this->task->getConfig()->setMaxPackageSize(strlen(Protocol::encodeSuccess($value)) + 4);
        $this->startSingleSlotWorker();
        Coroutine\run(function () use (&$results): void {
            foreach ([600, 601, 3000000] as $size) {
                $results[] = $this->task->sync(new DeliveryTask($size));
            }
        });
        self::assertSame([$value, TaskStatus::ERROR_RESPONSE_TOO_LARGE, TaskStatus::ERROR_RESPONSE_TOO_LARGE], $results);
        self::assertSame(3, $this->task->status()[0]['success']);
        self::assertSame(0, $this->task->status()[0]['fail']);
    }

    public function testInvalidFramesAndExpiredTasksNeverEnterBusiness(): void
    {
        $this->task->getConfig()->setMaxPackageSize(1024);
        $this->startSingleSlotWorker();
        $results = [];
        Coroutine\run(function () use (&$results): void {
            // 临界长度可以进入反序列化，超出一字节仅需发送包头即可被拒绝。
            foreach ([pack('N', 0), Protocol::pack(str_repeat('x', 1020)), pack('N', 1021)] as $packet) {
                $socket = $this->sendPacket($packet);
                $results[] = $this->readResponse($socket)['status'];
                $socket->close();
            }
            foreach ([
                [Package::SYNC, -1],
                [Package::ASYNC, -1],
                [Package::SYNC, NAN],
                [Package::SYNC, INF],
            ] as [$type, $offset]) {
                $socket = $this->sendPackage(new LifecycleTask(), $type, $offset);
                $results[] = $this->readResponse($socket)['status'];
                $socket->close();
            }
        });
        self::assertSame([
            TaskStatus::ERROR_PROTOCOL_ERROR,
            TaskStatus::ERROR_ILLEGAL_PACKAGE,
            TaskStatus::ERROR_PACKAGE_TOO_LARGE,
            TaskStatus::ERROR_PACKAGE_EXPIRE,
            TaskStatus::ERROR_PACKAGE_EXPIRE,
            TaskStatus::ERROR_ILLEGAL_PACKAGE,
            TaskStatus::ERROR_ILLEGAL_PACKAGE,
        ], $results);
        self::assertSame(0, $this->task->status()[0]['success']);
        self::assertSame(0, $this->task->status()[0]['running']);
        Coroutine\run(function () use (&$id): void {
            $id = $this->task->async(new LifecycleTask());
        });
        self::assertSame(1, $id);
    }
}
