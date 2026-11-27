<?php

declare(strict_types=1);

namespace SyliusGutenbrPlugin\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Sylius\Component\Core\Model\CatalogPromotionInterface;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\ProductInterface;
use Sylius\Component\Core\Model\TaxonInterface;
use SyliusGutenbrPlugin\Entity\GutenbrGeneration;
use SyliusGutenbrPlugin\Entity\GutenbrGenerationAttempt;
use Symfony\Component\HttpFoundation\RequestStack;

final class GutenbrGenerationDraftListener
{
    /** @var list<array{resourceType: string, resourceId: int, draftId: string, generations: list<array<string, mixed>>}> */
    private array $queued = [];

    private bool $flushing = false;

    public function __construct(private readonly RequestStack $requestStack)
    {
    }

    public function postPersist(PostPersistEventArgs $args): void
    {
        $resource = $args->getObject();
        if ($resource instanceof ProductInterface) {
            $resourceType = 'product';
        } elseif ($resource instanceof TaxonInterface) {
            $resourceType = 'taxon';
        } elseif ($resource instanceof CatalogPromotionInterface) {
            $resourceType = 'catalog_promotion';
        } else {
            return;
        }
        $request = $this->requestStack->getCurrentRequest();
        if ($request === null || !$request->hasSession()) {
            return;
        }

        $resourceId = $resource->getId();
        if (!is_int($resourceId) && !(is_string($resourceId) && ctype_digit($resourceId))) {
            return;
        }

        $draftId = $request->request->get('_gutenbr_draft_id');
        if (!is_string($draftId) || !preg_match('/^[a-f0-9]{32}$/', $draftId)) {
            return;
        }

        $drafts = $request->getSession()->get('gutenbr.pending_generations', []);
        $generations = is_array($drafts) ? ($drafts[$resourceType][$draftId] ?? []) : [];
        if (!is_array($generations) || $generations === []) {
            return;
        }

        $this->queued[] = [
            'resourceType' => $resourceType,
            'resourceId' => (int) $resourceId,
            'draftId' => $draftId,
            'generations' => array_values(array_filter($generations, 'is_array')),
        ];
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        if ($this->flushing || $this->queued === []) {
            return;
        }

        $entityManager = $args->getObjectManager();
        if (!$entityManager instanceof EntityManagerInterface) {
            return;
        }

        $queued = $this->queued;
        $this->queued = [];
        $this->flushing = true;

        try {
            foreach ($queued as $item) {
                foreach ($item['generations'] as $draftGeneration) {
                    $generation = $this->createGeneration($draftGeneration, $item['resourceType'], $item['resourceId'], $args);
                    if ($generation !== null) {
                        $entityManager->persist($generation);
                        $requestKey = $draftGeneration['request_key'] ?? null;
                        if (is_string($requestKey) && preg_match('/\A[a-f0-9]{32}\z/', $requestKey)) {
                            $attempt = $entityManager->getRepository(GutenbrGenerationAttempt::class)->findOneBy(['attemptKey' => $requestKey]);
                            if ($attempt instanceof GutenbrGenerationAttempt && $attempt->getResourceType() === $item['resourceType'] && $attempt->getDraftId() === $item['draftId']) {
                                $attempt->setGeneration($generation);
                            }
                        }
                    }
                }
            }

            $entityManager->flush();

            $request = $this->requestStack->getCurrentRequest();
            if ($request !== null && $request->hasSession()) {
                $session = $request->getSession();
                $drafts = $session->get('gutenbr.pending_generations', []);
                if (!is_array($drafts)) {
                    $drafts = [];
                }
                foreach ($queued as $item) {
                    unset($drafts[$item['resourceType']][$item['draftId']]);
                    if (($drafts[$item['resourceType']] ?? []) === []) {
                        unset($drafts[$item['resourceType']]);
                    }
                }
                $session->set('gutenbr.pending_generations', $drafts);
            }
        } catch (\Throwable) {
            $this->queued = [...$queued, ...$this->queued];
        } finally {
            $this->flushing = false;
        }
    }

    /**
     * @param array<string, mixed> $draftGeneration
     */
    private function createGeneration(array $draftGeneration, string $resourceType, int $resourceId, PostFlushEventArgs $args): ?GutenbrGeneration
    {
        $objectManager = $args->getObjectManager();

        $channelId = $draftGeneration['channel_id'] ?? null;
        $serviceCode = $draftGeneration['service_code'] ?? null;
        $locale = $draftGeneration['locale'] ?? null;
        $lang = $draftGeneration['lang'] ?? null;
        $fields = $draftGeneration['input_payload'] ?? null;
        $inputHash = $draftGeneration['input_hash'] ?? null;
        $response = $draftGeneration['raw_response'] ?? null;
        if ((!is_int($channelId) && !(is_string($channelId) && ctype_digit($channelId))) ||
            !is_string($serviceCode) || !is_string($locale) || !is_string($lang) ||
            !is_array($fields) || !is_string($inputHash) || !is_array($response)
        ) {
            return null;
        }

        $generation = new GutenbrGeneration($resourceType, $resourceId, $locale, $lang, $serviceCode, $fields, $inputHash);
        $generation->setChannel($objectManager->getReference(ChannelInterface::class, (int) $channelId));
        $writerCode = $draftGeneration['writer_code'] ?? null;
        $generation->setWriterCode(is_string($writerCode) ? $writerCode : null);
        $cost = $draftGeneration['cost'] ?? null;
        $generation->markGenerated($response, is_int($cost) ? $cost : null);

        return $generation;
    }
}
