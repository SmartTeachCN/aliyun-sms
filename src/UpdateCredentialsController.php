<?php

namespace SmartTeachCN\AliyunSms;

use Flarum\Http\RequestUtil;
use Illuminate\Database\QueryException;
use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SmartTeachCN\AliyunSms\Exceptions\ConfigurationException;

final class UpdateCredentialsController implements RequestHandlerInterface
{
    public function __construct(private SmsCredentials $credentials, private SmsSettings $settings)
    {
    }

    public function handle(#[\SensitiveParameter] ServerRequestInterface $request): ResponseInterface
    {
        if (!RequestUtil::getActor($request)->isAdmin()) {
            return new EmptyResponse(403);
        }

        try {
            if ($request->getMethod() === 'DELETE') {
                $this->credentials->clear();
            } else {
                $body = $request->getParsedBody();
                $id = $body['accessKeyId'] ?? null;
                $secret = $body['accessKeySecret'] ?? null;
                foreach ([$id, $secret] as $value) {
                    if (!is_string($value) || !preg_match('/^[!-~]{1,256}$/D', $value)) {
                        return new EmptyResponse(422);
                    }
                }
                $this->credentials->save($id, $secret);
            }

            return new JsonResponse($this->settings->adminState($this->credentials), 200, ['Cache-Control' => 'no-store']);
        } catch (ConfigurationException|QueryException|\ErrorException|\SodiumException) {
            // Never pass a request containing credentials to a diagnostic response or logger.
            return new EmptyResponse(503);
        }
    }
}
