<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Profile;
use App\Service\ProfileSocialImage;
use Symfony\Component\String\TruncateMode;
use Symfony\Component\String\UnicodeString;
use Twig\Attribute\AsTwigFunction;

final class ProfileMetadata
{
    public function __construct(private readonly ProfileSocialImage $socialImages) {}

    #[AsTwigFunction('profile_social_image')]
    public function socialImage(Profile $profile): array
    {
        return $this->socialImages->metadata($profile);
    }

    #[AsTwigFunction('profile_meta_description', isSafe: ['html'])]
    public function description(string $text): string
    {
        $description = (new UnicodeString($text))->collapseWhitespace()->truncate(220, '…', TruncateMode::WordBefore);

        // Keep the double-quoted attribute and its escaping together. Apostrophes are literal here.
        return sprintf(
            '<meta name="description" content="%1$s">'."\n".
            '  <meta property="og:description" content="%1$s">'."\n".
            '  <meta name="twitter:description" content="%1$s">',
            htmlspecialchars((string) $description, ENT_COMPAT | ENT_SUBSTITUTE, 'UTF-8'),
        );
    }
}
