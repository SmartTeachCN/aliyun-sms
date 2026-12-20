<?php

namespace SmartTeachCN\AliyunSms;

use AlibabaCloud\Dara\Models\RuntimeOptions;
use AlibabaCloud\Dara\RetryPolicy\RetryOptions;
use AlibabaCloud\SDK\Dysmsapi\V20170525\Dysmsapi;
use AlibabaCloud\SDK\Dysmsapi\V20170525\Models\SendSmsRequest;
use Darabonba\OpenApi\Exceptions\ClientException;
use Darabonba\OpenApi\Models\Config;
use SmartTeachCN\AliyunSms\Contracts\SmsSenderInterface;
use SmartTeachCN\AliyunSms\Exceptions\SendFailedException;

class AliyunSmsSender implements SmsSenderInterface
{
    public function __construct(private SmsSettings $settings, private SmsCredentials $credentials)
    {
    }

    public function send(string $phone, string $templateId, array $parameters = [], ?string $signName = null): void
    {
        $phone = Phone::normalize($phone);
        $signName = trim($signName ?? $this->settings->signName());
        if ($signName === '' || trim($templateId) === '') {
            throw new \InvalidArgumentException('A signature and template ID are required.');
        }

        $credentials = $this->credentials->get();

        $request = new SendSmsRequest([
            'phoneNumbers' => $phone,
            'signName' => $signName,
            'templateCode' => trim($templateId),
            'templateParam' => $parameters ? json_encode((object) $parameters, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null,
        ]);

        try {
            $response = $this->client($credentials)->sendSmsWithOptions($request, new RuntimeOptions([
                'connectTimeout' => 3000,
                'readTimeout' => 5000,
                'autoretry' => false,
                'maxAttempts' => 1,
            ]));
        } catch (ClientException $error) {
            throw new SendFailedException(false, $this->providerCode($error->code));
        } catch (\Throwable) {
            // SDK exceptions and their traces may contain credentials or the complete request.
            throw new SendFailedException();
        }

        $code = $response->body->code ?? null;
        if ($code !== 'OK') {
            throw new SendFailedException(!is_string($code) || $code === '', $this->providerCode($code));
        }
    }

    protected function client(#[\SensitiveParameter] array $credentials): Dysmsapi
    {
        return new Dysmsapi(new Config($credentials + [
            'endpoint' => 'dysmsapi.aliyuncs.com',
            'retryOptions' => new RetryOptions(['retryable' => false]),
        ]));
    }

    private function providerCode(mixed $code): ?string
    {
        return is_string($code) && preg_match('/^[A-Za-z0-9_.-]{1,80}$/D', $code) ? $code : null;
    }
}
