<?php

namespace SmartTeachCN\AliyunSms\Tests\fixtures;

use SmartTeachCN\AliyunSms\Contracts\SmsSenderInterface;

final class RecordingSender implements SmsSenderInterface
{
    public array $messages = [];
    public ?\Closure $onSend = null;

    public function send(string $phone, string $templateId, array $parameters = [], ?string $signName = null): void
    {
        $this->messages[] = compact('phone', 'templateId', 'parameters', 'signName');
        if ($this->onSend) {
            ($this->onSend)();
        }
    }
}
