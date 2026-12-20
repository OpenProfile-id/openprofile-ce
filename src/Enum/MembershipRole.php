<?php

declare(strict_types=1);

namespace App\Enum;

enum MembershipRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Editor = 'editor';

    public function canManageMembers(): bool
    {
        return $this === self::Owner || $this === self::Admin;
    }
}
