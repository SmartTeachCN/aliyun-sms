<?php

use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Database\SQLiteConnection;
use SmartTeachCN\AliyunSms\SmsSettings;
use SmartTeachCN\AliyunSms\SmsVerification;
use SmartTeachCN\AliyunSms\Tests\fixtures\RecordingSender;

require __DIR__.'/../../vendor/autoload.php';

$db = new SQLiteConnection(new PDO('sqlite:'.$argv[1]));
$user = (new User())->setRawAttributes(['id' => 1]);
$sms = new SmsVerification($db, new RecordingSender(), new SmsSettings(Mockery::mock(SettingsRepositoryInterface::class)));
echo "ready\n";
[$id, $code] = json_decode(fgets(STDIN), true, 512, JSON_THROW_ON_ERROR);
echo (int) $sms->verify($user, '13800000000', 'gdpr.erasure', $id, $code);
