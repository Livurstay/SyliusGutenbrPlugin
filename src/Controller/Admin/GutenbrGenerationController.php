<?php

declare(strict_types=1);

namespace SyliusGutenbrPlugin\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use Sylius\Component\Core\Model\ChannelInterface;
use SyliusGutenbrPlugin\Entity\GutenbrConfig;
use SyliusGutenbrPlugin\Entity\GutenbrGeneration;
use SyliusGutenbrPlugin\Enum\GenerationStatus;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMINISTRATION_ACCESS')]
#[Route('/gutenbr-generations', name: 'gutenbr_generation_')]
final class GutenbrGenerationController extends AbstractController
{
    #[Route('/product/{productId}', name: 'product_history', methods: ['GET'], requirements: ['productId' => '\\d+'])]
    public function productHistory(int $productId, EntityManagerInterface $entityManager): JsonResponse
    {
        return $this->resourceHistory('product', $productId, $entityManager);
    }

    #[Route('/resource/{resourceType}/{resourceId}', name: 'resource_history', methods: ['GET'], requirements: ['resourceType' => 'product|taxon|catalog_promotion', 'resourceId' => '\\d+'])]
    public function resourceHistory(string $resourceType, int $resourceId, EntityManagerInterface $entityManager): JsonResponse
    {
        $generations = $entityManager->getRepository(GutenbrGeneration::class)->findBy(
            ['resourceType' => $resourceType, 'resourceId' => $resourceId],
            ['serviceCode' => 'ASC', 'createdAt' => 'DESC', 'id' => 'DESC'],
        );

        return new JsonResponse($this->formatGenerations($generations, $entityManager));
    }

    #[Route('/draft/{resourceType}', name: 'draft_history', methods: ['GET'], requirements: ['resourceType' => 'product|taxon|catalog_promotion'])]
    public function draftHistory(string $resourceType, Request $request): JsonResponse
    {
        $draftId = $request->query->getString('draft_id');
        if (!preg_match('/^[a-f0-9]{32}$/', $draftId) || !$request->hasSession()) {
            return new JsonResponse([]);
        }

        $drafts = $request->getSession()->get('gutenbr.pending_generations', []);
        $generations = is_array($drafts) ? ($drafts[$resourceType][$draftId] ?? []) : [];
        if (!is_array($generations)) {
            return new JsonResponse([]);
        }

        $items = [];
        foreach (array_reverse($generations) as $generation) {
            if (!is_array($generation)) {
                continue;
            }

            $rawResponse = is_array($generation['raw_response'] ?? null) ? $generation['raw_response'] : [];
            $items[] = [
                'serviceName' => $this->serviceName($generation['service_name'] ?? null, (string) ($generation['service_code'] ?? '')),
                'createdAt' => is_string($generation['generated_at'] ?? null) ? $generation['generated_at'] : '',
                'responses' => $this->extractResponses($rawResponse),
            ];
        }

        return new JsonResponse($items);
    }

    /**
     * @param iterable<GutenbrGeneration> $generations
     *
     * @return list<array{serviceName: string, createdAt: string, responses: list<string>}>
     */
    private function formatGenerations(iterable $generations, EntityManagerInterface $entityManager): array
    {
        $items = [];
        foreach ($generations as $generation) {
            if (!$generation instanceof GutenbrGeneration) {
                continue;
            }

            $code = $generation->getServiceCode();
            $channel = $generation->getChannel();
            $configuration = $channel === null ? null : $entityManager->getRepository(GutenbrConfig::class)->findOneBy(['channel' => $channel]);
            $name = $configuration?->getServices()[$code]['name'] ?? null;
            $items[] = [
                'serviceName' => $this->serviceName($name, $code),
                'createdAt' => $generation->getCreatedAt()->format(\DATE_ATOM),
                'responses' => $generation->getResponses(),
            ];
        }

        return $items;
    }

    private function serviceName(mixed $name, string $code): string
    {
        return is_string($name) && trim($name) !== '' && strtolower(trim($name)) !== 'null' ? $name : $code;
    }

    /**
     * @param array<array-key, mixed> $raw
     *
     * @return list<string>
     */
    private function extractResponses(array $raw): array
    {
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

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request, EntityManagerInterface $entityManager): Response
    {
        $criteria = [];
        $statusParam = $request->query->getString('status');
        if ($statusParam !== '') {
            $status = GenerationStatus::tryFrom($statusParam);
            if ($status !== null) {
                $criteria['status'] = $status;
            }
        }

        $resourceType = $request->query->getString('resource_type');
        if ($resourceType !== '') {
            $criteria['resourceType'] = $resourceType;
        }

        $channel = $request->query->getString('channel');
        if ($channel !== '' && ctype_digit($channel)) {
            $criteria['channel'] = (int) $channel;
        }

        $serviceCode = trim($request->query->getString('service_code'));
        if ($serviceCode !== '') {
            $criteria['serviceCode'] = $serviceCode;
        }

        $resourceId = $request->query->getString('resource_id');
        if ($resourceId !== '' && ctype_digit($resourceId)) {
            $criteria['resourceId'] = (int) $resourceId;
        }

        /** @var list<GutenbrGeneration> $generations */
        $generations = $entityManager->getRepository(GutenbrGeneration::class)->findBy($criteria, ['id' => 'DESC']);

        $channels = $entityManager->getRepository(ChannelInterface::class)->findBy([], ['name' => 'ASC']);
        $configurations = $entityManager->getRepository(GutenbrConfig::class)->findAll();
        $services = [];
        foreach ($configurations as $configuration) {
            foreach ($configuration->getServices() as $code => $service) {
                $name = $service['name'] ?? null;
                if (!isset($services[$code]) || $services[$code] === (string) $code) {
                    $services[$code] = is_string($name) && trim($name) !== '' && strtolower(trim($name)) !== 'null' ? $name : (string) $code;
                }
            }
        }
        if ($serviceCode !== '' && !isset($services[$serviceCode])) {
            $services[$serviceCode] = $serviceCode;
        }
        asort($services, \SORT_NATURAL | \SORT_FLAG_CASE);

        return $this->render('@SyliusGutenbrPlugin/admin/gutenbr_generation/index.html.twig', [
            'generations' => $generations,
            'channels' => $channels,
            'services' => $services,
            'selected_status' => $statusParam,
            'selected_resource_type' => $resourceType,
            'selected_channel' => $channel,
            'selected_service_code' => $serviceCode,
            'selected_resource_id' => $resourceId,
            'statuses' => GenerationStatus::cases(),
        ]);
    }

    #[Route('/{id}', name: 'show', methods: ['GET'], requirements: ['id' => '\\d+'])]
    public function show(int $id, EntityManagerInterface $entityManager): Response
    {
        $generation = $entityManager->find(GutenbrGeneration::class, $id);
        if (!$generation instanceof GutenbrGeneration) {
            throw new NotFoundHttpException();
        }

        return $this->render('@SyliusGutenbrPlugin/admin/gutenbr_generation/show.html.twig', [
            'generation' => $generation,
        ]);
    }
}
