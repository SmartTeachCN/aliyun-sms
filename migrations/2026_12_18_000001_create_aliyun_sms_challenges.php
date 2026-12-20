<?php

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

return Migration::createTable('aliyun_sms_challenges', function (Blueprint $table) {
    $table->char('binding', 64)->primary();
    $table->char('challenge_hash', 64);
    $table->char('code_hash', 64);
    $table->unsignedSmallInteger('attempts_left');
    $table->unsignedBigInteger('expires_at')->index();
});
