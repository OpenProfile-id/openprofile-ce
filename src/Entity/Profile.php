<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\ProfileType;
use App\Enum\ProfileTheme;
use App\Repository\ProfileRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;

#[ORM\Entity(repositoryClass: ProfileRepository::class)]
#[ORM\Table(name: 'profile')]
#[ORM\Index(columns: ['type'], name: 'idx_profile_type')]
#[ORM\Index(fields: ['sitemapOptIn', 'id'], name: 'idx_profile_sitemap')]
#[UniqueEntity(fields: ['handle'], message: 'This OpenProfile address is already in use.')]
#[UniqueEntity(fields: ['publicId'], message: 'This profile ID is already in use.')]
#[ORM\HasLifecycleCallbacks]
class Profile
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 40, unique: true)]
    private string $publicId;

    #[ORM\Column(enumType: ProfileType::class)]
    private ProfileType $type;

    #[ORM\Column(length: 30, unique: true)]
    private string $handle;

    /** @var array<string, mixed> */
    #[ORM\Column(type: Types::JSON)]
    private array $draftData = [];

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $publishedData = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $publishedAt = null;

    #[ORM\Column(options: ['default' => true])]
    private bool $sitemapOptIn = true;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $deletedAt = null;

    /** @var Collection<int, ProfileMembership> */
    #[ORM\OneToMany(mappedBy: 'profile', targetEntity: ProfileMembership::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $memberships;

    /** @var Collection<int, ProfileHandle> */
    #[ORM\OneToMany(mappedBy: 'profile', targetEntity: ProfileHandle::class, cascade: ['persist', 'remove'])]
    private Collection $handles;

    public function __construct(string $publicId, ProfileType $type, string $handle)
    {
        $now = new \DateTimeImmutable();
        $this->publicId = $publicId;
        $this->type = $type;
        $this->handle = mb_strtolower(trim($handle));
        $this->createdAt = $now;
        $this->updatedAt = $now;
        $this->memberships = new ArrayCollection();
        $this->handles = new ArrayCollection([new ProfileHandle($this, $this->handle)]);
    }

    public function getId(): ?int { return $this->id; }
    public function getPublicId(): string { return $this->publicId; }
    public function getType(): ProfileType { return $this->type; }
    public function isPerson(): bool { return $this->type === ProfileType::Person; }
    public function isOrganization(): bool { return $this->type === ProfileType::Organization; }
    public function getHandle(): string { return $this->handle; }

    public function setHandle(string $handle): self
    {
        $this->handle = mb_strtolower(trim($handle));
        foreach ($this->handles as $claimed) {
            if ($claimed->getHandle() === $this->handle) {
                $this->touch();
                return $this;
            }
        }
        $this->handles->add(new ProfileHandle($this, $this->handle));
        $this->touch();
        return $this;
    }

    /** @return Collection<int, ProfileHandle> */
    public function getHandles(): Collection { return $this->handles; }

    /**
     * A rename changes the public address immediately, but must not publish any
     * pending draft edits or change the original publication timestamp.
     */
    public function refreshPublishedAddress(string $baseUrl): void
    {
        if ($this->publishedData === null) return;

        $url = rtrim($baseUrl, '/').'/'.rawurlencode($this->handle);
        $this->publishedData['handle'] = $this->handle;
        $this->publishedData['url'] = $url;
        if ($this->isPerson() && (array_key_exists('firstName', $this->publishedData) || array_key_exists('lastName', $this->publishedData))) {
            // A handle-only public name follows address changes, without using
            // or publishing any pending private draft changes.
            $this->publishedData['displayName'] = $this->getPublicDisplayName();
        }
        foreach (['career', 'wallet', 'projects', 'publications', 'services', 'team'] as $extension) {
            if (is_array($this->publishedData['extensions'][$extension] ?? null)) {
                $this->publishedData['extensions'][$extension]['url'] = $url.'/'.$extension;
            }
        }
        if (is_array($this->publishedData['legalNotice'] ?? null)) {
            $this->publishedData['legalNotice']['url'] = $url.'/imprint';
        }
        $this->publishedData['updatedAt'] = $this->updatedAt->format(DATE_ATOM);
    }

    /** @return array<string, mixed> */
    public function getDraftData(): array { return $this->draftData; }

    /** @param array<string, mixed> $draftData */
    public function setDraftData(array $draftData): self
    {
        $this->draftData = $draftData;
        $this->touch();
        return $this;
    }

    /** @return array<string, mixed>|null */
    public function getPublishedData(): ?array { return $this->publishedData; }

    /** HTML presentation is read exclusively from the published snapshot. */
    public function getPublishedTheme(): string
    {
        return ProfileTheme::resolve($this->publishedData['_profileTheme'] ?? null)->value;
    }

    /** Strip unsupported proof fields from the public copy without touching the stored snapshot. */
    public function getPublicPayload(): ?array
    {
        if ($this->publishedData === null) return null;
        $payload = $this->publishedData;
        unset($payload['_profileTheme'], $payload['theme']);
        $payload['displayName'] = $this->getPublicDisplayName();
        foreach (['verification', 'worldId', 'world_id', 'verified', 'verifiedHuman', 'proofs'] as $field) {
            unset($payload[$field]);
        }

        return $payload;
    }

    /** @param array<string, mixed>|null $publishedData */
    public function setPublishedData(?array $publishedData): self
    {
        $this->publishedData = $publishedData;
        $this->publishedAt = $publishedData === null ? null : new \DateTimeImmutable();
        $this->touch();
        return $this;
    }

    public function getPublishedAt(): ?\DateTimeImmutable { return $this->publishedAt; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
    public function getDeletedAt(): ?\DateTimeImmutable { return $this->deletedAt; }
    public function isDeleted(): bool { return $this->deletedAt !== null; }
    public function isPublished(): bool { return $this->publishedData !== null && !$this->isDeleted(); }
    public function isSitemapOptIn(): bool { return $this->sitemapOptIn; }
    public function setSitemapOptIn(bool $optIn): void { $this->sitemapOptIn = $optIn; }

    public function softDelete(): self
    {
        // Keep only the profile tombstone (ID + handle) so an old address is not
        // silently reassigned to another person. Profile content itself is erased.
        $this->draftData = [];
        $this->publishedData = null;
        $this->publishedAt = null;
        $this->sitemapOptIn = false;
        $this->deletedAt = new \DateTimeImmutable();
        $this->touch();
        return $this;
    }

    /** @return Collection<int, ProfileMembership> */
    public function getMemberships(): Collection { return $this->memberships; }

    public function addMembership(ProfileMembership $membership): self
    {
        if (!$this->memberships->contains($membership)) {
            $this->memberships->add($membership);
            $membership->setProfile($this);
        }
        return $this;
    }

    public function removeMembership(ProfileMembership $membership): self
    {
        if ($this->memberships->removeElement($membership) && $membership->getProfile() === $this) {
            $membership->setProfile(null);
        }
        return $this;
    }

    /** Name for the authenticated workspace; never use as a public fallback. */
    public function getDisplayName(): string
    {
        if ($this->isOrganization()) {
            $name = trim((string) ($this->draftData['organizationName'] ?? ''));
            return $name !== '' ? $name : $this->getPublicDisplayName();
        }

        $name = trim(implode(' ', array_filter([
            $this->draftData['firstName'] ?? null,
            $this->draftData['lastName'] ?? null,
        ])));

        return $name !== '' ? $name : $this->getPublicDisplayName();
    }

    /** Public names are derived solely from the published snapshot and handle. */
    public function getPublicDisplayName(): string
    {
        $published = $this->publishedData ?? [];
        if ($this->isPerson() && (array_key_exists('firstName', $published) || array_key_exists('lastName', $published))) {
            $parts = array_map(static fn (string $key): string => is_string($published[$key] ?? null) ? trim($published[$key]) : '', ['firstName', 'lastName']);
            $name = trim(implode(' ', $parts));
        } else {
            // With no structured names, use only a formatted name from the public snapshot.
            $name = is_string($published['displayName'] ?? null) ? trim($published['displayName']) : '';
            if ($name === '' && $this->isOrganization() && is_string($published['name'] ?? null)) $name = trim($published['name']);
        }

        return $name !== '' ? $name : $this->handle;
    }

    #[ORM\PreUpdate]
    public function updateTimestamp(PreUpdateEventArgs $event): void
    {
        // A listing preference must not invalidate an editor's saved draft revision.
        if (array_keys($event->getEntityChangeSet()) !== ['sitemapOptIn']) $this->touch();
    }
    public function touch(): void { $this->updatedAt = new \DateTimeImmutable(); }
}
