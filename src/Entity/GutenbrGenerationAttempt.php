<?php

declare(strict_types=1);

namespace SyliusGutenbrPlugin\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Sylius\Component\Core\Model\ChannelInterface;

#[ORM\Entity]
#[ORM\Table(name: 'gutenbr_generation_attempt')]
#[ORM\UniqueConstraint(name: 'uniq_gutenbr_attempt_key', columns: ['attempt_key'])]
#[ORM\Index(name: 'idx_gutenbr_attempt_quota', columns: ['admin_id', 'channel_id', 'created_at'])]
class GutenbrGenerationAttempt
{
    public const UNKNOWN = 'unknown';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: ChannelInterface::class)]
    #[ORM\JoinColumn(name: 'channel_id', nullable: false)]
    private ChannelInterface $channel;

    #[ORM\ManyToOne(targetEntity: GutenbrGeneration::class)]
    #[ORM\JoinColumn(name: 'generation_id', nullable: true, onDelete: 'SET NULL')]
    private ?GutenbrGeneration $generation = null;

    #[ORM\Column(name: 'attempt_key', length: 255)]
    private string $attemptKey;

    #[ORM\Column(name: 'service_code', length: 20)]
    private string $serviceCode;

    #[ORM\Column(name: 'resource_type', length: 32)]
    private string $resourceType;

    #[ORM\Column(name: 'resource_id', nullable: true)]
    private ?int $resourceId;

    #[ORM\Column(name: 'draft_id', length: 255, nullable: true)]
    private ?string $draftId;

    #[ORM\Column(name: 'admin_id')]
    private int $adminId;

    #[ORM\Column(length: 20)]
    private string $status = self::UNKNOWN;

    #[ORM\Column(name: 'created_at')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'finished_at', nullable: true)]
    private ?DateTimeImmutable $finishedAt = null;

    /** @var array<array-key, mixed>|null */
    #[ORM\Column(name: 'response', type: 'json', nullable: true)]
    private ?array $response = null;

    #[ORM\Column(name: 'safe_error', type: 'text', nullable: true)]
    private ?string $safeError = null;

    public function __construct(string $attemptKey, ChannelInterface $channel, string $serviceCode, string $resourceType, ?int $resourceId, ?string $draftId, int $adminId)
    {
        if (($resourceId === null) === ($draftId === null) || $draftId === '') {
            throw new \InvalidArgumentException('Provide either a resource ID or a non-empty draft ID.');
        }

        $this->attemptKey = $attemptKey;
        $this->channel = $channel;
        $this->serviceCode = $serviceCode;
        $this->resourceType = $resourceType;
        $this->resourceId = $resourceId;
        $this->draftId = $draftId;
        $this->adminId = $adminId;
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAttemptKey(): string
    {
        return $this->attemptKey;
    }

    public function getChannel(): ChannelInterface
    {
        return $this->channel;
    }

    public function getServiceCode(): string
    {
        return $this->serviceCode;
    }

    public function getResourceType(): string
    {
        return $this->resourceType;
    }

    public function getResourceId(): ?int
    {
        return $this->resourceId;
    }

    public function getDraftId(): ?string
    {
        return $this->draftId;
    }

    public function getAdminId(): int
    {
        return $this->adminId;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getFinishedAt(): ?DateTimeImmutable
    {
        return $this->finishedAt;
    }

    /** @return array<array-key, mixed>|null */
    public function getResponse(): ?array
    {
        return $this->response;
    }

    public function getSafeError(): ?string
    {
        return $this->safeError;
    }

    public function getGeneration(): ?GutenbrGeneration
    {
        return $this->generation;
    }

    public function setGeneration(?GutenbrGeneration $generation): void
    {
        $this->generation = $generation;
    }

    /** @param array<array-key, mixed> $response */
    public function markSucceeded(array $response): void
    {
        $this->finish(self::SUCCEEDED);
        $this->response = $response;
    }

    public function markFailed(string $safeError): void
    {
        $this->finish(self::FAILED);
        $this->safeError = $safeError;
    }

    private function finish(string $status): void
    {
        if ($this->status !== self::UNKNOWN) {
            throw new \LogicException('The attempt has already finished.');
        }

        $this->status = $status;
        $this->finishedAt = new DateTimeImmutable();
    }
}
