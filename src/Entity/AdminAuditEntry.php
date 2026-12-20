<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Keep identifiers and action names only, never profile field values or credentials. */
#[ORM\Entity]
#[ORM\Table(name: 'admin_audit_entry')]
#[ORM\Index(columns: ['created_at'], name: 'idx_admin_audit_created')]
class AdminAuditEntry
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;
    #[ORM\Column(nullable: true)]
    private ?int $actorId;
    #[ORM\Column(length: 32)]
    private string $action;
    #[ORM\Column(length: 20)]
    private string $targetType;
    #[ORM\Column(length: 40)]
    private string $targetId;
    /** @var list<string> */
    #[ORM\Column(type: 'json')]
    private array $fields;
    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @param list<string> $fields */
    public function __construct(?int $actorId, string $action, string $targetType, string $targetId, array $fields = [])
    {
        $this->actorId = $actorId;
        $this->action = $action;
        $this->targetType = $targetType;
        $this->targetId = $targetId;
        $this->fields = array_values(array_unique($fields));
        $this->createdAt = new \DateTimeImmutable();
    }
    public function getId(): ?int { return $this->id; }
    public function getActorId(): ?int { return $this->actorId; }
    public function getAction(): string { return $this->action; }
    public function getTargetType(): string { return $this->targetType; }
    public function getTargetId(): string { return $this->targetId; }
    public function getFields(): array { return $this->fields; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
