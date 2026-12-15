<?php


namespace EasySwoole\Task;


enum TaskStatus: int
{
    case ERROR_PROCESS_BUSY = -2;
    case ERROR_PROTOCOL_ERROR = -3;
    case ERROR_ILLEGAL_PACKAGE = -4;
    case ERROR_TASK_ERROR = -5;
    case ERROR_PACKAGE_EXPIRE = -6;
    case ERROR_SOCK_TIMEOUT = -7;
    case ERROR_PACKAGE_TOO_LARGE = -8;
    case ERROR_RESPONSE_TOO_LARGE = -9;
    case ERROR_TRANSPORT_ERROR = -10;
    case ERROR_CANCELED = -11;

    public function message(): string
    {
        return match ($this) {
            self::ERROR_PROCESS_BUSY => 'task process busy',
            self::ERROR_PROTOCOL_ERROR => 'task package protocol error',
            self::ERROR_ILLEGAL_PACKAGE => 'task package illegal',
            self::ERROR_TASK_ERROR => 'task run error',
            self::ERROR_PACKAGE_EXPIRE => 'task package expire',
            self::ERROR_SOCK_TIMEOUT => 'task sock timeout',
            self::ERROR_PACKAGE_TOO_LARGE => 'task package too large',
            self::ERROR_RESPONSE_TOO_LARGE => 'task response too large',
            self::ERROR_TRANSPORT_ERROR => 'task transport error',
            self::ERROR_CANCELED => 'task canceled',
        };
    }
}
