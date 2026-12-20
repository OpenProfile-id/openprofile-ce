<?php

declare(strict_types=1);

namespace App\Form\Model;

use Symfony\Component\Validator\Constraints as Assert;

final class RegistrationData
{
    #[Assert\NotBlank]
    #[Assert\Length(min: 3, max: 30)]
    #[Assert\Regex(pattern: '/^[a-z0-9][a-z0-9-]{1,28}[a-z0-9]$/', message: 'Use lowercase letters, numbers and hyphens.')]
    public string $handle = '';

    #[Assert\NotBlank]
    #[Assert\Email]
    #[Assert\Length(max: 254)]
    public string $email = '';

    #[Assert\NotBlank]
    #[Assert\Length(min: 12, max: 128, minMessage: 'Use at least 12 characters.')]
    public string $plainPassword = '';
}
