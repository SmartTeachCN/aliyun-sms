<?php

namespace SmartTeachCN\AliyunSms\Contracts;

use Flarum\User\User;

interface SmsVerificationInterface
{
    /**
     * Supply the user's trusted, previously verified number on both calls.
     * Returns an opaque challenge ID after provider acceptance.
     *
     * @throws \SmartTeachCN\AliyunSms\Exceptions\ConfigurationException
     * @throws \SmartTeachCN\AliyunSms\Exceptions\RateLimitedException
     * @throws \SmartTeachCN\AliyunSms\Exceptions\SendFailedException
     */
    public function send(User $user, string $verifiedPhone, string $purpose): string;

    /** Only the first successful verification consumes the challenge and returns true. */
    public function verify(User $user, string $verifiedPhone, string $purpose, string $challengeId, string $code): bool;
}
