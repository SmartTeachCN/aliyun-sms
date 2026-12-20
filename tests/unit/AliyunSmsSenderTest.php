<?php

namespace SmartTeachCN\AliyunSms\Tests\unit;

use AlibabaCloud\SDK\Dysmsapi\V20170525\Dysmsapi;
use Darabonba\OpenApi\Exceptions\ClientException;
use Flarum\Foundation\Paths;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;
use SmartTeachCN\AliyunSms\AliyunSmsSender;
use SmartTeachCN\AliyunSms\Exceptions\ConfigurationException;
use SmartTeachCN\AliyunSms\Exceptions\SendFailedException;
use SmartTeachCN\AliyunSms\SmsCredentials;
use SmartTeachCN\AliyunSms\SmsSettings;

final class AliyunSmsSenderTest extends TestCase
{
    private array $environment = [];
    private AliyunSmsSender $sender;
    private Dysmsapi $sdk;

    protected function setUp(): void
    {
        foreach (['ALIBABA_CLOUD_ACCESS_KEY_ID', 'ALIBABA_CLOUD_ACCESS_KEY_SECRET'] as $key) {
            $this->environment[$key] = getenv($key);
            putenv($key.'=test-only');
        }
        $repo = $this->createStub(SettingsRepositoryInterface::class);
        $repo->method('get')->willReturnCallback(fn ($key) => match ($key) {
            SmsSettings::PREFIX.'sign_name' => '签名',
            SmsSettings::PREFIX.'template_id' => 'SMS_1',
            default => null,
        });
        $credentials = new SmsCredentials($this->createStub(ConnectionInterface::class), new Paths([
            'base' => __DIR__, 'public' => __DIR__, 'storage' => __DIR__,
        ]));
        $this->sdk = $this->getMockBuilder(Dysmsapi::class)->disableOriginalConstructor()->onlyMethods(['callApi'])->getMock();
        $this->sender = new class(new SmsSettings($repo), $credentials, $this->sdk) extends AliyunSmsSender {
            public function __construct(SmsSettings $settings, SmsCredentials $credentials, private Dysmsapi $sdk)
            {
                parent::__construct($settings, $credentials);
            }

            protected function client(array $credentials): Dysmsapi
            {
                return $this->sdk;
            }
        };
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $key => $value) {
            putenv($value === false ? $key : $key.'='.$value);
        }
    }

    public function testBuildsOfficialSendSmsRequestWithoutRetries(): void
    {
        $this->sdk->expects(self::once())->method('callApi')->willReturnCallback(function ($params, $request, $runtime) {
            self::assertSame('SendSms', $params->action);
            self::assertSame('2017-05-25', $params->version);
            self::assertSame('13800000000', $request->query['PhoneNumbers']);
            self::assertSame('签名', $request->query['SignName']);
            self::assertSame('SMS_1', $request->query['TemplateCode']);
            self::assertSame(['code' => '012345', 'name' => '示例'], json_decode($request->query['TemplateParam'], true));
            self::assertFalse($runtime->autoretry);
            self::assertSame(1, $runtime->maxAttempts);

            return ['statusCode' => 200, 'body' => ['Code' => 'OK']];
        });
        $this->sender->send('+8613800000000', 'SMS_1', ['code' => '012345', 'name' => '示例']);
    }

    public function testRejectsBusinessErrorDespiteHttpSuccess(): void
    {
        $this->sdk->expects(self::once())->method('callApi')->willReturn([
            'statusCode' => 200, 'body' => ['Code' => 'isv.BUSINESS_LIMIT_CONTROL', 'Message' => 'test-only'],
        ]);
        try {
            $this->sender->send('13800000000', 'SMS_1');
            self::fail('Expected rejection');
        } catch (SendFailedException $e) {
            self::assertFalse($e->outcomeUnknown);
            self::assertSame('isv.BUSINESS_LIMIT_CONTROL', $e->providerCode);
            self::assertStringNotContainsString('test-only', $e->getMessage());
        }
    }

    public function testSanitizesSdkRejection(): void
    {
        $this->sdk->expects(self::once())->method('callApi')->willThrowException(new ClientException([
            'code' => 'InvalidAccessKeyId.NotFound', 'message' => 'test-only', 'statusCode' => 403,
        ]));
        try {
            $this->sender->send('13800000000', 'SMS_1');
            self::fail('Expected rejection');
        } catch (SendFailedException $e) {
            self::assertFalse($e->outcomeUnknown);
            self::assertNull($e->getPrevious());
            self::assertStringNotContainsString('test-only', (string) $e);
        }
    }

    public function testTimeoutIsAmbiguousAndNeverRetried(): void
    {
        $this->sdk->expects(self::once())->method('callApi')->willThrowException(new \RuntimeException('timeout test-only'));
        try {
            $this->sender->send('13800000000', 'SMS_1');
            self::fail('Expected timeout');
        } catch (SendFailedException $e) {
            self::assertTrue($e->outcomeUnknown);
            self::assertNull($e->getPrevious());
            self::assertStringNotContainsString('test-only', (string) $e);
        }
    }

    public function testMissingCredentialsNeverReachSdk(): void
    {
        putenv('ALIBABA_CLOUD_ACCESS_KEY_SECRET');
        $this->sdk->expects(self::never())->method('callApi');
        $this->expectException(ConfigurationException::class);
        $this->sender->send('13800000000', 'SMS_1');
    }

    public function testRejectsMultipleRecipients(): void
    {
        $this->sdk->expects(self::never())->method('callApi');
        $this->expectException(\InvalidArgumentException::class);
        $this->sender->send('13800000000,13900000000', 'SMS_1');
    }
}
