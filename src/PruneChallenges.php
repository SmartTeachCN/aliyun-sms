<?php

namespace SmartTeachCN\AliyunSms;

use Carbon\Carbon;
use Flarum\Console\AbstractCommand;
use Illuminate\Database\ConnectionInterface;

final class PruneChallenges extends AbstractCommand
{
    public function __construct(private ConnectionInterface $db)
    {
        parent::__construct('aliyun-sms:prune');
        $this->setDescription('Delete expired SMS challenges and resend limits');
    }

    protected function fire(): int
    {
        $now = Carbon::now()->getTimestamp();
        foreach (['aliyun_sms_challenges', 'aliyun_sms_limits'] as $table) {
            $this->db->table($table)->where('expires_at', '<=', $now)->delete();
        }

        return 0;
    }
}
