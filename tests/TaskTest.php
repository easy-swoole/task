<?php

use EasySwoole\Process\AbstractProcess;
use EasySwoole\Process\ProcessConfig;
use EasySwoole\Process\ProcessRegistry;
use EasySwoole\Task\Config;
use EasySwoole\Task\Exception\Exception as TaskException;
use EasySwoole\Task\Internal\Deadline;
use EasySwoole\Task\Protocol;
use EasySwoole\Task\AbstractInterface\TaskInterface;
use EasySwoole\Task\Task;
use EasySwoole\Task\TaskStatus;
use EasySwoole\Task\Worker;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Swoole\Coroutine\Socket;
use Swoole\Table;

final class LargeTaskFixture implements TaskInterface
{
    public function __construct(private string $value = '')
    {
    }

    public function run(int $taskId, int $workerIndex): mixed
    {
        return $this->value;
    }

    public function onException(Throwable $throwable, int $taskId, int $workerIndex): mixed
    {
        return null;
    }
}

final class UnserializableTaskFixture implements TaskInterface
{
    private mixed $callback;

    public function __construct()
    {
        $this->callback = static fn () => null;
    }

    public function run(int $taskId, int $workerIndex): mixed
    {
        return null;
    }

    public function onException(Throwable $throwable, int $taskId, int $workerIndex): mixed
    {
        return null;
    }
}

final class TaskTest extends TestCase
{
    public function testCallerCanRegisterOtherProcessesAlongsideTaskWorkers(): void
    {
        $config = new Config();
        $config->setWorkerNum(2);
        $config->setServerName('Demo');
        $config->setTempDir('/tmp');
        $task = new Task($config);
        $registry = new ProcessRegistry(8);
        $task->attachRegistry($registry);
        $bridgeConfig = new ProcessConfig('bridge');
        $bridgeConfig->setProcessName('Bridge')->setProcessGroup('App');
        $bridge = new class($bridgeConfig) extends AbstractProcess {
            protected function run(mixed $arg): void {}
        };
        $registry->addProcess($bridge);

        self::assertCount(3, $registry->getProcessList());
        self::assertSame($bridge, $registry->getProcess('bridge'));
        foreach ([0, 1] as $index) {
            $worker = $registry->getProcess("Demo.TaskWorker.{$index}");
            self::assertInstanceOf(Worker::class, $worker);
            self::assertSame("/tmp/Demo.TaskWorker.{$index}.sock", $worker->getConfig()->getSocketFile());
        }
        self::assertSame([], $task->status());
        self::assertSame([], $registry->getProcessInfoList());
    }

    public function testTaskCannotBeRegisteredWithTwoRegistries(): void
    {
        $config = new Config();
        $config->setTempDir('/tmp');
        $task = new Task($config);
        $task->attachRegistry(new ProcessRegistry(8));
        $this->expectException(TaskException::class);
        $task->attachRegistry(new ProcessRegistry(8));
    }

    public function testFailedWorkerValidationLeavesRegistryUntouchedAndAllowsRetry(): void
    {
        $config = new Config();
        $config->setWorkerNum(11);
        $config->setServerName('Demo');
        // 编号 0 到 9 的路径刚好 100 字节，编号 10 超出限制。
        $config->setTempDir(str_repeat('x', Task::MAX_UNIX_SOCKET_PATH_LENGTH - strlen('/Demo.TaskWorker.0.sock')));
        $task = new Task($config);
        $registry = new ProcessRegistry(16);
        try {
            $task->attachRegistry($registry);
            self::fail('Expected the last Worker path to exceed the limit');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('unix socket path', $error->getMessage());
        }
        self::assertSame([], $registry->getProcessList());
        $config->setTempDir('/tmp');
        $task->attachRegistry($registry);
        self::assertCount(11, $registry->getProcessList());
    }

    public function testInvalidTaskIsRejectedBeforeConnecting(): void
    {
        $this->expectException(TypeError::class);
        (new Task())->sync(new stdClass());
    }

    public function testOversizedTaskPackageIsRejectedBeforeConnecting(): void
    {
        $config = new Config();
        $config->setMaxPackageSize(Config::MIN_PACKAGE_SIZE);
        $task = new Task($config);
        $value = new LargeTaskFixture(str_repeat('x', 1024));

        self::assertSame(TaskStatus::ERROR_PACKAGE_TOO_LARGE, $task->sync($value));
        self::assertSame('task package too large', TaskStatus::ERROR_PACKAGE_TOO_LARGE->message());
    }

    public function testClosureTaskIsRejected(): void
    {
        $this->expectException(TypeError::class);
        (new Task())->sync(static fn () => null);
    }

    public function testPublicApiDoesNotExposeWorkerSelection(): void
    {
        $async = new ReflectionMethod(Task::class, 'async');
        $sync = new ReflectionMethod(Task::class, 'sync');

        self::assertSame(2, $async->getNumberOfParameters());
        self::assertSame(
            ['task', 'pushTimeOut'],
            array_map(static fn (ReflectionParameter $parameter) => $parameter->getName(), $async->getParameters())
        );
        self::assertSame(2, $sync->getNumberOfParameters());
        self::assertSame(
            ['task', 'pushTimeOut'],
            array_map(static fn (ReflectionParameter $parameter) => $parameter->getName(), $sync->getParameters())
        );
        self::assertSame(TaskInterface::class, (string) $async->getParameters()[0]->getType());
        self::assertSame(TaskInterface::class, (string) $sync->getParameters()[0]->getType());
    }

    public function testTaskInterfaceWithUnserializableStateIsRejectedBeforeConnecting(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('task package must be serializable');
        (new Task())->sync(new UnserializableTaskFixture());
    }

    public function testExpiredAndDisabledDeadlinesAreDistinct(): void
    {
        $expired = Deadline::fromExpire(microtime(true) - 0.0001);
        self::assertTrue($expired->isExpired());
        self::assertSame(0.0, $expired->remaining());

        $disabled = Deadline::fromExpire(Deadline::after(0)->expire());
        self::assertFalse($disabled->isExpired());
        self::assertSame(-1.0, $disabled->remaining());

        $future = Deadline::fromExpire(Deadline::after(1)->expire());
        self::assertGreaterThan(0.0, $future->remaining());
        self::assertLessThanOrEqual(1.0, $future->remaining());
    }

    private function createTaskWithSocketPath(): array
    {
        $config = new Config();
        $config->setWorkerNum(1);
        $config->setTempDir('/tmp');
        $config->setServerName('task-test-' . bin2hex(random_bytes(6)));
        $task = new Task($config);
        $registry = new ProcessRegistry(8);
        $task->attachRegistry($registry);
        $path = $registry->getProcess($config->getServerName() . '.TaskWorker.0')->getConfig()->getSocketFile();
        $this->taskTable($task)->set('0', ['accepting' => 1]);
        return [$task, $path];
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOnlyAsyncSuccessRequiresAPositiveIntegerId(): void
    {
        [$task, $path] = $this->createTaskWithSocketPath();
        $invalidIds = [0, -1, '42', 1.5, true, false, [], null];
        $results = [];
        Coroutine\run(static function () use ($task, $path, $invalidIds, &$results): void {
            $server = new Socket(AF_UNIX, SOCK_STREAM, 0);
            $server->bind($path);
            $server->listen();
            try {
                $respond = static function (string $reply) use ($server): void {
                    Coroutine::create(static function () use ($server, $reply): void {
                        $peer = $server->accept(1);
                        $length = Protocol::packDataLength($peer->recvAll(4, 1));
                        $peer->recvAll($length, 1);
                        $peer->sendAll(Protocol::pack($reply), 1);
                        $peer->close();
                    });
                };
                foreach ([...$invalidIds, 42] as $id) {
                    $respond(Protocol::encodeSuccess($id));
                    $results[] = $task->async(new LargeTaskFixture());
                }
                $respond(Protocol::encodeStatus(TaskStatus::ERROR_PROCESS_BUSY));
                $results[] = $task->async(new LargeTaskFixture());
                $respond(Protocol::encodeSuccess(-1));
                $results[] = $task->sync(new LargeTaskFixture());
            } finally {
                $server->close();
            }
        });
        self::assertSame([
            ...array_fill(0, count($invalidIds), TaskStatus::ERROR_PROTOCOL_ERROR),
            42, TaskStatus::ERROR_PROCESS_BUSY, -1,
        ], $results);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTransportFailureProtocolErrorAndTimeoutAreDistinct(): void
    {
        [$task, $path] = $this->createTaskWithSocketPath();
        $results = [];
        Coroutine\run(static function () use ($task, $path, &$results): void {
            // 状态表已有记录，监听端尚未建立。
            $results[] = $task->sync(new LargeTaskFixture());
            $server = new Socket(AF_UNIX, SOCK_STREAM, 0);
            $server->bind($path);
            $server->listen();
            try {
                Coroutine::create(static function () use ($server): void {
                    foreach (['eof', 'invalid', 'timeout'] as $mode) {
                        $peer = $server->accept(1);
                        try {
                            $length = Protocol::packDataLength($peer->recvAll(4, 1));
                            $peer->recvAll($length, 1);
                            if ($mode === 'invalid') {
                                $peer->sendAll(Protocol::pack('broken'), 1);
                            } elseif ($mode === 'timeout') {
                                Coroutine::sleep(0.2);
                            }
                        } finally {
                            $peer->close();
                        }
                    }
                });
                $results[] = $task->sync(new LargeTaskFixture());
                $results[] = $task->sync(new LargeTaskFixture());
                $results[] = $task->sync(new LargeTaskFixture(), 0.05);
            } finally {
                $server->close();
            }
        });
        self::assertSame([
            TaskStatus::ERROR_TRANSPORT_ERROR,
            TaskStatus::ERROR_TRANSPORT_ERROR,
            TaskStatus::ERROR_PROTOCOL_ERROR,
            TaskStatus::ERROR_SOCK_TIMEOUT,
        ], $results);
    }

    public function testLeastLoadedWorkerIsSelectedFromSharedTable(): void
    {
        $config = new Config();
        $config->setWorkerNum(3);
        $config->setMaxRunningNum(3);
        $task = new Task($config);
        $table = $this->taskTable($task);
        $table->set('0', ['accepting' => 1, 'running' => 2]);
        $table->set('1', ['accepting' => 1, 'running' => 0]);
        $table->set('2', ['accepting' => 1, 'running' => 1]);

        $select = new ReflectionMethod($task, 'selectIdleWorkerId');
        self::assertSame(1, $select->invoke($task));
    }

    public function testFullAndUnavailableWorkersAreNotSelected(): void
    {
        $config = new Config();
        $config->setWorkerNum(3);
        $config->setMaxRunningNum(2);
        $task = new Task($config);
        $table = $this->taskTable($task);
        $table->set('0', ['accepting' => 1, 'running' => 2]);
        $table->set('1', ['accepting' => 1, 'running' => 2]);

        $select = new ReflectionMethod($task, 'selectIdleWorkerId');
        self::assertNull($select->invoke($task));
    }

    public function testWorkerThatIsNotAcceptingIsNotSelected(): void
    {
        $config = new Config();
        $config->setWorkerNum(2);
        $task = new Task($config);
        $table = $this->taskTable($task);
        $table->set('0', ['accepting' => 0, 'running' => 0]);
        $table->set('1', ['accepting' => 1, 'running' => 1]);

        $select = new ReflectionMethod($task, 'selectIdleWorkerId');
        self::assertSame(1, $select->invoke($task));
    }

    public function testCallTimeoutMustBeFinite(): void
    {
        $task = new Task();

        foreach ([NAN, INF, -INF] as $timeout) {
            try {
                $task->sync(new LargeTaskFixture(), $timeout);
                self::fail('non-finite timeout was accepted');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('push timeout must be finite', $exception->getMessage());
            }
        }
    }

    public function testUnixSocketPathLengthBoundary(): void
    {
        $config = new Config();
        $config->setServerName('S');
        $suffix = '/S.TaskWorker.0.sock';
        $config->setTempDir(str_repeat('a', Task::MAX_UNIX_SOCKET_PATH_LENGTH - strlen($suffix)));
        $task = new Task($config);
        $method = new ReflectionMethod($task, 'idToUnixName');

        $socketFile = $method->invoke($task, 0);
        self::assertSame(Task::MAX_UNIX_SOCKET_PATH_LENGTH, strlen($socketFile));

        $config->setTempDir($config->getTempDir() . 'a');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('unix socket path must not exceed 100 bytes');
        $method->invoke($task, 0);
    }

    private function taskTable(Task $task): Table
    {
        return (new ReflectionProperty($task, 'table'))->getValue($task);
    }
}
