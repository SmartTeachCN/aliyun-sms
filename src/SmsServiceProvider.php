<?php

namespace SmartTeachCN\AliyunSms;

use Flarum\Foundation\AbstractServiceProvider;
use SmartTeachCN\AliyunSms\Contracts\SmsSenderInterface;
use SmartTeachCN\AliyunSms\Contracts\SmsVerificationInterface;

final class SmsServiceProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        $this->container->bind(SmsSenderInterface::class, AliyunSmsSender::class);
        $this->container->bind(SmsVerificationInterface::class, SmsVerification::class);
    }
}
