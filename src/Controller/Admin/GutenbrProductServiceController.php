<?php

declare(strict_types=1);

namespace SyliusGutenbrPlugin\Controller\Admin;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Sylius\Component\Core\Model\CatalogPromotionInterface;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\ProductInterface;
use Sylius\Component\Core\Model\TaxonInterface;
use SyliusGutenbrPlugin\Client\Exception\AuthenticationException;
use SyliusGutenbrPlugin\Client\Exception\GutenbrApiException;
use SyliusGutenbrPlugin\Client\Exception\NotFoundException as GutenbrNotFoundException;
use SyliusGutenbrPlugin\Client\Exception\RateLimitException;
use SyliusGutenbrPlugin\Client\GutenbrClientFactoryInterface;
use SyliusGutenbrPlugin\Client\GutenbrClientInterface;
use SyliusGutenbrPlugin\Entity\GutenbrConfig;
use SyliusGutenbrPlugin\Entity\GutenbrGeneration;
use SyliusGutenbrPlugin\Entity\GutenbrGenerationAttempt;
use SyliusGutenbrPlugin\Security\ApiKeyEncryptor;
use SyliusGutenbrPlugin\Service\AttemptAdmission;
use SyliusGutenbrPlugin\Validation\FieldValidator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMINISTRATION_ACCESS')]
#[Route('/gutenbr', name: 'gutenbr_')]
final class GutenbrProductServiceController extends AbstractController
{
    private const MAX_WRITING_HISTORY_PAGES = 5;

    /**
     * @param class-string<ProductInterface> $productClass
     * @param class-string<TaxonInterface> $taxonClass
     * @param class-string<CatalogPromotionInterface> $catalogPromotionClass
     */
    public function __construct(
        private readonly string $productClass,
        private readonly string $taxonClass = TaxonInterface::class,
        private readonly string $catalogPromotionClass = CatalogPromotionInterface::class,
        private readonly FieldValidator $fieldValidator = new FieldValidator(),
    ) {
    }

    #[Route('/products/{productId}/services', name: 'product_services_index', requirements: ['productId' => '\\d+'], methods: ['GET'])]
    public function index(
        int $productId,
        Request $request,
        EntityManagerInterface $entityManager,
        ApiKeyEncryptor $apiKeyEncryptor,
        GutenbrClientFactoryInterface $clientFactory,
    ): JsonResponse {
        return $this->indexForResource('product', $productId, $request, $entityManager, $apiKeyEncryptor, $clientFactory);
    }

    #[Route('/resources/{resourceType}/{resourceId}/services', name: 'resource_services_index', requirements: ['resourceType' => 'taxon|catalog_promotion', 'resourceId' => '\\d+'], methods: ['GET'])]
    public function resourceIndex(
        string $resourceType,
        int $resourceId,
        Request $request,
        EntityManagerInterface $entityManager,
        ApiKeyEncryptor $apiKeyEncryptor,
        GutenbrClientFactoryInterface $clientFactory,
    ): JsonResponse {
        return $this->indexForResource($resourceType, $resourceId, $request, $entityManager, $apiKeyEncryptor, $clientFactory);
    }

    #[Route('/drafts/{resourceType}/services', name: 'resource_draft_services_index', requirements: ['resourceType' => 'product|taxon|catalog_promotion'], methods: ['GET'])]
    public function draftIndex(
        string $resourceType,
        Request $request,
        EntityManagerInterface $entityManager,
        ApiKeyEncryptor $apiKeyEncryptor,
        GutenbrClientFactoryInterface $clientFactory,
    ): JsonResponse {
        return $this->indexForResource($resourceType, null, $request, $entityManager, $apiKeyEncryptor, $clientFactory);
    }

    private function indexForResource(
        string $resourceType,
        ?int $resourceId,
        Request $request,
        EntityManagerInterface $entityManager,
        ApiKeyEncryptor $apiKeyEncryptor,
        GutenbrClientFactoryInterface $clientFactory,
    ): JsonResponse {
        $configurations = $this->getResourceConfigurations($resourceType, $resourceId, $entityManager);
        $channels = array_values(array_map(
            static fn (array $item): array => $item['channel_data'],
            $configurations,
        ));

        if ($channels === []) {
            return new JsonResponse(['channels' => [], 'services' => []]);
        }

        $channelCode = $request->query->getString('channel_code');
        if ($channelCode === '' && count($configurations) > 1) {
            return new JsonResponse(['channels' => $channels, 'services' => []]);
        }

        $selectedCode = $channelCode !== '' ? $channelCode : (string) array_key_first($configurations);
        $configuration = $configurations[$selectedCode]['configuration'] ?? null;
        if (!$configuration instanceof GutenbrConfig) {
            throw new NotFoundHttpException('The selected channel is not available for this resource.');
        }

        $configuredServices = $configuration->getServices();
        $services = [];
        $hasUnnamedServices = false;
        foreach ($configuredServices as $serviceCode => $serviceConfiguration) {
            if (empty($serviceConfiguration['enabled'])) {
                continue;
            }

            if (!$this->hasAllowedCategory($resourceType, $serviceConfiguration)) {
                continue;
            }

            $serviceName = $serviceConfiguration['name'] ?? null;
            if (!is_string($serviceName) || trim($serviceName) === '' || strtolower(trim($serviceName)) === 'null') {
                $hasUnnamedServices = true;

                continue;
            }

            $services[$serviceCode] = [
                'code' => $serviceCode,
                'name' => $serviceName,
            ];
            $serviceCost = $serviceConfiguration['cost'] ?? null;
            if ($this->isValidCreditAmount($serviceCost)) {
                $services[$serviceCode]['cost'] = $serviceCost;
            }
        }
        uksort($services, 'strcasecmp');

        $client = $this->createClientForConfiguration($configuration, $apiKeyEncryptor, $clientFactory);
        $balance = null;
        if ($client instanceof GutenbrClientInterface) {
            try {
                $balanceData = $client->getBalance();
                $creditsRemaining = $balanceData['credits_remaining'] ?? $balanceData['balance'] ?? null;
                if ($this->isValidCreditAmount($creditsRemaining)) {
                    $balance = $creditsRemaining;
                }
            } catch (\Throwable) {
            }

            foreach ($services as &$service) {
                if (array_key_exists('cost', $service)) {
                    continue;
                }

                try {
                    $serviceDetails = $client->getService($service['code']);
                    $serviceCost = $serviceDetails['cost'] ?? null;
                    if ($this->isValidCreditAmount($serviceCost)) {
                        $service['cost'] = $serviceCost;
                    }
                } catch (\Throwable) {
                }
            }
            unset($service);
        }

        $responseData = [
            'channel' => $configurations[$selectedCode]['channel_data'],
            'channels' => $channels,
            'services' => array_values($services),
            'hasUnnamedServices' => $hasUnnamedServices,
        ];
        if ($balance !== null) {
            $responseData['balance'] = $balance;
        }

        return new JsonResponse($responseData);
    }

    private function createClientForConfiguration(
        GutenbrConfig $configuration,
        ApiKeyEncryptor $apiKeyEncryptor,
        GutenbrClientFactoryInterface $clientFactory,
    ): ?GutenbrClientInterface {
        $encryptedKey = $configuration->getApiKeyEncrypted();
        if ($encryptedKey === null || trim($encryptedKey) === '') {
            return null;
        }

        try {
            return $clientFactory->createClient($apiKeyEncryptor->decrypt($encryptedKey));
        } catch (\Throwable) {
            return null;
        }
    }

    private function isValidCreditAmount(mixed $amount): bool
    {
        return (is_int($amount) || is_float($amount)) && $amount >= 0 && (!is_float($amount) || is_finite($amount));
    }

    #[Route('/products/{productId}/services/{serviceCode}', name: 'product_services_show', requirements: ['productId' => '\\d+'], methods: ['GET'])]
    public function show(
        int $productId,
        string $serviceCode,
        Request $request,
        EntityManagerInterface $entityManager,
    ): JsonResponse {
        return $this->showForResource('product', $productId, $serviceCode, $request, $entityManager);
    }

    #[Route('/resources/{resourceType}/{resourceId}/services/{serviceCode}', name: 'resource_services_show', requirements: ['resourceType' => 'taxon|catalog_promotion', 'resourceId' => '\\d+'], methods: ['GET'])]
    public function resourceShow(
        string $resourceType,
        int $resourceId,
        string $serviceCode,
        Request $request,
        EntityManagerInterface $entityManager,
    ): JsonResponse {
        return $this->showForResource($resourceType, $resourceId, $serviceCode, $request, $entityManager);
    }

    #[Route('/drafts/{resourceType}/services/{serviceCode}', name: 'resource_draft_services_show', requirements: ['resourceType' => 'product|taxon|catalog_promotion'], methods: ['GET'])]
    public function draftShow(
        string $resourceType,
        string $serviceCode,
        Request $request,
        EntityManagerInterface $entityManager,
    ): JsonResponse {
        return $this->showForResource($resourceType, null, $serviceCode, $request, $entityManager);
    }

    private function showForResource(
        string $resourceType,
        ?int $resourceId,
        string $serviceCode,
        Request $request,
        EntityManagerInterface $entityManager,
    ): JsonResponse {
        $configurations = $this->getResourceConfigurations($resourceType, $resourceId, $entityManager);
        $channelCode = $request->query->getString('channel_code');

        if ($channelCode === '' && count($configurations) === 1) {
            $channelCode = (string) array_key_first($configurations);
        }

        $configuration = $configurations[$channelCode]['configuration'] ?? null;
        if (!$configuration instanceof GutenbrConfig) {
            throw new NotFoundHttpException('The selected channel is not available for this resource.');
        }

        $serviceConfiguration = $configuration->getServices()[$serviceCode] ?? null;
        if (!is_array($serviceConfiguration) || empty($serviceConfiguration['enabled']) || !$this->hasAllowedCategory($resourceType, $serviceConfiguration)) {
            throw new NotFoundHttpException('The selected service is not enabled for this resource.');
        }

        if (!array_key_exists('fields', $serviceConfiguration)) {
            return new JsonResponse(['error' => 'service_fields_missing'], JsonResponse::HTTP_CONFLICT);
        }

        return new JsonResponse([
            'service' => [
                'code' => $serviceCode,
                'name' => is_string($serviceConfiguration['name'] ?? null) && trim($serviceConfiguration['name']) !== ''
                    ? $serviceConfiguration['name']
                    : null,
                'fields' => $serviceConfiguration['fields'],
            ],
            'locale_map' => $configuration->getLocaleMap(),
        ]);
    }

    #[Route('/products/{productId}/services/{serviceCode}/generate', name: 'product_services_generate', requirements: ['productId' => '\\d+'], methods: ['POST'])]
    public function generate(
        int $productId,
        string $serviceCode,
        Request $request,
        EntityManagerInterface $entityManager,
        ApiKeyEncryptor $apiKeyEncryptor,
        GutenbrClientFactoryInterface $clientFactory,
        CsrfTokenManagerInterface $csrfTokenManager,
        AttemptAdmission $attemptAdmission,
    ): JsonResponse {
        return $this->generateForResource('product', $productId, false, $serviceCode, $request, $entityManager, $apiKeyEncryptor, $clientFactory, $csrfTokenManager, $attemptAdmission);
    }

    #[Route('/resources/{resourceType}/{resourceId}/services/{serviceCode}/generate', name: 'resource_services_generate', requirements: ['resourceType' => 'taxon|catalog_promotion', 'resourceId' => '\\d+'], methods: ['POST'])]
    public function resourceGenerate(
        string $resourceType,
        int $resourceId,
        string $serviceCode,
        Request $request,
        EntityManagerInterface $entityManager,
        ApiKeyEncryptor $apiKeyEncryptor,
        GutenbrClientFactoryInterface $clientFactory,
        CsrfTokenManagerInterface $csrfTokenManager,
        AttemptAdmission $attemptAdmission,
    ): JsonResponse {
        return $this->generateForResource($resourceType, $resourceId, false, $serviceCode, $request, $entityManager, $apiKeyEncryptor, $clientFactory, $csrfTokenManager, $attemptAdmission);
    }

    #[Route('/drafts/{resourceType}/services/{serviceCode}/generate', name: 'resource_draft_services_generate', requirements: ['resourceType' => 'product|taxon|catalog_promotion'], methods: ['POST'])]
    public function draftGenerate(
        string $resourceType,
        string $serviceCode,
        Request $request,
        EntityManagerInterface $entityManager,
        ApiKeyEncryptor $apiKeyEncryptor,
        GutenbrClientFactoryInterface $clientFactory,
        CsrfTokenManagerInterface $csrfTokenManager,
        AttemptAdmission $attemptAdmission,
    ): JsonResponse {
        return $this->generateForResource($resourceType, null, true, $serviceCode, $request, $entityManager, $apiKeyEncryptor, $clientFactory, $csrfTokenManager, $attemptAdmission);
    }

    private function generateForResource(
        string $resourceType,
        ?int $resourceId,
        bool $isDraft,
        string $serviceCode,
        Request $request,
        EntityManagerInterface $entityManager,
        ApiKeyEncryptor $apiKeyEncryptor,
        GutenbrClientFactoryInterface $clientFactory,
        CsrfTokenManagerInterface $csrfTokenManager,
        AttemptAdmission $attemptAdmission,
    ): JsonResponse {
        $tokenId = $isDraft
            ? 'gutenbr_generate_draft_' . $resourceType
            : ($resourceType === 'product' ? 'gutenbr_generate' . $resourceId : 'gutenbr_generate' . $resourceType . $resourceId);
        $token = new CsrfToken($tokenId, (string) $request->headers->get('X-CSRF-Token', ''));
        if (!$csrfTokenManager->isTokenValid($token)) {
            return new JsonResponse(['error' => 'csrf_error'], JsonResponse::HTTP_FORBIDDEN);
        }

        try {
            $payload = $request->toArray();
        } catch (\Throwable) {
            return new JsonResponse(['error' => 'invalid_request'], JsonResponse::HTTP_BAD_REQUEST);
        }

        $draftId = $payload['draft_id'] ?? null;
        if ($isDraft && (!is_string($draftId) || !preg_match('/^[a-f0-9]{32}$/', $draftId))) {
            return new JsonResponse(['error' => 'invalid_request'], JsonResponse::HTTP_BAD_REQUEST);
        }

        $channelCode = $payload['channel_code'] ?? null;
        $fields = $payload['fields'] ?? null;
        if (!is_string($channelCode) || $channelCode === '' || !is_array($fields)) {
            return new JsonResponse(['error' => 'invalid_request'], JsonResponse::HTTP_BAD_REQUEST);
        }

        $configuration = $this->getResourceConfigurations($resourceType, $resourceId, $entityManager)[$channelCode]['configuration'] ?? null;
        if (!$configuration instanceof GutenbrConfig) {
            throw new NotFoundHttpException('The selected channel is not available for this resource.');
        }

        $serviceConfiguration = $configuration->getServices()[$serviceCode] ?? null;
        if (!is_array($serviceConfiguration) || empty($serviceConfiguration['enabled']) || !$this->hasAllowedCategory($resourceType, $serviceConfiguration)) {
            throw new NotFoundHttpException('The selected service is not enabled for this resource.');
        }
        if (!array_key_exists('fields', $serviceConfiguration)) {
            return new JsonResponse(['error' => 'service_fields_missing'], JsonResponse::HTTP_CONFLICT);
        }

        $locale = $payload['locale'] ?? '';
        $lang = '';
        foreach ($fields as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), ['lang', 'language'], true)) {
                $lang = $value;

                break;
            }
        }
        if (!is_string($locale) || !is_string($lang)) {
            return new JsonResponse(['error' => 'invalid_request'], JsonResponse::HTTP_BAD_REQUEST);
        }
        $localeMap = $configuration->getLocaleMap();
        if ($locale !== '' && (!isset($localeMap[$locale]) || $localeMap[$locale] !== $lang)) {
            return new JsonResponse(['error' => 'invalid_request'], JsonResponse::HTTP_BAD_REQUEST);
        }
        if ($locale === '' && $lang !== '') {
            $matchingLocales = array_keys($localeMap, $lang, true);
            $locale = count($matchingLocales) === 1 ? (string) $matchingLocales[0] : '';
        }

        try {
            $this->fieldValidator->validate($serviceConfiguration['fields'], $fields);
        } catch (\InvalidArgumentException) {
            return new JsonResponse(['error' => 'generation_invalid_fields'], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $requestKey = $payload['request_key'] ?? null;
        if (!is_string($requestKey) || !preg_match('/\A[a-f0-9]{32}\z/', $requestKey)) {
            return new JsonResponse(['error' => 'invalid_request'], JsonResponse::HTTP_BAD_REQUEST);
        }
        $user = $this->getUser();
        $adminId = $user !== null && method_exists($user, 'getId') ? $user->getId() : null;
        $channel = $configuration->getChannel();
        if (!is_int($adminId) || $channel === null) {
            return new JsonResponse(['error' => 'generation_storage_error'], JsonResponse::HTTP_SERVICE_UNAVAILABLE);
        }
        $attempt = new GutenbrGenerationAttempt($requestKey, $channel, $serviceCode, $resourceType, $resourceId, $isDraft ? $draftId : null, $adminId);
        $admission = $attemptAdmission->reserve($entityManager, $attempt);
        if ($admission !== 'accepted') {
            return match ($admission) {
                'duplicate' => new JsonResponse(['error' => 'generation_duplicate'], JsonResponse::HTTP_CONFLICT),
                'rate_limited' => new JsonResponse(['error' => 'generation_rate_limit'], JsonResponse::HTTP_TOO_MANY_REQUESTS),
                default => new JsonResponse(['error' => 'generation_storage_error'], JsonResponse::HTTP_SERVICE_UNAVAILABLE),
            };
        }

        $generationStartedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        try {
            $client = $clientFactory->createClient($apiKeyEncryptor->decrypt((string) $configuration->getApiKeyEncrypted()));
            $result = $client->generate($serviceCode, $fields, $configuration->getDefaultWriterCode());
        } catch (AuthenticationException) {
            return $this->recordAttemptFailure($entityManager, $attempt, 'authentication', 'generation_authentication_error', JsonResponse::HTTP_BAD_GATEWAY);
        } catch (GutenbrNotFoundException) {
            return $this->recordAttemptFailure($entityManager, $attempt, 'not_found', 'generation_service_error', JsonResponse::HTTP_BAD_GATEWAY);
        } catch (RateLimitException) {
            return $this->recordAttemptFailure($entityManager, $attempt, 'rate_limited', 'generation_rate_limit', JsonResponse::HTTP_TOO_MANY_REQUESTS);
        } catch (GutenbrApiException $exception) {
            $responseBody = $exception->getResponseBody();
            if (!$this->isGenericGenerationFailure($responseBody) &&
                in_array($exception->getStatusCode(), [400, 422], true) &&
                $this->hasStructuredFieldErrors($responseBody)
            ) {
                return $this->recordAttemptFailure($entityManager, $attempt, (string) $exception->getStatusCode(), 'generation_invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
            }

            if (in_array($exception->getStatusCode(), [400, 422, 429], true)) {
                return $this->recordAttemptFailure($entityManager, $attempt, (string) $exception->getStatusCode(), 'generation_api_error', JsonResponse::HTTP_BAD_GATEWAY, ['status' => $exception->getStatusCode()]);
            }

            return new JsonResponse([
                'error' => 'generation_api_error',
                'status' => $exception->getStatusCode(),
            ], JsonResponse::HTTP_BAD_GATEWAY);
        } catch (\Throwable) {
            return new JsonResponse(['error' => 'generation_error'], JsonResponse::HTTP_BAD_GATEWAY);
        }

        try {
            $attempt->markSucceeded($result);
            $entityManager->flush();
        } catch (\Throwable) {
            return new JsonResponse(['result' => $result, 'persistence_error' => true]);
        }

        $generationCompletedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $cost = $this->findGenerationCost($client, $serviceCode, $result, $generationStartedAt, $generationCompletedAt);

        try {
            if ($isDraft) {
                $this->storeDraftGeneration($request, (string) $draftId, $resourceType, $configuration, $locale, $lang, $serviceCode, $fields, $result, $cost, $requestKey);

                return new JsonResponse(['result' => $result]);
            }

            $generation = new GutenbrGeneration(
                $resourceType,
                $resourceId ?? throw new \LogicException('A persisted resource ID is required.'),
                $locale,
                $lang,
                $serviceCode,
                $fields,
                hash('sha256', json_encode($fields, \JSON_THROW_ON_ERROR)),
            );
            $generation->setChannel($configuration->getChannel());
            $generation->setWriterCode($configuration->getDefaultWriterCode());
            $generation->markGenerated($result, $cost);
            $entityManager->persist($generation);
            $attempt->setGeneration($generation);
            $entityManager->flush();
        } catch (\Throwable) {
            return new JsonResponse(['result' => $result, 'persistence_error' => true]);
        }

        return new JsonResponse(['result' => $result]);
    }

    /** @param array<string, mixed> $extra */
    private function recordAttemptFailure(EntityManagerInterface $entityManager, GutenbrGenerationAttempt $attempt, string $safeError, string $error, int $status, array $extra = []): JsonResponse
    {
        $data = ['error' => $error] + $extra;

        try {
            $attempt->markFailed($safeError);
            $entityManager->flush();
        } catch (\Throwable) {
            $data['persistence_error'] = true;
        }

        return new JsonResponse($data, $status);
    }

    /**
     * @param array<array-key, mixed> $fields
     * @param array<array-key, mixed> $result
     */
    private function storeDraftGeneration(
        Request $request,
        string $draftId,
        string $resourceType,
        GutenbrConfig $configuration,
        string $locale,
        string $lang,
        string $serviceCode,
        array $fields,
        array $result,
        ?int $cost,
        string $requestKey,
    ): void {
        if (!$request->hasSession()) {
            throw new \RuntimeException('A session is required to store a draft generation.');
        }

        $channelId = $configuration->getChannel()?->getId();
        if (!is_int($channelId) && !(is_string($channelId) && ctype_digit($channelId))) {
            throw new \RuntimeException('The configured channel has no persistent identifier.');
        }

        $session = $request->getSession();
        $drafts = $session->get('gutenbr.pending_generations', []);
        if (!is_array($drafts)) {
            $drafts = [];
        }

        $drafts[$resourceType][$draftId][] = [
            'request_key' => $requestKey,
            'locale' => $locale,
            'lang' => $lang,
            'service_code' => $serviceCode,
            'service_name' => $configuration->getServices()[$serviceCode]['name'] ?? null,
            'input_payload' => $fields,
            'input_hash' => hash('sha256', json_encode($fields, \JSON_THROW_ON_ERROR)),
            'raw_response' => $result,
            'cost' => $cost,
            'writer_code' => $configuration->getDefaultWriterCode(),
            'channel_id' => (int) $channelId,
            'generated_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM),
        ];
        $session->set('gutenbr.pending_generations', $drafts);
    }

    /**
     * @param array<array-key, mixed> $result
     */
    private function findGenerationCost(
        GutenbrClientInterface $client,
        string $serviceCode,
        array $result,
        DateTimeImmutable $generationStartedAt,
        DateTimeImmutable $generationCompletedAt,
    ): ?int {
        $expectedResponses = $this->extractResponseTexts($result);
        if ($expectedResponses === null || $expectedResponses === []) {
            return null;
        }

        $from = $generationStartedAt->modify('-1 minute');
        $to = $generationCompletedAt->modify('+1 minute');
        $matches = [];
        $total = null;
        $collected = 0;

        try {
            for ($page = 1; $page <= self::MAX_WRITING_HISTORY_PAGES; ++$page) {
                $history = $client->getWritings($from->format('Y-m-d'), $to->format('Y-m-d'), $page);
                $count = $history['count'] ?? null;
                $writings = $history['results'] ?? null;
                if (!is_int($count) || $count < 0 || !is_array($writings)) {
                    return null;
                }

                if ($total !== null && $count !== $total) {
                    return null;
                }
                $total = $count;

                foreach ($writings as $writing) {
                    if (!is_array($writing)) {
                        return null;
                    }
                    $matches[] = $writing;
                }
                $collected += count($writings);

                if ($collected > $total) {
                    return null;
                }
                if ($collected === $total) {
                    break;
                }
                if ($writings === []) {
                    return null;
                }
            }
        } catch (\Throwable) {
            return null;
        }

        if ($collected !== $total) {
            return null;
        }

        $windowStart = $from->getTimestamp();
        $windowEnd = $to->getTimestamp();
        $candidates = [];
        foreach ($matches as $writing) {
            $writingService = $writing['service_code'] ?? $writing['service'] ?? null;
            if (is_array($writingService)) {
                $writingService = $writingService['code'] ?? null;
            }
            if ($writingService !== $serviceCode) {
                continue;
            }

            $responses = $this->extractResponseTexts($writing['responses'] ?? []);
            if ($responses !== $expectedResponses) {
                continue;
            }

            $createdAt = $this->getWritingDate($writing);
            if ($createdAt === null || $createdAt->getTimestamp() < $windowStart || $createdAt->getTimestamp() > $windowEnd) {
                continue;
            }

            $candidates[] = $writing;
        }

        if (count($candidates) !== 1) {
            return null;
        }

        $cost = $candidates[0]['cost'] ?? null;

        return is_int($cost) && $cost >= 0 ? $cost : null;
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return list<string>|null
     */
    private function extractResponseTexts(array $data): ?array
    {
        $items = array_is_list($data) ? $data : [$data];
        $responses = [];
        foreach ($items as $item) {
            $response = is_array($item) ? ($item['result'] ?? $item['text'] ?? null) : $item;
            if (!is_string($response)) {
                return null;
            }
            $responses[] = $response;
        }

        return $responses;
    }

    /**
     * @param array<string, mixed> $writing
     */
    private function getWritingDate(array $writing): ?DateTimeImmutable
    {
        $value = $writing['created_at'] ?? $writing['generated_at'] ?? $writing['date'] ?? null;
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed>|null $responseBody
     */
    private function hasStructuredFieldErrors(?array $responseBody): bool
    {
        if ($responseBody === null || $responseBody === []) {
            return false;
        }

        $fieldErrors = $responseBody['errors'] ?? $responseBody;
        if (!is_array($fieldErrors) || $fieldErrors === []) {
            return false;
        }

        foreach ($fieldErrors as $field => $messages) {
            if (!is_string($field) || in_array($field, ['detail', 'message', 'error', 'errors', 'non_field_errors'], true)) {
                return false;
            }

            if (is_string($messages) && trim($messages) !== '') {
                continue;
            }

            if (!is_array($messages) || $messages === []) {
                return false;
            }

            foreach ($messages as $message) {
                if (!is_string($message) || trim($message) === '') {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed>|null $responseBody
     */
    private function isGenericGenerationFailure(?array $responseBody): bool
    {
        return is_string($responseBody['error'] ?? null) &&
            trim($responseBody['error']) === 'An error occurred during generation.';
    }

    /**
     * @return array<string, array{configuration: GutenbrConfig, channel_data: array{code: string, name: string}}>
     */
    private function getResourceConfigurations(string $resourceType, ?int $resourceId, EntityManagerInterface $entityManager): array
    {
        $resourceChannels = null;
        if ($resourceId !== null) {
            $resourceClass = match ($resourceType) {
                'product' => $this->productClass,
                'taxon' => $this->taxonClass,
                'catalog_promotion' => $this->catalogPromotionClass,
                default => throw new NotFoundHttpException('Unsupported resource type.'),
            };
            $resource = $entityManager->find($resourceClass, $resourceId);
            $expectedInterface = match ($resourceType) {
                'product' => ProductInterface::class,
                'taxon' => TaxonInterface::class,
                'catalog_promotion' => CatalogPromotionInterface::class,
                default => throw new NotFoundHttpException('Unsupported resource type.'),
            };
            if (!$resource instanceof $expectedInterface) {
                throw new NotFoundHttpException(ucfirst(str_replace('_', ' ', $resourceType)) . ' not found.');
            }

            if ($resource instanceof ProductInterface || $resource instanceof CatalogPromotionInterface) {
                $resourceChannels = [];
                foreach ($resource->getChannels() as $channel) {
                    if (!$channel instanceof ChannelInterface || $channel->getCode() === null) {
                        continue;
                    }

                    $resourceChannels[$channel->getCode()] = [
                        'code' => $channel->getCode(),
                        'name' => $channel->getName() ?: $channel->getCode(),
                    ];
                }
                if ($resourceChannels === []) {
                    return [];
                }
            }
        }

        $allConfigurations = $entityManager->getRepository(GutenbrConfig::class)->findBy(['enabled' => true]);
        $configurations = [];
        foreach ($allConfigurations as $configuration) {
            if (!$configuration instanceof GutenbrConfig || trim((string) $configuration->getApiKeyEncrypted()) === '') {
                continue;
            }

            $channel = $configuration->getChannel();
            if ($channel === null || $channel->getCode() === null) {
                continue;
            }
            $channelCode = $channel->getCode();

            if ($resourceChannels !== null && !isset($resourceChannels[$channelCode])) {
                continue;
            }

            $configurations[$channelCode] = [
                'configuration' => $configuration,
                'channel_data' => $resourceChannels[$channelCode] ?? [
                    'code' => $channelCode,
                    'name' => $channel->getName() ?: $channelCode,
                ],
            ];
        }

        return $configurations;
    }

    /**
     * @param array<string, mixed> $serviceConfiguration
     */
    private function hasAllowedCategory(string $resourceType, array $serviceConfiguration): bool
    {
        $category = $serviceConfiguration['category'] ?? null;
        $categories = is_string($category)
            ? [$category]
            : (is_array($category) ? array_filter([
                $category['code'] ?? null,
                $resourceType === 'product' ? null : ($category['name'] ?? null),
            ], 'is_string') : []);
        $allowedCategories = match ($resourceType) {
            'product' => ['product', 'seo'],
            'taxon' => ['content', 'contenu'],
            'catalog_promotion' => ['marketing'],
            default => [],
        };

        foreach ($categories as $categoryName) {
            if (in_array(strtolower(trim($categoryName)), $allowedCategories, true)) {
                return true;
            }
        }

        return false;
    }
}
