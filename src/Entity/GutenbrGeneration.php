<?php

declare(strict_types=1);

namespace SyliusGutenbrPlugin\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Resource\Model\ResourceInterface;
use SyliusGutenbrPlugin\Enum\GenerationStatus;

#[ORM\Entity]
#[ORM\Table(
    name: 'gutenbr_generation',
    indexes: [
        new ORM\Index(name: 'idx_gutenbr_gen_resource', columns: ['resource_type', 'resource_id', 'locale', 'service_code']),
        new ORM\Index(name: 'idx_gutenbr_gen_hash', columns: ['input_hash']),
        new ORM\Index(name: 'idx_gutenbr_gen_job', columns: ['job_id']),
    ],
)]
class GutenbrGeneration implements ResourceInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: ChannelInterface::class)]
    #[ORM\JoinColumn(name: 'channel_id', nullable: true, onDelete: 'SET NULL')]
    private ?ChannelInterface $channel = null;

    #[ORM\Column(name: 'resource_type', length: 32)]
    private string $resourceType;

    #[ORM\Column(name: 'resource_id')]
    private int $resourceId;

    /** Locale Sylius, ex. fr_FR */
    #[ORM\Column(length: 10)]
    private string $locale;

    /** Langue envoyée à Gutenbr */
    #[ORM\Column(length: 10)]
    private string $lang;

    #[ORM\Column(name: 'service_code', length: 20)]
    private string $serviceCode;

    #[ORM\Column(name: 'writer_code', length: 20, nullable: true)]
    private ?string $writerCode = null;

    #[ORM\Column(length: 20, enumType: GenerationStatus::class)]
    private GenerationStatus $status = GenerationStatus::Pending;

    /** @var array<string, mixed> */
    #[ORM\Column(name: 'input_payload', type: 'json')]
    private array $inputPayload;

    #[ORM\Column(name: 'input_hash', length: 64)]
    private string $inputHash;

    /** @var array<array-key, mixed>|null Tableau brut retourné par Gutenbr */
    #[ORM\Column(name: 'raw_response', type: 'json', nullable: true)]
    private ?array $rawResponse = null;

    #[ORM\Column(nullable: true)]
    private ?int $cost = null;

    #[ORM\Column(name: 'error_message', type: 'text', nullable: true)]
    private ?string $errorMessage = null;

    #[ORM\Column(type: 'smallint')]
    private int $attempts = 0;

    /** Réservés au mode asynchrone et aux lots (nullables, inutilisés au début). */
    #[ORM\Column(name: 'job_id', length: 64, nullable: true)]
    private ?string $jobId = null;

    #[ORM\Column(name: 'batch_id', length: 36, nullable: true)]
    private ?string $batchId = null;

    #[ORM\Column(name: 'created_at')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'generated_at', nullable: true)]
    private ?DateTimeImmutable $generatedAt = null;

    #[ORM\Column(name: 'applied_at', nullable: true)]
    private ?DateTimeImmutable $appliedAt = null;

    /**
     * @param array<string, mixed> $inputPayload
     */
    public function __construct(
        string $resourceType,
        int $resourceId,
        string $locale,
        string $lang,
        string $serviceCode,
        array $inputPayload,
        string $inputHash,
    ) {
        $this->resourceType = $resourceType;
        $this->resourceId = $resourceId;
        $this->locale = $locale;
        $this->lang = $lang;
        $this->serviceCode = $serviceCode;
        $this->inputPayload = $inputPayload;
        $this->inputHash = $inputHash;
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getChannel(): ?ChannelInterface
    {
        return $this->channel;
    }

    public function setChannel(?ChannelInterface $channel): void
    {
        $this->channel = $channel;
    }

    public function getResourceType(): string
    {
        return $this->resourceType;
    }

    public function setResourceType(string $resourceType): void
    {
        $this->resourceType = $resourceType;
    }

    public function getResourceId(): int
    {
        return $this->resourceId;
    }

    public function setResourceId(int $resourceId): void
    {
        $this->resourceId = $resourceId;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function setLocale(string $locale): void
    {
        $this->locale = $locale;
    }

    public function getLang(): string
    {
        return $this->lang;
    }

    public function setLang(string $lang): void
    {
        $this->lang = $lang;
    }

    public function getServiceCode(): string
    {
        return $this->serviceCode;
    }

    public function setServiceCode(string $serviceCode): void
    {
        $this->serviceCode = $serviceCode;
    }

    public function getWriterCode(): ?string
    {
        return $this->writerCode;
    }

    public function setWriterCode(?string $writerCode): void
    {
        $this->writerCode = $writerCode;
    }

    public function getStatus(): GenerationStatus
    {
        return $this->status;
    }

    public function setStatus(GenerationStatus $status): void
    {
        $this->status = $status;
    }

    /**
     * @return array<string, mixed>
     */
    public function getInputPayload(): array
    {
        return $this->inputPayload;
    }

    /**
     * @param array<string, mixed> $inputPayload
     */
    public function setInputPayload(array $inputPayload): void
    {
        $this->inputPayload = $inputPayload;
    }

    public function getInputHash(): string
    {
        return $this->inputHash;
    }

    public function setInputHash(string $inputHash): void
    {
        $this->inputHash = $inputHash;
    }

    /**
     * @return array<array-key, mixed>|null
     */
    public function getRawResponse(): ?array
    {
        return $this->rawResponse;
    }

    /**
     * @param array<array-key, mixed>|null $rawResponse
     */
    public function setRawResponse(?array $rawResponse): void
    {
        $this->rawResponse = $rawResponse;
    }

    public function getCost(): ?int
    {
        return $this->cost;
    }

    public function setCost(?int $cost): void
    {
        $this->cost = $cost;
    }

    public function getErrorMessage(): ?string
    {
        return $this->errorMessage;
    }

    public function setErrorMessage(?string $errorMessage): void
    {
        $this->errorMessage = $errorMessage;
    }

    public function getAttempts(): int
    {
        return $this->attempts;
    }

    public function setAttempts(int $attempts): void
    {
        $this->attempts = $attempts;
    }

    public function getJobId(): ?string
    {
        return $this->jobId;
    }

    public function setJobId(?string $jobId): void
    {
        $this->jobId = $jobId;
    }

    public function getBatchId(): ?string
    {
        return $this->batchId;
    }

    public function setBatchId(?string $batchId): void
    {
        $this->batchId = $batchId;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getGeneratedAt(): ?DateTimeImmutable
    {
        return $this->generatedAt;
    }

    public function getAppliedAt(): ?DateTimeImmutable
    {
        return $this->appliedAt;
    }

    /**
     * @return list<string>
     */
    public function getResponses(): array
    {
        $raw = $this->rawResponse ?? [];
        $items = array_is_list($raw) ? $raw : [$raw];
        $responses = [];
        foreach ($items as $item) {
            $response = is_array($item) ? ($item['result'] ?? $item['text'] ?? null) : $item;
            if (is_string($response)) {
                $responses[] = $response;
            }
        }

        return $responses;
    }

    /**
     * @param array<array-key, mixed> $raw
     */
    public function markGenerated(array $raw, ?int $cost): void
    {
        $this->rawResponse = $raw;
        $this->cost = $cost;
        $this->status = GenerationStatus::Generated;
        $this->generatedAt = new DateTimeImmutable();
    }

    public function markFailed(string $message): void
    {
        $this->errorMessage = $message;
        $this->status = GenerationStatus::Failed;
        ++$this->attempts;
    }

    public function accept(): void
    {
        $this->status = GenerationStatus::Accepted;
    }

    public function reject(): void
    {
        $this->status = GenerationStatus::Rejected;
    }

    public function markApplied(): void
    {
        $this->status = GenerationStatus::Applied;
        $this->appliedAt = new DateTimeImmutable();
    }
}
