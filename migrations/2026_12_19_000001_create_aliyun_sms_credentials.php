<?php

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

return Migration::createTable('aliyun_sms_credentials', function (Blueprint $table) {
    $table->unsignedTinyInteger('id')->primary();
    $table->text('ciphertext');
});
