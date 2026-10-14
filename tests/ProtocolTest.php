<?php

use EasySwoole\Task\Protocol;
use EasySwoole\Task\TaskStatus;
use PHPUnit\Framework\TestCase;

final class ProtocolTest extends TestCase
{
    public function testSerializedPayloadRoundTrip(): void
    {
        $data = ['taskClass' => 'ExampleTask', 'payload' => ['id' => 1]];

        self::assertSame($data, Protocol::decode(Protocol::encode($data)));
    }

    public function testInvalidSerializedPayloadIsRejected(): void
    {
        $this->expectException(UnexpectedValueException::class);
        Protocol::decode('invalid-serialized-payload');
    }

    public function testStructuredResponsesKeepBusinessIntegersDistinctFromStatuses(): void
    {
        $success = Protocol::decodeResponse(Protocol::encodeSuccess(-5));
        $failure = Protocol::decodeResponse(
            Protocol::encodeStatus(TaskStatus::ERROR_TASK_ERROR)
        );

        self::assertSame(-5, $success['data']);
        self::assertNull($success['status']);
        self::assertSame(TaskStatus::ERROR_TASK_ERROR, $failure['status']);
    }

    public function testSerializableObjectCanBeReturned(): void
    {
        $value = new stdClass();
        $value->name = 'result';

        $response = Protocol::decodeResponse(Protocol::encodeSuccess($value));

        self::assertInstanceOf(stdClass::class, $response['data']);
        self::assertSame('result', $response['data']->name);
    }

}
