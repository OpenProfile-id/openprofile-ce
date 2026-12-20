<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Profile;
use App\Entity\User;
use App\Enum\ProfileType;
use App\Repository\ProfileRepository;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class WorkspaceBootstrapBuilder
{
    public function __construct(
        private readonly ProfileRepository $profiles,
        private readonly UrlGeneratorInterface $urls,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly string $baseUrl,
        private readonly string $instanceName,
        private readonly string $publicDomain,
        private readonly PublicProfilePayload $publicPayload,
    ) {}

    /** @return array<string, mixed> */
    public function build(User $user, ?Profile $current, string $source = 'draft'): array
    {
        $all = $this->profiles->findForUser($user);
        $states = [];
        $organizations = [];
        $personal = null;

        foreach ($all as $profile) {
            $ref = $profile->getType() === ProfileType::Person ? 'personal' : $profile->getPublicId();
            $published = $this->publicPayload->forProfile($profile);
            // Proofs come from the server projection below, never an old or
            // imported draft. Keep the saved document untouched on reads.
            $draft = $profile->getDraftData();
            unset($draft['proofs']);
            $state = [
                'ref' => $ref,
                'type' => $profile->getType()->value,
                'profileId' => $profile->getPublicId(),
                'handle' => $profile->getHandle(),
                // Match the database's second precision, including entities
                // that were just saved and still contain microseconds in PHP.
                'generation' => 'server-'.$profile->getUpdatedAt()->format('U').'000000',
                'draft' => $draft,
                'published' => $published === null ? null : [
                    'payload' => $published,
                    'theme' => $profile->getPublishedTheme(),
                    'at' => $profile->getPublishedAt()?->format(DATE_ATOM) ?? $profile->getUpdatedAt()->format(DATE_ATOM),
                ],
                'savedAt' => $profile->getUpdatedAt()->format(DATE_ATOM),
                'proofs' => $published['proofs'] ?? [],
            ];
            $states[$ref] = $state;
            if ($profile->getType() === ProfileType::Person) {
                $personal ??= $state;
            } else {
                $organizations[] = [
                    'id' => $profile->getPublicId(),
                    'profileId' => $profile->getPublicId(),
                    'type' => 'organization',
                    'name' => $profile->getDisplayName(),
                    'handle' => $profile->getHandle(),
                    'createdAt' => $profile->getCreatedAt()->format(DATE_ATOM),
                    'updatedAt' => $profile->getUpdatedAt()->format(DATE_ATOM),
                ];
            }
        }

        $currentRef = $current === null ? null : ($current->getType() === ProfileType::Person ? 'personal' : $current->getPublicId());
        $organization = $current?->getType() === ProfileType::Organization ? [
            'id' => $current->getPublicId(),
            'profileId' => $current->getPublicId(),
            'name' => $current->getDisplayName(),
            'handle' => $current->getHandle(),
        ] : null;

        return [
            'serverBacked' => true,
            'source' => $source,
            'instance' => [
                'name' => $this->instanceName,
                'baseUrl' => rtrim($this->baseUrl, '/'),
                'publicDomain' => $this->publicDomain,
            ],
            'account' => [
                'id' => (string) $user->getId(),
                'email' => $user->getEmail(),
                'verified' => $user->isVerified(),
            ],
            'currentRef' => $currentRef,
            'current' => $current === null ? null : [
                'ref' => $currentRef,
                'type' => $current->getType()->value,
                'profileId' => $current->getPublicId(),
                'organization' => $organization,
            ],
            'personal' => $personal,
            'organizations' => $organizations,
            'states' => $states,
            'api' => $current === null ? [] : [
                'sync' => $this->urls->generate('api_profile_state', ['publicId' => $current->getPublicId()]),
                'photoUpload' => $this->urls->generate('api_profile_photo_upload', ['publicId' => $current->getPublicId()]),
                'delete' => $this->urls->generate('api_profile_delete', ['publicId' => $current->getPublicId()]),
                'organizationCreate' => $this->urls->generate('api_organization_create'),
                'verification' => $this->urls->generate('api_profile_verification', ['publicId' => $current->getPublicId()]),
                ...($current->isOrganization() ? ['teamSearch' => $this->urls->generate('api_profile_team_search', ['publicId' => $current->getPublicId()])] : []),
                ...($current->isPerson() ? ['organizationSearch' => $this->urls->generate('api_profile_organization_search', ['publicId' => $current->getPublicId()])] : []),
            ],
            'csrf' => $current === null ? [] : [
                'profileState' => $this->csrf->getToken('profile_state_'.$current->getPublicId())->getValue(),
                'profileDelete' => $this->csrf->getToken('profile_delete_'.$current->getPublicId())->getValue(),
                'organizationCreate' => $this->csrf->getToken('organization_create')->getValue(),
                'verification' => $this->csrf->getToken('verification_'.$current->getPublicId())->getValue(),
            ],
        ];
    }
}
