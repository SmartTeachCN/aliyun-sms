<?php

namespace SmartTeachCN\AliyunSms;

final class Phone
{
    public static function normalize(string $phone): string
    {
        if (!preg_match('/^(?:\+86|0086|86)?(1[3-9][0-9]{9})$/D', trim($phone), $matches)) {
            throw new \InvalidArgumentException('Expected one mainland Chinese mobile number.');
        }

        return $matches[1];
    }
}
