<?php

namespace SmartTeachCN\AliyunSms\Exceptions;

final class SendFailedException extends \RuntimeException
{
    public function __construct(
        public readonly bool $outcomeUnknown = true,
        public readonly ?string $providerCode = null,
        public readonly ?string $providerMessage = null,
        public readonly ?string $requestId = null,
        public readonly ?string $failureKind = null,
        public readonly ?string $exceptionType = null
    ) {
        parent::__construct($outcomeUnknown ? 'SMS acceptance is unknown. Do not retry automatically.' : 'SMS request rejected.');
    }
}
