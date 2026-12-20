<?php

namespace SmartTeachCN\AliyunSms\Exceptions;

final class RateLimitedException extends \RuntimeException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct('SMS resend interval has not elapsed.');
    }
}
