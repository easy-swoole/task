<?php

namespace EasySwoole\Task\Internal;

/** @internal 进程内用单调时钟计时，跨进程保留 Package 的 Unix 时间戳。 */
final class Deadline
{
    private function __construct(
        private readonly ?float $end,
        private readonly float $expire
    ) {
    }

    public static function after(float $seconds): self
    {
        if (!is_finite($seconds)) {
            throw new \InvalidArgumentException('push timeout must be finite');
        }
        if ($seconds <= 0) {
            return new self(null, -1.0);
        }
        return new self(hrtime(true) / 1e9 + $seconds, microtime(true) + $seconds);
    }

    public static function fromExpire(float $expire): self
    {
        $end = $expire > 0 ? hrtime(true) / 1e9 + ($expire - microtime(true)) : null;
        return new self($end, $expire);
    }

    public function expire(): float
    {
        return $this->expire;
    }

    /** -1 表示无截止时间，0 表示预算耗尽，不能再传入 Socket。 */
    public function remaining(): float
    {
        return $this->end === null ? -1.0 : max(0.0, $this->end - hrtime(true) / 1e9);
    }

    public function isExpired(): bool
    {
        return $this->remaining() === 0.0;
    }
}
