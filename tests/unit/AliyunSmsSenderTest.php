<?php

namespace SmartTeachCN\AliyunSms\Tests\unit;

use AlibabaCloud\Dara\Exception\DaraUnableRetryException;
use AlibabaCloud\Dara\RetryPolicy\RetryPolicyContext;
use AlibabaCloud\SDK\Dysmsapi\V20170525\Dysmsapi;
use Darabonba\OpenApi\Exceptions\ClientException;
use Darabonba\OpenApi\Exceptions\ServerException;
use Flarum\Foundation\Paths;
use Flarum\Settings\SettingsRepositoryInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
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
            'statusCode' => 200,
            'body' => [
                'Code' => 'isv.BUSINESS_LIMIT_CONTROL',
                'Message' => '触发业务流控',
                'RequestId' => 'B1A24122-57D5-4FA1-9EA7-65B14E0E2D51',
            ],
        ]);
        try {
            $this->sender->send('13800000000', 'SMS_1');
            self::fail('Expected rejection');
        } catch (SendFailedException $e) {
            self::assertFalse($e->outcomeUnknown);
            self::assertSame('provider_error', $e->failureKind);
            self::assertNull($e->exceptionType);
            self::assertSame('isv.BUSINESS_LIMIT_CONTROL', $e->providerCode);
            self::assertSame('触发业务流控', $e->providerMessage);
            self::assertSame('B1A24122-57D5-4FA1-9EA7-65B14E0E2D51', $e->requestId);
            self::assertStringNotContainsString($e->providerMessage, $e->getMessage());
        }
    }

    public function testSanitizesSdkRejection(): void
    {
        $this->sdk->expects(self::once())->method('callApi')->willThrowException(new ClientException([
            'code' => 'InvalidAccessKeyId.NotFound', 'message' => 'test-only', 'statusCode' => 403,
            'requestId' => 'request-403',
            'data' => ['Message' => 'The AccessKey ID does not exist.'],
        ]));
        try {
            $this->sender->send('13800000000', 'SMS_1');
            self::fail('Expected rejection');
        } catch (SendFailedException $e) {
            self::assertFalse($e->outcomeUnknown);
            self::assertSame('provider_error', $e->failureKind);
            self::assertSame(ClientException::class, $e->exceptionType);
            self::assertSame('InvalidAccessKeyId.NotFound', $e->providerCode);
            self::assertSame('The AccessKey ID does not exist.', $e->providerMessage);
            self::assertSame('request-403', $e->requestId);
            self::assertNull($e->getPrevious());
            self::assertStringNotContainsString('test-only', (string) $e);
        }
    }

    public function testDaraWrappedRejectionKeepsStructuredFieldsOnly(): void
    {
        $error = new ClientException([
            'code' => 'isv.SMS_TEMPLATE_ILLEGAL',
            'message' => 'private SDK context',
            'data' => ['message' => '模板不合法', 'requestId' => 'request-400'],
        ]);
        $wrapped = new DaraUnableRetryException(new RetryPolicyContext(['exception' => $error]));
        $this->sdk->expects(self::once())->method('callApi')->willThrowException($wrapped);
        try {
            $this->sender->send('13800000000', 'SMS_1');
            self::fail('Expected rejection');
        } catch (SendFailedException $e) {
            self::assertFalse($e->outcomeUnknown);
            self::assertSame('provider_error', $e->failureKind);
            self::assertSame(ClientException::class, $e->exceptionType);
            self::assertSame('isv.SMS_TEMPLATE_ILLEGAL', $e->providerCode);
            self::assertSame('模板不合法', $e->providerMessage);
            self::assertSame('request-400', $e->requestId);
            self::assertNull($e->getPrevious());
            self::assertStringNotContainsString('private SDK context', (string) $e);
        }
    }

    public function testServerFailureKeepsRequestIdWithoutAssumingRejection(): void
    {
        $this->sdk->expects(self::once())->method('callApi')->willThrowException(new ServerException([
            'code' => 'InternalError', 'statusCode' => 500, 'message' => 'private SDK context',
            'requestId' => 'request-500',
        ]));
        try {
            $this->sender->send('13800000000', 'SMS_1');
            self::fail('Expected server error');
        } catch (SendFailedException $e) {
            self::assertTrue($e->outcomeUnknown);
            self::assertSame('provider_error', $e->failureKind);
            self::assertSame(ServerException::class, $e->exceptionType);
            self::assertSame('InternalError', $e->providerCode);
            self::assertNull($e->providerMessage);
            self::assertSame('request-500', $e->requestId);
        }
    }

    public function testDropsEchoedInputsAndInvalidDiagnostics(): void
    {
        $this->sdk->expects(self::exactly(4))->method('callApi')->willReturnOnConsecutiveCalls(
            ['body' => ['Code' => 'isv.Error', 'Message' => 'Phone: 13800000000', 'RequestId' => 'test-only']],
            ['body' => ['Code' => 'isv.Error', 'Message' => '验证码 012345', 'RequestId' => "bad\nline"]],
            ['body' => ['Code' => 'isv.Error', 'Message' => "bad\rline", 'RequestId' => ['invalid']]],
            ['body' => ['Code' => 'isv.Error', 'Message' => str_repeat('长', 513), 'RequestId' => str_repeat('x', 129)]]
        );
        for ($i = 0; $i < 4; ++$i) {
            try {
                $this->sender->send('13800000000', 'SMS_1', ['code' => '012345']);
                self::fail('Expected rejection');
            } catch (SendFailedException $e) {
                self::assertSame('isv.Error', $e->providerCode);
                self::assertNull($e->providerMessage);
                self::assertNull($e->requestId);
            }
        }
    }

    public function testTimeoutIsAmbiguousAndNeverRetried(): void
    {
        $request = new Request('POST', 'https://example.invalid/?private=test-only');
        $this->assertAmbiguousFailure(new ConnectException('timeout test-only', $request), 'transport_error', ConnectException::class);
    }

    public function testWrappedTlsFailureUsesUnderlyingTransportType(): void
    {
        $error = new RequestException('TLS test-only', new Request('POST', 'https://example.invalid'), null, null, ['errno' => 60]);
        $wrapped = new DaraUnableRetryException(new RetryPolicyContext(['exception' => $error]));
        $this->assertAmbiguousFailure($wrapped, 'transport_error', RequestException::class);
    }

    public function testRuntimeFailureDoesNotInferTransportFromExceptionText(): void
    {
        $this->assertAmbiguousFailure(new \TypeError('timeout test-only'), 'sdk_error', \TypeError::class);
    }

    public function testLocalSdkClientErrorIsNotAProviderResponse(): void
    {
        $this->sdk->expects(self::once())->method('callApi')->willThrowException(new ClientException([
            'code' => 'InvalidCredentials', 'message' => 'test-only',
        ]));
        try {
            $this->sender->send('13800000000', 'SMS_1');
            self::fail('Expected local SDK error');
        } catch (SendFailedException $e) {
            self::assertSame('sdk_error', $e->failureKind);
            self::assertSame(ClientException::class, $e->exceptionType);
            self::assertNull($e->providerMessage);
            self::assertNull($e->getPrevious());
        }
    }

    public function testResponseDecodingFailureIsNotATransportError(): void
    {
        $this->assertAmbiguousFailure(new \JsonException('test-only'), 'invalid_response', \JsonException::class);
    }

    private function assertAmbiguousFailure(\Throwable $error, string $kind, string $type): void
    {
        $this->sdk->expects(self::once())->method('callApi')->willThrowException($error);
        try {
            $this->sender->send('13800000000', 'SMS_1');
            self::fail('Expected sender failure');
        } catch (SendFailedException $e) {
            self::assertTrue($e->outcomeUnknown);
            self::assertSame($kind, $e->failureKind);
            self::assertSame($type, $e->exceptionType);
            self::assertNull($e->providerCode);
            self::assertNull($e->providerMessage);
            self::assertNull($e->requestId);
            self::assertNull($e->getPrevious());
            self::assertStringNotContainsString('test-only', (string) $e);
            self::assertStringNotContainsString('test-only', json_encode($e, JSON_THROW_ON_ERROR));
        }
    }

    public function testMissingOrMalformedCodeIsNotAConfirmedRejection(): void
    {
        $bodies = [[], ['Code' => 42], ['Code' => ' '], ['Code' => "OK\n"]];
        $this->sdk->expects(self::exactly(count($bodies)))->method('callApi')->willReturnOnConsecutiveCalls(
            ...array_map(static fn ($body) => ['statusCode' => 200, 'body' => $body], $bodies)
        );
        foreach ($bodies as $body) {
            try {
                $this->sender->send('13800000000', 'SMS_1');
                self::fail('Expected invalid response');
            } catch (SendFailedException $e) {
                self::assertSame('invalid_response', $e->failureKind);
                self::assertNull($e->exceptionType);
                self::assertTrue($e->outcomeUnknown);
                self::assertNull($e->providerCode);
            }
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
