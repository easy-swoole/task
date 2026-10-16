<?php

use EasySwoole\Task\Config;
use EasySwoole\Task\AbstractInterface\TaskInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    public static function invalidConfigurationProvider(): iterable
    {
        yield 'zero workers' => [static fn (Config $config) => $config->setWorkerNum(0)];
        yield 'too many workers' => [static fn (Config $config) => $config->setWorkerNum(Config::MAX_WORKER_NUM + 1)];
        yield 'zero concurrency' => [static fn (Config $config) => $config->setMaxRunningNum(0)];
        yield 'empty server name' => [static fn (Config $config) => $config->setServerName('')];
        yield 'server name with slash' => [static fn (Config $config) => $config->setServerName('bad/name')];
        yield 'empty temp directory' => [static fn (Config $config) => $config->setTempDir('')];
        yield 'zero package size' => [static fn (Config $config) => $config->setMaxPackageSize(0)];
        yield 'NaN timeout' => [static fn (Config $config) => $config->setPushTimeOut(NAN)];
        yield 'infinite timeout' => [static fn (Config $config) => $config->setPushTimeOut(INF)];
    }

    #[DataProvider('invalidConfigurationProvider')]
    public function testInvalidConfigurationIsRejected(callable $configure): void
    {
        $this->expectException(InvalidArgumentException::class);
        $configure(new Config());
    }

    public function testNonPositivePushTimeOutStillDisablesExpiration(): void
    {
        $config = new Config();
        $config->setPushTimeOut(-1);

        self::assertSame(-1.0, $config->getPushTimeOut());
    }

    public function testWorkerCallbacksAreCallableAndCanBeRetrieved(): void
    {
        $config = new Config();
        $onException = static function (): void {};
        $onWorkerStart = static function (): void {};

        self::assertNull($config->getOnException());
        self::assertNull($config->getOnWorkerStart());

        $config->setOnException($onException);
        $config->setOnWorkerStart($onWorkerStart);

        self::assertSame($onException, $config->getOnException());
        self::assertSame($onWorkerStart, $config->getOnWorkerStart());
    }

    public function testWorkerCallbacksRejectNonCallableValues(): void
    {
        $config = new Config();

        foreach (['setOnException', 'setOnWorkerStart'] as $setter) {
            try {
                $config->{$setter}('not-a-function');
                self::fail($setter . ' accepted a non-callable value');
            } catch (TypeError) {
                self::assertNull(
                    $setter === 'setOnException'
                        ? $config->getOnException()
                        : $config->getOnWorkerStart()
                );
            }
        }
    }

    public function testTaskRegistryIsOptionalWhitelist(): void
    {
        $config = new Config();
        self::assertTrue($config->isTaskAllowed(ConfigTaskFixture::class));

        $config->addRegistryTask(ConfigTaskFixture::class);
        $config->addRegistryTask(ConfigTaskFixture::class);
        self::assertTrue($config->isTaskAllowed(ConfigTaskFixture::class));
        self::assertFalse($config->isTaskAllowed(OtherConfigTaskFixture::class));
        self::assertSame([ConfigTaskFixture::class], $config->getTaskRegistry());
    }

    public function testRegistryRejectsClassThatDoesNotImplementTaskInterface(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('registry task must implement TaskInterface');

        (new Config())->addRegistryTask(stdClass::class);
    }
}

class ConfigTaskFixture implements TaskInterface
{
    public function run(int $taskId, int $workerIndex): mixed { return null; }
    public function onException(Throwable $throwable, int $taskId, int $workerIndex): mixed { return null; }
}

final class OtherConfigTaskFixture extends ConfigTaskFixture
{
}
