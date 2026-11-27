<?php

declare(strict_types=1);

namespace SyliusGutenbrPlugin\Entity;

use Doctrine\ORM\Mapping as ORM;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Resource\Model\ResourceInterface;

#[ORM\Entity]
#[ORM\Table(name: 'gutenbr_config')]
#[ORM\UniqueConstraint(name: 'uniq_gutenbr_config_channel', columns: ['channel_id'])]
class GutenbrConfig implements ResourceInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: ChannelInterface::class)]
    #[ORM\JoinColumn(name: 'channel_id', nullable: false, onDelete: 'CASCADE')]
    private ?ChannelInterface $channel = null;

    /** Clé API chiffrée (jamais en clair en base). */
    #[ORM\Column(name: 'api_key_encrypted', type: 'text', nullable: true)]
    private ?string $apiKeyEncrypted = null;

    #[ORM\Column(name: 'default_writer_code', length: 20, nullable: true)]
    private ?string $defaultWriterCode = null;

    /**
     * Locale Sylius => code de langue Gutenbr, ex. ['fr_FR' => 'FR'].
     *
     * @var array<string, string>
     */
    #[ORM\Column(name: 'locale_map', type: 'json')]
    private array $localeMap = [];

    /**
     * Par code de service : activation, cible Sylius et métadonnées Gutenbr mises en cache.
     * ex. ['DESC01' => ['enabled' => true, 'target' => 'product.description', 'category' => ['code' => 'product', 'name' => 'Product'], 'name' => 'Description', 'fields' => []]]
     *
     * @var array<string, array{enabled: bool, target: ?string, category?: string|array{code?: string, name?: string, ...}, name?: string|null, fields?: mixed}>
     */
    #[ORM\Column(type: 'json')]
    private array $services = [];

    /**
     * Où trouver la marque, ex. ['type' => 'attribute', 'code' => 'brand'].
     *
     * @var array<string, string>
     */
    #[ORM\Column(name: 'brand_source', type: 'json')]
    private array $brandSource = [];

    /** Si vrai, les générations sont appliquées sans relecture. */
    #[ORM\Column(name: 'auto_apply')]
    private bool $autoApply = false;

    #[ORM\Column]
    private bool $enabled = false;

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

    public function getApiKeyEncrypted(): ?string
    {
        return $this->apiKeyEncrypted;
    }

    public function setApiKeyEncrypted(?string $apiKeyEncrypted): void
    {
        $this->apiKeyEncrypted = $apiKeyEncrypted;
    }

    public function getDefaultWriterCode(): ?string
    {
        return $this->defaultWriterCode;
    }

    public function setDefaultWriterCode(?string $defaultWriterCode): void
    {
        $this->defaultWriterCode = $defaultWriterCode;
    }

    /**
     * @return array<string, string>
     */
    public function getLocaleMap(): array
    {
        return $this->localeMap;
    }

    /**
     * @param array<string, string> $localeMap
     */
    public function setLocaleMap(array $localeMap): void
    {
        $this->localeMap = $localeMap;
    }

    /**
     * @return array<string, array{enabled: bool, target: ?string, category?: string|array{code?: string, name?: string, ...}, name?: string|null, fields?: mixed, cost?: mixed}>
     */
    public function getServices(): array
    {
        return $this->services;
    }

    /**
     * @param array<string, array{enabled: bool, target: ?string, category?: string|array{code?: string, name?: string, ...}, name?: string|null, fields?: mixed, cost?: mixed}> $services
     */
    public function setServices(array $services): void
    {
        $this->services = $services;
    }

    /**
     * @return array<string, string>
     */
    public function getBrandSource(): array
    {
        return $this->brandSource;
    }

    /**
     * @param array<string, string> $brandSource
     */
    public function setBrandSource(array $brandSource): void
    {
        $this->brandSource = $brandSource;
    }

    public function isAutoApply(): bool
    {
        return $this->autoApply;
    }

    public function setAutoApply(bool $autoApply): void
    {
        $this->autoApply = $autoApply;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): void
    {
        $this->enabled = $enabled;
    }
}
