<?php

namespace SmartTeachCN\AliyunSms\Tests\integration;

use Carbon\Carbon;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use SmartTeachCN\AliyunSms\Contracts\SmsSenderInterface;
use SmartTeachCN\AliyunSms\Contracts\SmsVerificationInterface;
use SmartTeachCN\AliyunSms\Exceptions\ConfigurationException;
use SmartTeachCN\AliyunSms\Exceptions\RateLimitedException;
use SmartTeachCN\AliyunSms\Exceptions\SendFailedException;
use SmartTeachCN\AliyunSms\PruneChallenges;
use SmartTeachCN\AliyunSms\SmsSettings;
use SmartTeachCN\AliyunSms\Tests\fixtures\RecordingSender;
use Symfony\Component\Console\Tester\CommandTester;

final class VerificationTest extends TestCase
{
    private const PHONE = '13800000000';
    private const PURPOSE = 'gdpr.erasure';
    private User $user;
    private RecordingSender $sender;
    private SmsVerificationInterface $sms;
    private SettingsRepositoryInterface $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->extension('smartteachcn-aliyun-sms');
        foreach (SmsSettings::DEFAULTS as $name => $value) {
            $this->setting(SmsSettings::PREFIX.$name, (string) $value);
        }
        $this->setting(SmsSettings::PREFIX.'sign_name', '签名');
        $this->setting(SmsSettings::PREFIX.'template_id', 'SMS_1');
        $this->setting(SmsSettings::PREFIX.'purpose_templates', '{"gdpr.erasure":"SMS_2"}');
        $container = $this->app()->getContainer();
        $this->repository = $container->make(SettingsRepositoryInterface::class);
        $container->instance(SmsSenderInterface::class, $this->sender = new RecordingSender());
        $this->sms = $container->make(SmsVerificationInterface::class);
        $this->user = User::findOrFail(1);
        Carbon::setTestNow(Carbon::now()->startOfMinute());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function issue(): array
    {
        $id = $this->sms->send($this->user, self::PHONE, self::PURPOSE);
        $messages = $this->sender->messages;

        return [$id, end($messages)['parameters']['code']];
    }

    private function check(string $id, string $code): bool
    {
        return $this->sms->verify($this->user, self::PHONE, self::PURPOSE, $id, $code);
    }

    public function testBindingTemplateAndSingleUse(): void
    {
        [$id, $code] = $this->issue();
        self::assertMatchesRegularExpression('/^[0-9]{6}$/D', $code);
        self::assertSame([
            'phone' => self::PHONE, 'templateId' => 'SMS_2', 'parameters' => ['code' => $code], 'signName' => '签名',
        ], $this->sender->messages[0]);
        $row = $this->database()->table('aliyun_sms_challenges')->first();
        self::assertNotContains($code, (array) $row);
        self::assertNotContains($id, (array) $row);
        $other = (new User())->setRawAttributes(['id' => 2]);
        self::assertFalse($this->sms->verify($other, self::PHONE, self::PURPOSE, $id, $code));
        self::assertFalse($this->sms->verify($this->user, '13900000000', self::PURPOSE, $id, $code));
        self::assertFalse($this->sms->verify($this->user, self::PHONE, 'account.reauthentication', $id, $code));
        self::assertFalse($this->check(str_repeat('a', 64), $code));
        self::assertFalse($this->check($id, '12345'));
        self::assertTrue($this->sms->verify($this->user, '+86'.self::PHONE, self::PURPOSE, $id, $code));
        self::assertFalse($this->check($id, $code));
    }

    public function testFiveWrongCodesExhaustChallenge(): void
    {
        [$id, $code] = $this->issue();
        for ($i = 0; $i < 5; ++$i) {
            self::assertFalse($this->check($id, $code === '000000' ? '000001' : '000000'));
        }
        self::assertFalse($this->check($id, $code));
    }

    public function testExpiryAndPruningAtExactDeadline(): void
    {
        [$id, $code] = $this->issue();
        $prune = new CommandTester($this->app()->getContainer()->make(PruneChallenges::class));
        Carbon::setTestNow(Carbon::now()->addSeconds(299));
        $prune->execute([]);
        self::assertSame(1, $this->database()->table('aliyun_sms_challenges')->count());
        self::assertSame(0, $this->database()->table('aliyun_sms_limits')->count());
        Carbon::setTestNow(Carbon::now()->addSecond());
        self::assertFalse($this->check($id, $code));
        $prune->execute([]);
        self::assertSame(0, $this->database()->table('aliyun_sms_challenges')->count());
    }

    public function testCooldownAppliesToEitherIdentityAndResendReplacesOldChallenge(): void
    {
        [$old, $code] = $this->issue();
        Carbon::setTestNow(Carbon::now()->addSeconds(59));
        $other = (new User())->setRawAttributes(['id' => 2]);
        foreach ([[$this->user, '13900000000'], [$other, '0086'.self::PHONE]] as [$user, $phone]) {
            try {
                $this->sms->send($user, $phone, 'account.reauthentication');
                self::fail('Expected a cooldown');
            } catch (RateLimitedException $e) {
                self::assertSame(1, $e->retryAfter);
            }
        }
        self::assertCount(1, $this->sender->messages);
        Carbon::setTestNow(Carbon::now()->addSecond());
        [$new, $nextCode] = $this->issue();
        self::assertNotSame($old, $new);
        self::assertFalse($this->check($old, $code));
        self::assertTrue($this->check($new, $nextCode));
    }

    public function testInFlightRequestBlocksASecondSender(): void
    {
        $this->sender->onSend = function () {
            $this->sender->onSend = null;
            try {
                $this->issue();
                self::fail('Concurrent send was allowed');
            } catch (RateLimitedException $e) {
                self::assertGreaterThan(0, $e->retryAfter);
            }
        };
        [$id, $code] = $this->issue();
        self::assertCount(1, $this->sender->messages);
        self::assertTrue($this->check($id, $code));
    }

    public function testRejectedResendPreservesExistingChallengeAndReleasesReservation(): void
    {
        [$id, $code] = $this->issue();
        Carbon::setTestNow(Carbon::now()->addMinute());
        $this->sender->onSend = fn () => throw new SendFailedException(false, 'isv.Error', '请求被拒绝', 'request-400');
        try {
            $this->issue();
            self::fail('Expected sender failure');
        } catch (SendFailedException $e) {
            self::assertFalse($e->outcomeUnknown);
            self::assertSame('请求被拒绝', $e->providerMessage);
            self::assertSame('request-400', $e->requestId);
        }
        self::assertTrue($this->check($id, $code));
        $this->sender->onSend = null;
        $this->sms->send($this->user, self::PHONE, 'account.reauthentication');
        self::assertSame('SMS_1', $this->sender->messages[2]['templateId']);
    }

    public function testTimeoutRetainsCooldownWithoutActivatingChallenge(): void
    {
        $this->sender->onSend = fn () => throw new SendFailedException(
            failureKind: 'transport_error',
            exceptionType: \GuzzleHttp\Exception\ConnectException::class
        );
        try {
            $this->issue();
            self::fail('Expected timeout');
        } catch (SendFailedException $e) {
            self::assertTrue($e->outcomeUnknown);
            self::assertSame('transport_error', $e->failureKind);
            self::assertSame(\GuzzleHttp\Exception\ConnectException::class, $e->exceptionType);
        }
        self::assertSame(0, $this->database()->table('aliyun_sms_challenges')->count());
        $this->expectException(RateLimitedException::class);
        $this->issue();
    }

    public function testCustomLimitsAndPurposeIsolation(): void
    {
        $this->repository->set(SmsSettings::PREFIX.'ttl', '12');
        $this->repository->set(SmsSettings::PREFIX.'resend_interval', '2');
        $this->repository->set(SmsSettings::PREFIX.'max_attempts', '1');
        [$first, $firstCode] = $this->issue();
        Carbon::setTestNow(Carbon::now()->addSeconds(2));
        $second = $this->sms->send($this->user, self::PHONE, 'account.reauthentication');
        $secondCode = $this->sender->messages[1]['parameters']['code'];
        self::assertTrue($this->check($first, $firstCode));
        self::assertFalse($this->sms->verify($this->user, self::PHONE, 'account.reauthentication', $second, 'bad'));
        self::assertFalse($this->sms->verify($this->user, self::PHONE, 'account.reauthentication', $second, $secondCode));
        Carbon::setTestNow(Carbon::now()->addSeconds(2));
        [$id, $code] = $this->issue();
        Carbon::setTestNow(Carbon::now()->addSeconds(12));
        self::assertFalse($this->check($id, $code));
    }

    public function testInvalidSettingsFailBeforeSending(): void
    {
        foreach (['template_id' => '', 'sign_name' => '', 'purpose_templates' => '[]', 'ttl' => '0', 'max_attempts' => '-1'] as $key => $value) {
            $key = SmsSettings::PREFIX.$key;
            $old = $this->repository->get($key);
            $this->repository->set($key, $value);
            try {
                $this->issue();
                self::fail('Expected invalid configuration');
            } catch (ConfigurationException $e) {
                self::assertNotEmpty($e->getMessage());
            }
            $this->repository->set($key, $old);
        }
        self::assertSame([], $this->sender->messages);
    }
}
