<?php

use EasySwoole\Task\TaskStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TaskStatusTest extends TestCase
{
    public static function statusProvider(): iterable
    {
        yield [TaskStatus::ERROR_PROCESS_BUSY, -2, 'task process busy'];
        yield [TaskStatus::ERROR_PROTOCOL_ERROR, -3, 'task package protocol error'];
        yield [TaskStatus::ERROR_ILLEGAL_PACKAGE, -4, 'task package illegal'];
        yield [TaskStatus::ERROR_TASK_ERROR, -5, 'task run error'];
        yield [TaskStatus::ERROR_PACKAGE_EXPIRE, -6, 'task package expire'];
        yield [TaskStatus::ERROR_SOCK_TIMEOUT, -7, 'task sock timeout'];
        yield [TaskStatus::ERROR_PACKAGE_TOO_LARGE, -8, 'task package too large'];
        yield [TaskStatus::ERROR_RESPONSE_TOO_LARGE, -9, 'task response too large'];
        yield [TaskStatus::ERROR_TRANSPORT_ERROR, -10, 'task transport error'];
        yield [TaskStatus::ERROR_CANCELED, -11, 'task canceled'];
    }

    #[DataProvider('statusProvider')]
    public function testStatusValueAndMessage(TaskStatus $status, int $value, string $message): void
    {
        self::assertSame($value, $status->value);
        self::assertSame($message, $status->message());
        self::assertSame($status, TaskStatus::from($value));
    }
}
