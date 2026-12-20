<?php

namespace SmartTeachCN\AliyunSms;

use Flarum\Extend;
use Flarum\Frontend\Document;
use Illuminate\Console\Scheduling\Event;

$settings = new Extend\Settings();
foreach (SmsSettings::DEFAULTS as $name => $value) {
    $settings->default(SmsSettings::PREFIX.$name, (string) $value);
}

return [
    (new Extend\ServiceProvider())->register(SmsServiceProvider::class),
    $settings,
    (new Extend\Routes('api'))
        ->post('/smartteachcn-aliyun-sms/credentials', 'smartteachcn-aliyun-sms.credentials.save', UpdateCredentialsController::class)
        ->delete('/smartteachcn-aliyun-sms/credentials', 'smartteachcn-aliyun-sms.credentials.clear', UpdateCredentialsController::class),
    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/dist/admin.js')
        ->css(__DIR__.'/less/admin.less')
        ->content(function (Document $document) {
            $document->payload['aliyunSms'] = resolve(SmsSettings::class)->adminState(resolve(SmsCredentials::class));
        }),
    new Extend\Locales(__DIR__.'/locale'),
    (new Extend\Console())
        ->command(PruneChallenges::class)
        ->schedule(PruneChallenges::class, fn (Event $event) => $event->hourly()),
];
