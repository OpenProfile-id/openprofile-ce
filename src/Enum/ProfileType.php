<?php

declare(strict_types=1);

namespace App\Enum;

enum ProfileType: string
{
    case Person = 'person';
    case Organization = 'organization';
}
