<?php

use EasySwoole\Task\Config;
use EasySwoole\Task\AbstractInterface\TaskInterface;
use EasySwoole\Task\Task;
use EasySwoole\Task\TaskStatus;
use PHPUnit\Framework\TestCase;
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

    public function testPushDeadlineUsesRemainingTime(): void
    {
        $task = new Task();
        $remaining = new ReflectionMethod($task, 'remainingPushTime');
        $timedOut = new ReflectionMethod($task, 'isPushTimedOut');

        self::assertSame(-1.0, $remaining->invoke($task, null));
        self::assertFalse($timedOut->invoke($task, null));
        self::assertSame(0.0, $remaining->invoke($task, microtime(true) - 1));
        self::assertTrue($timedOut->invoke($task, microtime(true) - 1));

        $future = microtime(true) + 1;
        self::assertGreaterThan(0.0, $remaining->invoke($task, $future));
        self::assertFalse($timedOut->invoke($task, $future));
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
