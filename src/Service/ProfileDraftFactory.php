<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\ProfileType;

final class ProfileDraftFactory
{
    /** @return array<string, mixed> */
    public function create(ProfileType $type, string $handle, string $name = ''): array
    {
        $organization = $type === ProfileType::Organization;
        $draft = [
            'profileType' => $type->value,
            'theme' => 'original',
            'firstName' => '',
            'lastName' => '',
            'displayName' => '',
            'nickname' => '',
            'handle' => $handle,
            'jobTitle' => '',
            'organization' => '',
            'organizationName' => '',
            'legalName' => '',
            'tagline' => '',
            'industry' => '',
            'industryId' => '',
            'industryOther' => '',
            'city' => '',
            'region' => '',
            'country' => '',
            'street' => '',
            'postalCode' => '',
            'bio' => '',
            'email' => '',
            'emails' => [[
                'id' => 'email-primary',
                'address' => '',
                'label' => 'Work',
                'public' => false,
            ]],
            'photo' => '',
            'phones' => [[
                'id' => 'phone-primary',
                'label' => 'Mobile',
                'number' => '',
                'public' => false,
            ]],
            'links' => [],
            'expertise' => [],
            'wallets' => [],
            'pgp' => null,
            'legalNotice' => ['enabled' => false, 'text' => ''],
            'extensions' => [
                'wallet' => ['enabled' => false],
                'career' => ['enabled' => false, 'experience' => [], 'education' => [], 'skills' => [], 'certifications' => [], 'awards' => []],
                'projects' => ['enabled' => false, 'items' => []],
                'publications' => ['enabled' => false, 'items' => []],
                'services' => ['enabled' => false, 'items' => []],
            ],
            'visibility' => array_fill_keys([
                'nickname', 'photo', 'jobTitle', 'organization', 'legalName', 'tagline',
                'industry', 'location', 'street', 'postalCode', 'region', 'bio', 'email',
            ], false),
        ];

        if ($organization) {
            $draft['extensions']['team'] = ['enabled' => false, 'items' => []];
            $draft['organizationName'] = $name;
            $draft['displayName'] = $name;
            $draft['visibility']['tagline'] = true;
            $draft['visibility']['industry'] = true;
            $draft['visibility']['bio'] = true;
        } else {
            $draft['extensions']['interests'] = ['enabled' => false, 'items' => []];
            $draft['organizationProfile'] = null;
            $parts = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $draft['firstName'] = $parts[0] ?? '';
            $draft['lastName'] = count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : '';
            $draft['displayName'] = trim($name) !== '' ? trim($name) : $handle;
            $draft['visibility']['firstName'] = true;
            $draft['visibility']['lastName'] = true;
        }

        return $draft;
    }
}
