<?php

declare(strict_types=1);

namespace App\Form\Model;

use Symfony\Component\Validator\Constraints as Assert;

final class PasswordResetData
{
    #[Assert\NotBlank]
    #[Assert\Length(min: 12, max: 128)]
    public string $plainPassword = '';
}
