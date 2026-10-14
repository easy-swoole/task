<?php

use EasySwoole\Task\Package;
use EasySwoole\Task\AbstractInterface\TaskInterface;
use PHPUnit\Framework\TestCase;

final class SerializableTaskFixture implements TaskInterface
{
    public function __construct(private int $captured)
    {
    }

    public function run(int $taskId, int $workerIndex): mixed
    {
        return $this->captured + $taskId;
    }

    public function onException(Throwable $throwable, int $taskId, int $workerIndex): mixed
    {
        return null;
    }
}

final class PackageTest extends TestCase
{
    public function testTaskInterfaceSurvivesSerialization(): void
    {
        $package = new Package();
        $package->setType(Package::ASYNC);
        $package->setTask(new SerializableTaskFixture(7));
        $package->setExpire(123.5);

        $restored = unserialize(serialize($package));

        self::assertSame(10, $restored->getTask()->run(3, 0));
        self::assertSame(Package::ASYNC, $restored->getType());
        self::assertSame(123.5, $restored->getExpire());
    }
}
