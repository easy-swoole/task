<?php


namespace EasySwoole\Task;


use EasySwoole\Task\Internal\Deadline;
use Swoole\Coroutine;
use Swoole\Coroutine\Client;

class UnixClient
{
    private Client $client;

    function __construct(string $unixSock, $maxSize, float $connectTimeOut = 0.0)
    {
        $this->client = new Client(SWOOLE_UNIX_STREAM);
        // 启用长度协议后，recv() 只会返回一帧完整响应，并由底层拒绝超过上限的数据包。
        $this->client->set(
            [
                'open_length_check'     => true,
                'package_length_type'   => 'N',
                'package_length_offset' => 0,
                'package_body_offset'   => 4,
                'package_max_length'    => $maxSize
            ]
        );
        $this->client->connect($unixSock, 0, $connectTimeOut);
    }

    /** @internal 每个请求只投递一次，收发共享调用方的截止时间。 */
    public static function request(string $path, int $maxSize, string $packet, Deadline $deadline): string|TaskStatus
    {
        $timeout = $deadline->remaining();
        if ($timeout === 0.0) {
            return TaskStatus::ERROR_SOCK_TIMEOUT;
        }
        $client = new self($path, $maxSize, $timeout);
        try {
            $timeout = $deadline->remaining();
            if (!$client->isConnected() || self::isCanceled() || $timeout === 0.0) {
                return $client->failure($deadline);
            }
            if ($client->send($packet, $timeout) !== strlen($packet)) {
                return $client->failure($deadline);
            }

            $timeout = $deadline->remaining();
            if (self::isCanceled() || $timeout === 0.0) {
                return $client->failure($deadline);
            }
            $response = $client->recv($timeout);
            if ($response === null || self::isCanceled() || $deadline->isExpired()) {
                return $client->failure($deadline);
            }
            return $response;
        } finally {
            $client->close();
        }
    }

    /** @internal */
    public static function isCanceled(): bool
    {
        return Coroutine::getCid() >= 0 && Coroutine::isCanceled();
    }

    private function failure(Deadline $deadline): TaskStatus
    {
        $error = $this->client->errCode;
        if (self::isCanceled() || $error === SWOOLE_ERROR_CO_CANCELED) {
            return TaskStatus::ERROR_CANCELED;
        }
        if ($deadline->isExpired() || $error === SOCKET_ETIMEDOUT) {
            return TaskStatus::ERROR_SOCK_TIMEOUT;
        }
        return $error === SWOOLE_ERROR_PACKAGE_LENGTH_TOO_LARGE
            ? TaskStatus::ERROR_PROTOCOL_ERROR
            : TaskStatus::ERROR_TRANSPORT_ERROR;
    }

    function __destruct()
    {
        $this->close();
    }

    function close(): void
    {
        if ($this->client->isConnected()) {
            $this->client->close();
        }
    }

    function isConnected(): bool
    {
        return $this->client->isConnected();
    }

    function send(string $rawData, float $timeOut = 0.0): int|false
    {
        return $this->isConnected() ? $this->client->send($rawData, $timeOut) : false;
    }

    function recv(float $timeout = 0.1): ?string
    {
        if (!$this->isConnected()) {
            return null;
        }
        $response = $this->client->recv($timeout);
        return is_string($response) && $response !== '' ? $response : null;
    }
}
