<?php

namespace SmartTeachCN\AliyunSms;

use Flarum\Foundation\Paths;
use Illuminate\Database\ConnectionInterface;
use SmartTeachCN\AliyunSms\Exceptions\ConfigurationException;

final class SmsCredentials
{
    private const TABLE = 'aliyun_sms_credentials';

    public function __construct(private ConnectionInterface $db, private Paths $paths)
    {
    }

    /** @return array{accessKeyId: string, accessKeySecret: string, securityToken?: string|null} */
    public function get(): array
    {
        $environment = $this->environment();
        if ($environment !== null) {
            return $environment;
        }

        $encoded = $this->db->table(self::TABLE)->where('id', 1)->value('ciphertext');
        if ($encoded === null) {
            throw new ConfigurationException('Missing Aliyun SMS credentials.');
        }

        return $this->decrypt($encoded);
    }

    /** Only these flags may be sent to the admin frontend. */
    public function state(): array
    {
        $encoded = $this->db->table(self::TABLE)->where('id', 1)->value('ciphertext');
        $stored = $encoded !== null;
        try {
            $environment = $this->environment();
        } catch (ConfigurationException) {
            return ['source' => 'incomplete', 'stored' => $stored];
        }
        if ($environment !== null) {
            return ['source' => 'environment', 'stored' => $stored];
        }
        if (!extension_loaded('sodium')) {
            return ['source' => 'unsupported', 'stored' => $stored];
        }
        if ($stored) {
            try {
                $this->decrypt($encoded);
            } catch (ConfigurationException) {
                return ['source' => 'unreadable', 'stored' => true];
            }
        }

        return ['source' => $stored ? 'stored' : 'missing', 'stored' => $stored];
    }

    public function save(#[\SensitiveParameter] string $id, #[\SensitiveParameter] string $secret): void
    {
        if ($this->environment() !== null) {
            throw new ConfigurationException('Credentials are managed by the server.');
        }
        $key = $this->key(true);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plaintext = json_encode(['accessKeyId' => $id, 'accessKeySecret' => $secret], JSON_THROW_ON_ERROR);
        $encrypted = sodium_crypto_secretbox($plaintext, $nonce, $key);
        $this->db->table(self::TABLE)->upsert(['id' => 1, 'ciphertext' => base64_encode($nonce.$encrypted)], ['id']);
    }

    public function clear(): void
    {
        $this->db->table(self::TABLE)->where('id', 1)->delete();
    }

    private function environment(): ?array
    {
        $id = trim((string) getenv('ALIBABA_CLOUD_ACCESS_KEY_ID'));
        $secret = trim((string) getenv('ALIBABA_CLOUD_ACCESS_KEY_SECRET'));
        $token = trim((string) getenv('ALIBABA_CLOUD_SECURITY_TOKEN'));
        if ($id === '' && $secret === '' && $token === '') {
            return null;
        }
        if ($id === '' || $secret === '') {
            throw new ConfigurationException('Incomplete Aliyun SMS environment credentials.');
        }

        return ['accessKeyId' => $id, 'accessKeySecret' => $secret, 'securityToken' => $token ?: null];
    }

    private function decrypt(string $encoded): array
    {
        $key = $this->key(false);
        $bytes = base64_decode($encoded, true);
        $size = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        if ($bytes === false || strlen($bytes) < $size + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw new ConfigurationException('Invalid encrypted SMS credentials.');
        }
        $plaintext = sodium_crypto_secretbox_open(substr($bytes, $size), substr($bytes, 0, $size), $key);
        if ($plaintext === false) {
            throw new ConfigurationException('Cannot authenticate stored SMS credentials.');
        }

        return json_decode($plaintext, true, 512, JSON_THROW_ON_ERROR);
    }

    private function key(bool $create): string
    {
        if (!extension_loaded('sodium')) {
            throw new ConfigurationException('Web credentials require the PHP sodium extension.');
        }
        $dir = $this->paths->storage.'/aliyun-sms';
        $path = $dir.'/key';
        if ($create && !is_file($path)) {
            if (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) {
                throw new ConfigurationException('Cannot create private SMS storage.');
            }
            // Publish a fully written key without replacing one created by a concurrent request.
            $tmp = tempnam($dir, 'key-');
            if ($tmp === false) {
                throw new ConfigurationException('Cannot create SMS key file.');
            }
            try {
                if (file_put_contents($tmp, sodium_crypto_secretbox_keygen()) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES
                    || (!@link($tmp, $path) && !is_file($path))) {
                    throw new ConfigurationException('Cannot install SMS encryption key.');
                }
            } finally {
                unlink($tmp);
            }
        }
        $key = is_readable($path) ? file_get_contents($path) : false;
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new ConfigurationException('Missing or invalid SMS encryption key.');
        }

        return $key;
    }
}
