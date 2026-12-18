<?php

namespace App\Domains\Security\Contracts\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
enum SecurityNotificationChannel: string
{
    case Mail = 'mail';
    case Slack = 'slack';
    case Both = 'both';

    public function label(): string
    {
        return match ($this) {
            self::Mail => 'Email',
            self::Slack => 'Slack',
            self::Both => 'Email and Slack',
        };
    }

    public function sendsMail(): bool
    {
        return $this !== self::Slack;
    }

    public function sendsSlack(): bool
    {
        return $this !== self::Mail;
    }
}
