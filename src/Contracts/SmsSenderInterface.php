<?php

namespace SmartTeachCN\AliyunSms\Contracts;

interface SmsSenderInterface
{
    /**
     * Returns on provider acceptance. Delivery is not guaranteed.
     *
     * @param array<string, string|int|float> $parameters
     * @throws \SmartTeachCN\AliyunSms\Exceptions\ConfigurationException
     * @throws \SmartTeachCN\AliyunSms\Exceptions\SendFailedException
     */
    public function send(string $phone, string $templateId, array $parameters = [], ?string $signName = null): void;
}
