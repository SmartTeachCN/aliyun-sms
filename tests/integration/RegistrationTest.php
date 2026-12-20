<?php

namespace SmartTeachCN\AliyunSms\Tests\integration;

use Flarum\Testing\integration\TestCase;
use SmartTeachCN\AliyunSms\AliyunSmsSender;
use SmartTeachCN\AliyunSms\Contracts\SmsSenderInterface;
use SmartTeachCN\AliyunSms\Contracts\SmsVerificationInterface;
use SmartTeachCN\AliyunSms\SmsVerification;

final class RegistrationTest extends TestCase
{
    public function testDisabledExtensionHasNoBindings(): void
    {
        $container = $this->app()->getContainer();
        self::assertFalse($container->bound(SmsSenderInterface::class));
        self::assertFalse($container->bound(SmsVerificationInterface::class));
    }

    public function testEnabledExtensionInjectsServicesWithoutCredentials(): void
    {
        $this->extension('smartteachcn-aliyun-sms');
        $container = $this->app()->getContainer();
        $consumer = $container->make(SmsConsumer::class);
        self::assertInstanceOf(AliyunSmsSender::class, $consumer->sender);
        self::assertInstanceOf(SmsVerification::class, $consumer->verification);
    }
}

final class SmsConsumer
{
    public function __construct(public SmsSenderInterface $sender, public SmsVerificationInterface $verification)
    {
    }
}
