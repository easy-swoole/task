<?php


namespace EasySwoole\Task;


class Protocol
{
    public const VERSION = 1;

    public static function encode(mixed $data): string
    {
        // 任务对象可能携带 DTO 等复杂状态，因此协议直接使用 PHP 原生序列化。
        return serialize($data);
    }

    public static function decode(string $payload, array|bool $allowedClasses = false): mixed
    {
        // allowed_classes 由调用位置决定：请求和同步响应需要还原对象，其他场景默认禁止对象实例化。
        $value = @unserialize($payload, ['allowed_classes' => $allowedClasses]);
        if ($value === false && $payload !== serialize(false)) {
            throw new \UnexpectedValueException('invalid serialized payload');
        }
        return $value;
    }

    public static function encodeSuccess(mixed $data): string
    {
        return self::encode([
            'version' => self::VERSION,
            'success' => true,
            'code' => null,
            'data' => $data,
        ]);
    }

    public static function encodeStatus(TaskStatus $status): string
    {
        // 错误状态与业务返回值分字段传输，避免业务返回负整数时被误识别为状态码。
        return self::encode([
            'version' => self::VERSION,
            'success' => false,
            'code' => $status->value,
            'data' => null,
        ]);
    }

    /**
     * @return array{success: bool, status: ?TaskStatus, data: mixed}
     */
    public static function decodeResponse(string $payload): array
    {
        // 同步任务允许返回可序列化对象，因此客户端需要完整恢复响应数据。
        $response = self::decode($payload, true);
        if (!is_array($response)
            || ($response['version'] ?? null) !== self::VERSION
            || !is_bool($response['success'] ?? null)
            || !array_key_exists('code', $response)
            || !array_key_exists('data', $response)) {
            throw new \UnexpectedValueException('invalid protocol response');
        }

        $status = null;
        if ($response['code'] !== null) {
            if (!is_int($response['code'])) {
                throw new \UnexpectedValueException('invalid protocol status');
            }
            $status = TaskStatus::tryFrom($response['code']);
            if ($status === null) {
                throw new \UnexpectedValueException('unknown protocol status');
            }
        }
        if ($response['success'] === false && $status === null) {
            throw new \UnexpectedValueException('failed response requires a status');
        }
        if ($response['success'] === true && $status !== null) {
            throw new \UnexpectedValueException('protocol success flag conflicts with status');
        }

        return ['success' => $response['success'], 'status' => $status, 'data' => $response['data']];
    }

    public static function pack(string $data): string
    {
        // 使用 4 字节网络字节序长度头，客户端和 Worker 都按完整帧限制 maxPackageSize。
        return pack('N', strlen($data)) . $data;
    }

    public static function packDataLength(string $head): int
    {
        return unpack('N', $head)[1];
    }

    public static function unpack(string $data): string
    {
        return substr($data, 4);
    }
}
