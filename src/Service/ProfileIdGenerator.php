<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\ProfileType;
use Symfony\Component\Uid\Ulid;

final class ProfileIdGenerator
{
    public function generate(ProfileType $type): string
    {
        $prefix = $type === ProfileType::Organization ? 'org_' : 'per_';
        return $prefix.mb_strtolower((string) new Ulid());
    }
}
