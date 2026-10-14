<?php


namespace EasySwoole\Task;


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

    function __destruct()
    {
        if ($this->client->isConnected()) {
            $this->client->close();
        }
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
        if ($this->client->isConnected()) {
            return $this->client->send($rawData, $timeOut);
        } else {
            return false;
        }
    }

    function recv(float $timeout = 0.1): ?string
    {
        if ($this->client->isConnected()) {
            $ret = $this->client->recv($timeout);
            if (!empty($ret)) {
                return $ret;
            } else {
                return null;
            }
        } else {
            return null;
        }
    }
}
