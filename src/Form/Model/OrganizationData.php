<?php

declare(strict_types=1);

namespace App\Form\Model;

use App\Service\ProfileEmojiPolicy;
use Symfony\Component\Validator\Constraints as Assert;

final class OrganizationData
{
    #[Assert\NotBlank]
    #[Assert\Length(max: 200)]
    #[Assert\Regex(pattern: ProfileEmojiPolicy::PATTERN, match: false, message: ProfileEmojiPolicy::MESSAGE)]
    public string $name = '';

    #[Assert\NotBlank]
    #[Assert\Length(min: 3, max: 30)]
    #[Assert\Regex(pattern: '/^[a-z0-9][a-z0-9-]{1,28}[a-z0-9]$/')]
    public string $handle = '';
}
