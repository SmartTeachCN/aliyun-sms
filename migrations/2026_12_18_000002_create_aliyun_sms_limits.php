<?php

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

return Migration::createTable('aliyun_sms_limits', function (Blueprint $table) {
    $table->char('scope', 64)->primary();
    $table->char('reservation', 64)->nullable();
    $table->unsignedBigInteger('expires_at')->index();
});
