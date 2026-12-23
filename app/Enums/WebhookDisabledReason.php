<?php

declare(strict_types=1);

namespace App\Enums;

enum WebhookDisabledReason: string
{
    case Manual = 'manual';
    case Gone = 'gone';
    case Failing = 'failing';
}
