<?php

namespace SmartTeachCN\AliyunSms\Tests\unit;

use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Database\SQLiteConnection;
use PHPUnit\Framework\TestCase;
use SmartTeachCN\AliyunSms\SmsSettings;
use SmartTeachCN\AliyunSms\SmsVerification;
use SmartTeachCN\AliyunSms\Tests\fixtures\RecordingSender;

final class ConcurrentVerificationTest extends TestCase
{
    public function testOnlyOneProcessCanConsumeTheSameCode(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'sms-');
        $workers = [];
        try {
            $db = new SQLiteConnection(new \PDO('sqlite:'.$file));
            foreach (glob(__DIR__.'/../../migrations/*.php') as $path) {
                (require $path)['up']($db->getSchemaBuilder());
            }
            $repo = $this->createStub(SettingsRepositoryInterface::class);
            $repo->method('get')->willReturnCallback(fn ($key) => match ($key) {
                SmsSettings::PREFIX.'sign_name' => 'test',
                SmsSettings::PREFIX.'template_id' => 'SMS_1',
                default => null,
            });
            $sms = new SmsVerification($db, $sender = new RecordingSender(), new SmsSettings($repo));
            $user = (new User())->setRawAttributes(['id' => 1]);
            $id = $sms->send($user, '13800000000', 'gdpr.erasure');
            $input = json_encode([$id, $sender->messages[0]['parameters']['code']])."\n";
            for ($i = 0; $i < 2; ++$i) {
                $process = proc_open(
                    [PHP_BINARY, '-d', 'display_errors=stderr', __DIR__.'/../fixtures/verify.php', $file],
                    [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes
                );
                $workers[] = [$process, $pipes[0], $pipes[1]];
            }
            foreach ($workers as [, , $out]) {
                self::assertSame("ready\n", fgets($out));
            }
            // Both independent connections queue behind the same write lock.
            $db->getPdo()->exec('BEGIN IMMEDIATE');
            foreach ($workers as [, $in]) {
                fwrite($in, $input);
            }
            $db->getPdo()->exec('COMMIT');
            $results = [];
            foreach ($workers as [, , $out]) {
                $results[] = stream_get_contents($out);
            }
            sort($results);
            self::assertSame(['0', '1'], $results);
        } finally {
            foreach ($workers as [$process, $in, $out]) {
                fclose($in);
                fclose($out);
                proc_close($process);
            }
            unlink($file);
        }
    }
}
