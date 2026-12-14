<?php

declare(strict_types=1);

namespace App;

enum UserStatus: string
{
    case Active = 'active';
    case Disabled = 'disabled';
    case Pending = 'pending';
}
