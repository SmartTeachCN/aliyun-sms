<?php

namespace SmartTeachCN\AliyunSms;

use Flarum\Settings\SettingsRepositoryInterface;
use SmartTeachCN\AliyunSms\Exceptions\ConfigurationException;

final class SmsSettings
{
    public const PREFIX = 'smartteachcn-aliyun-sms.';
    public const DEFAULTS = ['ttl' => 300, 'resend_interval' => 60, 'max_attempts' => 5];

    public function __construct(private SettingsRepositoryInterface $settings)
    {
    }

    public function signName(): string
    {
        $sign = trim((string) $this->settings->get(self::PREFIX.'sign_name'));
        if ($sign === '') {
            throw new ConfigurationException('Missing SMS signature.');
        }

        return $sign;
    }

    /** @return array{sign_name:string, template_id:string, ttl:int, resend_interval:int, max_attempts:int} */
    public function verification(string $purpose): array
    {
        $options = ['sign_name' => $this->signName()];
        $template = trim((string) $this->settings->get(self::PREFIX.'template_id'));
        if ($template === '') {
            throw new ConfigurationException('Missing default verification template ID.');
        }

        $json = trim((string) $this->settings->get(self::PREFIX.'purpose_templates'));
        $map = json_decode($json === '' ? '{}' : $json);
        if (!is_object($map)) {
            throw new ConfigurationException('Purpose templates must be a JSON object.');
        }
        foreach ($map as $key => $value) {
            if (trim($key) === '' || !is_string($value) || trim($value) === '') {
                throw new ConfigurationException('Each purpose needs a non-empty template ID.');
            }
        }
        $options['template_id'] = trim($map->{$purpose} ?? $template);

        foreach (self::DEFAULTS as $name => $default) {
            $value = $this->settings->get(self::PREFIX.$name) ?? $default;
            $max = $name === 'max_attempts' ? 100 : 86400;
            if (filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]) === false) {
                throw new ConfigurationException("Invalid SMS setting $name. Expected 1 to $max.");
            }
            $options[$name] = (int) $value;
        }

        return $options;
    }

    public function adminState(SmsCredentials $credentials): array
    {
        $state = $credentials->state();
        if (!in_array($state['source'], ['environment', 'stored'], true)) {
            return $state + ['status' => 'missing_credentials'];
        }
        try {
            $this->verification('');
        } catch (ConfigurationException) {
            return $state + ['status' => 'invalid_settings'];
        }

        return $state + ['status' => 'configured'];
    }
}
