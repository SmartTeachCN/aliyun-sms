<?php

namespace SmartTeachCN\AliyunSms;

use Carbon\Carbon;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use SmartTeachCN\AliyunSms\Contracts\SmsSenderInterface;
use SmartTeachCN\AliyunSms\Contracts\SmsVerificationInterface;
use SmartTeachCN\AliyunSms\Exceptions\ConfigurationException;
use SmartTeachCN\AliyunSms\Exceptions\RateLimitedException;
use SmartTeachCN\AliyunSms\Exceptions\SendFailedException;

final class SmsVerification implements SmsVerificationInterface
{
    public function __construct(
        private ConnectionInterface $db,
        private SmsSenderInterface $sender,
        private SmsSettings $settings
    ) {
    }

    public function send(User $user, string $verifiedPhone, string $purpose): string
    {
        $phone = Phone::normalize($verifiedPhone);
        $binding = $this->binding($user, $phone, $purpose);
        $options = $this->settings->verification($purpose);
        $id = bin2hex(random_bytes(32));
        $token = hash('sha256', $id);
        $code = sprintf('%06d', random_int(0, 999999));
        $scopes = [hash('sha256', 'user:'.$user->id), hash('sha256', 'phone:'.$phone)];
        $this->reserve($scopes, $token, $options['resend_interval']);

        // Never put a billable call in a retryable database transaction.
        try {
            $this->sender->send($phone, $options['template_id'], ['code' => $code], $options['sign_name']);
        } catch (ConfigurationException|SendFailedException $error) {
            if ($error instanceof ConfigurationException || !$error->outcomeUnknown) {
                $this->db->table('aliyun_sms_limits')->whereIn('scope', $scopes)->where('reservation', $token)->delete();
            }
            throw $error;
        }

        $challenge = [
            'binding' => $binding,
            'challenge_hash' => $token,
            // The 256-bit HMAC key is returned to the caller and never persisted here.
            'code_hash' => hash_hmac('sha256', $code, $id),
            'attempts_left' => $options['max_attempts'],
            'expires_at' => Carbon::now()->getTimestamp() + $options['ttl'],
        ];
        $this->db->transaction(function () use ($scopes, $token, $options, $challenge) {
            $updated = $this->db->table('aliyun_sms_limits')
                ->whereIn('scope', $scopes)->where('reservation', $token)
                ->update(['reservation' => null, 'expires_at' => Carbon::now()->getTimestamp() + $options['resend_interval']]);
            if ($updated !== count($scopes)) {
                // A late response must never overwrite a newer reservation.
                throw new SendFailedException();
            }
            $this->db->table('aliyun_sms_challenges')->upsert($challenge, ['binding']);
        }, 3);

        return $id;
    }

    public function verify(User $user, string $verifiedPhone, string $purpose, string $challengeId, string $code): bool
    {
        $binding = $this->binding($user, Phone::normalize($verifiedPhone), $purpose);
        if (!preg_match('/^[a-f0-9]{64}$/D', $challengeId)) {
            return false;
        }

        $challenge = $this->db->table('aliyun_sms_challenges')
            ->where('binding', $binding)
            ->where('challenge_hash', hash('sha256', $challengeId))
            ->where('expires_at', '>', Carbon::now()->getTimestamp())
            ->where('attempts_left', '>', 0);

        // Each write rechecks all predicates, even if another verifier won the race.
        if (preg_match('/^[0-9]{6}$/D', $code)) {
            $digest = hash_hmac('sha256', $code, $challengeId);
            if ((clone $challenge)->where('code_hash', $digest)->delete() === 1) {
                return true;
            }
        }
        $challenge->decrement('attempts_left');

        return false;
    }

    private function binding(User $user, string $phone, string $purpose): string
    {
        if ((int) $user->id <= 0 || trim($purpose) === '') {
            throw new \InvalidArgumentException('A registered user and a non-empty purpose are required.');
        }

        return hash('sha256', $user->id.':'.$phone.':'.$purpose);
    }

    private function reserve(array $scopes, string $token, int $interval): void
    {
        $this->db->transaction(function () use ($scopes, $token, $interval) {
            $now = Carbon::now()->getTimestamp();
            // Always claim user first, then phone. The primary key also protects first sends.
            foreach ($scopes as $scope) {
                $this->db->table('aliyun_sms_limits')->upsert(
                    ['scope' => $scope, 'expires_at' => 0], ['scope'], ['scope']
                );
                $limit = $this->db->table('aliyun_sms_limits')->where('scope', $scope);
                $until = (int) $limit->lockForUpdate()->value('expires_at');
                if ($until > $now) {
                    throw new RateLimitedException($until - $now);
                }
                // The lease covers the SDK timeout and expires even after a process crash.
                $limit->update(['reservation' => $token, 'expires_at' => $now + max(30, $interval)]);
            }
        }, 3);
    }
}
