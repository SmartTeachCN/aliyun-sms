<?php

namespace SmartTeachCN\AliyunSms;

use AlibabaCloud\Dara\Exception\DaraUnableRetryException;
use AlibabaCloud\Dara\Models\RuntimeOptions;
use AlibabaCloud\Dara\RetryPolicy\RetryOptions;
use AlibabaCloud\SDK\Dysmsapi\V20170525\Dysmsapi;
use AlibabaCloud\SDK\Dysmsapi\V20170525\Models\SendSmsRequest;
use Darabonba\OpenApi\Exceptions\AlibabaCloudException;
use Darabonba\OpenApi\Exceptions\ClientException;
use Darabonba\OpenApi\Models\Config;
use GuzzleHttp\Exception\TransferException;
use Psr\Http\Client\NetworkExceptionInterface;
use SmartTeachCN\AliyunSms\Contracts\SmsSenderInterface;
use SmartTeachCN\AliyunSms\Exceptions\SendFailedException;

class AliyunSmsSender implements SmsSenderInterface
{
    private const CODE_PATTERN = '/^[A-Za-z0-9_.-]{1,80}$/D';

    public function __construct(private SmsSettings $settings, private SmsCredentials $credentials)
    {
    }

    public function send(
        #[\SensitiveParameter] string $phone,
        string $templateId,
        #[\SensitiveParameter] array $parameters = [],
        ?string $signName = null
    ): void {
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
            $code = $response->body->code ?? null;
            if ($code === 'OK') {
                return;
            }
            $message = $response->body->message ?? null;
            $requestId = $response->body->requestId ?? null;
            $unknown = !is_string($code) || !preg_match(self::CODE_PATTERN, $code);
            $kind = $unknown ? 'invalid_response' : 'provider_error';
            $exceptionType = null;
        } catch (\Throwable $error) {
            // Dara wraps the last exception even when retries are disabled.
            if ($error instanceof DaraUnableRetryException) {
                $error = $error->getLastException();
            }
            // get_debug_type() omits the source filename embedded in anonymous class names.
            $exceptionType = get_debug_type($error);
            if (!$error instanceof AlibabaCloudException) {
                $kind = match (true) {
                    $error instanceof TransferException, $error instanceof NetworkExceptionInterface => 'transport_error',
                    $error instanceof \JsonException => 'invalid_response',
                    default => 'sdk_error',
                };

                throw new SendFailedException(failureKind: $kind, exceptionType: $exceptionType);
            }

            // Only read response fields, never the SDK's formatted exception or request.
            $data = is_array($error->data) ? $error->data : [];
            $code = $error->code;
            $message = $data['Message'] ?? $data['message'] ?? null;
            $requestId = $error->getRequestId() ?: ($data['RequestId'] ?? $data['requestId'] ?? null);
            $unknown = !$error instanceof ClientException;
            // OpenAPI also throws ClientException locally, e.g. for missing credentials.
            $kind = ($error->getStatusCode() || $data || $requestId) ? 'provider_error' : 'sdk_error';
        }

        $sensitive = [$phone, ...$credentials];
        foreach ($parameters as $parameter) {
            // Short counters like "1" can occur in nearly every request ID.
            if (strlen((string) $parameter) >= 4) {
                $sensitive[] = (string) $parameter;
            }
        }
        throw new SendFailedException(
            $unknown,
            $this->diagnostic($code, self::CODE_PATTERN, $sensitive),
            $this->diagnostic($message, '/^[^\p{C}\p{Zl}\p{Zp}]{1,512}$/uD', $sensitive),
            $this->diagnostic($requestId, '/^[A-Za-z0-9_-]{1,128}$/D', $sensitive),
            $kind,
            $exceptionType
        );
    }

    protected function client(#[\SensitiveParameter] array $credentials): Dysmsapi
    {
        return new Dysmsapi(new Config($credentials + [
            'endpoint' => 'dysmsapi.aliyuncs.com',
            'retryOptions' => new RetryOptions(['retryable' => false]),
        ]));
    }

    private function diagnostic(mixed $value, string $pattern, #[\SensitiveParameter] array $sensitive): ?string
    {
        if (!is_string($value) || trim($value) === '' || !preg_match($pattern, $value)) {
            return null;
        }

        foreach ($sensitive as $input) {
            if ($input !== null && $input !== '' && str_contains($value, $input)) {
                return null;
            }
        }

        return $value;
    }
}
