<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Fixed diagnostics only: never includes token claims, keys or provider data. */
#[Exclude]
final class LinkedInTokenValidationException extends \InvalidArgumentException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('LinkedIn authentication token could not be verified.');
    }
}
