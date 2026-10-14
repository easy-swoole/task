<?php

use EasySwoole\Task\AbstractInterface\TaskInterface;
use EasySwoole\Task\Config;
use EasySwoole\Task\Package;
use EasySwoole\Task\Protocol;
use EasySwoole\Task\TaskStatus;
use EasySwoole\Task\Worker;
use PHPUnit\Framework\TestCase;
use Swoole\Table;

final class WorkerTest extends TestCase
{
    private Worker $worker;

    protected function setUp(): void
    {
        $this->worker = (new ReflectionClass(Worker::class))->newInstanceWithoutConstructor();
        $this->setProperty('taskConfig', new Config());
        $this->setProperty('workerIndex', 0);
    }

    public function testPackageLengthBoundaries(): void
    {
        self::assertFalse($this->invoke('isPackageLengthValid', 0));
        self::assertTrue($this->invoke('isPackageLengthValid', 2 * 1024 * 1024 - 4));
        self::assertFalse($this->invoke('isPackageLengthValid', 2 * 1024 * 1024 - 3));
    }

    public function testPackageTypeAndTaskAreValidated(): void
    {
        $valid = new Package();
        $valid->setType(Package::SYNC);
        $valid->setTask(new WorkerTaskFixture());
        self::assertTrue($this->invoke('isPackageValid', $valid));

        $invalidType = clone $valid;
        $invalidType->setType(999);
        self::assertFalse($this->invoke('isPackageValid', $invalidType));
        self::assertFalse($this->invoke('isPackageValid', 1));

    }

    public function testConfiguredTaskRegistryRejectsUnregisteredTask(): void
    {
        $config = new Config();
        $config->addRegistryTask(WorkerTaskFixture::class);
        $this->setProperty('taskConfig', $config);

        $allowed = new Package();
        $allowed->setType(Package::SYNC);
        $allowed->setTask(new WorkerTaskFixture());
        self::assertTrue($this->invoke('isPackageValid', $allowed));

        $blocked = clone $allowed;
        $blocked->setTask(new UnregisteredWorkerTaskFixture());
        self::assertFalse($this->invoke('isPackageValid', $blocked));
    }

    public function testExpirationBoundaries(): void
    {
        $expired = new Package();
        $expired->setExpire(microtime(true) - 1);
        self::assertTrue($this->invoke('isPackageExpired', $expired));

        $future = new Package();
        $future->setExpire(microtime(true) + 1);
        self::assertFalse($this->invoke('isPackageExpired', $future));

        $disabled = new Package();
        $disabled->setExpire(-1);
        self::assertFalse($this->invoke('isPackageExpired', $disabled));
    }

    public function testOversizedSyncReplyReturnsDedicatedStatus(): void
    {
        $config = new Config();
        $config->setMaxPackageSize(Config::MIN_PACKAGE_SIZE);
        $this->setProperty('taskConfig', $config);

        $encoded = $this->invoke('encodeSuccess', str_repeat('x', 1024), true);
        $response = Protocol::decodeResponse($encoded);

        self::assertSame(TaskStatus::ERROR_RESPONSE_TOO_LARGE, $response['status']);
    }

    public function testReplyWithinLimitIsPreserved(): void
    {
        $reply = 'ok';
        $config = $this->getProperty('taskConfig');
        $encoded = $this->invoke('encodeSuccess', $reply, true);
        $response = Protocol::decodeResponse($encoded);

        self::assertSame($reply, $response['data']);
    }

    public function testHandledTaskExceptionIsCountedAsFailure(): void
    {
        $table = new Table(1);
        $table->column('running', Table::TYPE_INT, 8);
        $table->column('success', Table::TYPE_INT, 8);
        $table->column('fail', Table::TYPE_INT, 8);
        $table->create();
        $table->set('0', ['running' => 0, 'success' => 0, 'fail' => 0]);
        $this->setProperty('infoTable', $table);

        $task = new class implements TaskInterface {
            public function run(int $taskId, int $workerIndex): mixed
            {
                throw new RuntimeException('failure');
            }

            public function onException(Throwable $throwable, int $taskId, int $workerIndex): mixed
            {
                return 'handled';
            }
        };
        $package = new Package();
        $package->setTask($task);

        self::assertSame('handled', $this->invoke('runTask', $package, 1));
        self::assertSame(0, $table->get('0', 'success'));
        self::assertSame(1, $table->get('0', 'fail'));
    }

    public function testSyncReplyIsSerializedOnlyOnce(): void
    {
        $table = new Table(1);
        $table->column('running', Table::TYPE_INT, 8);
        $table->column('success', Table::TYPE_INT, 8);
        $table->column('fail', Table::TYPE_INT, 8);
        $table->create();
        $table->set('0', ['running' => 0, 'success' => 0, 'fail' => 0]);
        $this->setProperty('infoTable', $table);

        SerializableReplyFixture::$serializeCount = 0;
        $package = new Package();
        $package->setTask(new ReplyTaskFixture());
        $encoded = $this->invoke('runTask', $package, 1, true);

        self::assertSame(1, SerializableReplyFixture::$serializeCount);
        self::assertInstanceOf(
            SerializableReplyFixture::class,
            Protocol::decodeResponse($encoded)['data']
        );
        self::assertSame(1, $table->get('0', 'success'));
    }

    public function testUnhandledTaskExceptionReachesWorkerCallbackOnlyOnce(): void
    {
        $callbackCount = 0;
        $config = new Config();
        $config->setOnException(static function () use (&$callbackCount): void {
            $callbackCount++;
        });
        $this->setProperty('taskConfig', $config);

        $table = new Table(1);
        $table->column('fail', Table::TYPE_INT, 8);
        $table->create();
        $table->set('0', ['fail' => 0]);
        $this->setProperty('infoTable', $table);

        $task = new class implements TaskInterface {
            public function run(int $taskId, int $workerIndex): mixed
            {
                throw new RuntimeException('task failed');
            }

            public function onException(Throwable $throwable, int $taskId, int $workerIndex): mixed
            {
                throw new RuntimeException('task exception handler failed', 0, $throwable);
            }
        };
        $package = new Package();
        $package->setTask($task);

        try {
            $this->invoke('runTask', $package, 1);
            self::fail('unhandled task exception was swallowed');
        } catch (RuntimeException $throwable) {
            // runTask 只记录失败并上抛，最外层 onAccept 捕获后再调用一次 Worker 回调。
            self::assertSame(0, $callbackCount);
            $this->invoke('onException', $throwable);
        }

        self::assertSame(1, $callbackCount);
        self::assertSame(1, $table->get('0', 'fail'));
    }

    public function testLastRunningTaskRemovesWorkerRowDuringShutdown(): void
    {
        $table = new Table(1);
        $table->column('running', Table::TYPE_INT, 8);
        $table->create();
        $table->set('0', ['running' => 2]);
        $this->setProperty('infoTable', $table);
        $this->setProperty('isShutDown', true);

        $this->invoke('releaseRunningSlot');
        self::assertSame(1, $table->get('0', 'running'));

        $this->invoke('releaseRunningSlot');
        self::assertFalse($table->exist('0'));
    }

    private function invoke(string $method, ...$arguments)
    {
        return (new ReflectionMethod($this->worker, $method))->invoke($this->worker, ...$arguments);
    }

    private function setProperty(string $property, $value): void
    {
        (new ReflectionProperty($this->worker, $property))->setValue($this->worker, $value);
    }

    private function getProperty(string $property): mixed
    {
        return (new ReflectionProperty($this->worker, $property))->getValue($this->worker);
    }
}

class WorkerTaskFixture implements TaskInterface
{
    public function run(int $taskId, int $workerIndex): mixed
    {
        return null;
    }

    public function onException(Throwable $throwable, int $taskId, int $workerIndex): mixed
    {
        return null;
    }
}

final class UnregisteredWorkerTaskFixture extends WorkerTaskFixture
{
}

final class ReplyTaskFixture implements TaskInterface
{
    public function run(int $taskId, int $workerIndex): mixed
    {
        return new SerializableReplyFixture();
    }

    public function onException(Throwable $throwable, int $taskId, int $workerIndex): mixed
    {
        return null;
    }
}

final class SerializableReplyFixture
{
    public static int $serializeCount = 0;

    public function __serialize(): array
    {
        self::$serializeCount++;
        return [];
    }
}
