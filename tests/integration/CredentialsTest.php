<?php

namespace SmartTeachCN\AliyunSms\Tests\integration;

use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use SmartTeachCN\AliyunSms\Exceptions\ConfigurationException;
use SmartTeachCN\AliyunSms\SmsCredentials;
use SmartTeachCN\AliyunSms\SmsSettings;

final class CredentialsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const URL = '/api/smartteachcn-aliyun-sms/credentials';
    private const PAIR = ['accessKeyId' => 'fixture-key-id', 'accessKeySecret' => 'fixture-secret-only'];
    private array $env = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['ALIBABA_CLOUD_ACCESS_KEY_ID', 'ALIBABA_CLOUD_ACCESS_KEY_SECRET', 'ALIBABA_CLOUD_SECURITY_TOKEN'] as $name) {
            $this->env[$name] = getenv($name);
            putenv($name);
        }
        $this->extension('smartteachcn-aliyun-sms');
        $this->setting(SmsSettings::PREFIX.'sign_name', 'test');
        $this->setting(SmsSettings::PREFIX.'template_id', 'SMS_1');
        $this->prepareDatabase(['users' => [$this->normalUser()]]);
    }

    protected function tearDown(): void
    {
        foreach ($this->env as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }
        parent::tearDown();
    }

    private function store(): SmsCredentials
    {
        return $this->app()->getContainer()->make(SmsCredentials::class);
    }

    private function save(array $pair): array
    {
        $response = $this->send($this->request('POST', self::URL, ['authenticatedAs' => 1, 'json' => $pair]));
        self::assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        foreach ($pair as $value) {
            self::assertStringNotContainsString($value, $body);
        }

        return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    }

    public function testAdminCanSaveReplaceAndClearWithoutDisclosure(): void
    {
        self::assertSame(['source' => 'stored', 'stored' => true, 'status' => 'configured'], $this->save(self::PAIR));
        self::assertSame(self::PAIR, $this->store()->get());
        $encrypted = $this->database()->table('aliyun_sms_credentials')->value('ciphertext');
        self::assertStringNotContainsString(self::PAIR['accessKeySecret'], base64_decode($encrypted));
        foreach (['/admin', '/api'] as $path) {
            $response = $this->send($this->request('GET', $path, ['authenticatedAs' => 1]));
            self::assertSame(200, $response->getStatusCode());
            $body = (string) $response->getBody();
            self::assertStringNotContainsString(self::PAIR['accessKeySecret'], $body);
            self::assertStringNotContainsString(self::PAIR['accessKeyId'], $body);
            self::assertStringNotContainsString($encrypted, $body);
        }
        $next = ['accessKeyId' => 'second-key', 'accessKeySecret' => 'replacement-secret'];
        $this->save($next);
        self::assertSame($next, $this->store()->get());
        $response = $this->send($this->request('DELETE', self::URL, ['authenticatedAs' => 1]));
        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($this->store()->state()['stored']);
        $this->expectException(ConfigurationException::class);
        $this->store()->get();
    }

    public function testOnlyAdminCanWriteAndIncompleteInputsNeverOverwrite(): void
    {
        $this->save(self::PAIR);
        foreach (['POST', 'DELETE'] as $method) {
            $request = $this->request($method, self::URL, ['authenticatedAs' => 2, 'json' => self::PAIR]);
            self::assertSame(403, $this->send($request)->getStatusCode());
        }
        $request = $this->request('POST', self::URL, ['authenticatedAs' => 1, 'json' => ['accessKeyId' => 'other']]);
        self::assertSame(422, $this->send($request)->getStatusCode());
        self::assertSame(self::PAIR, $this->store()->get());
    }

    public function testEnvironmentTakesPrecedenceWithoutCombiningSources(): void
    {
        $this->save(self::PAIR);
        putenv('ALIBABA_CLOUD_ACCESS_KEY_ID=server-id');
        putenv('ALIBABA_CLOUD_ACCESS_KEY_SECRET=server-secret');
        putenv('ALIBABA_CLOUD_SECURITY_TOKEN=server-token');
        self::assertSame(['source' => 'environment', 'stored' => true], $this->store()->state());
        self::assertSame(['accessKeyId' => 'server-id', 'accessKeySecret' => 'server-secret', 'securityToken' => 'server-token'], $this->store()->get());
        $request = $this->request('POST', self::URL, ['authenticatedAs' => 1, 'json' => self::PAIR]);
        self::assertSame(503, $this->send($request)->getStatusCode());
        putenv('ALIBABA_CLOUD_ACCESS_KEY_SECRET');
        self::assertSame('incomplete', $this->store()->state()['source']);
        $this->expectException(ConfigurationException::class);
        $this->store()->get();
    }

    public function testTamperedCiphertextFailsClosed(): void
    {
        $this->save(self::PAIR);
        $this->database()->table('aliyun_sms_credentials')->update(['ciphertext' => base64_encode(str_repeat('x', 100))]);
        self::assertSame('unreadable', $this->store()->state()['source']);
        $this->expectException(ConfigurationException::class);
        $this->store()->get();
    }
}
