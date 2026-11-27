<?php

declare(strict_types=1);

namespace SyliusGutenbrPlugin\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use Sylius\Component\Locale\Model\LocaleInterface;
use Sylius\Resource\Doctrine\Persistence\RepositoryInterface;
use SyliusGutenbrPlugin\Client\GutenbrClientFactoryInterface;
use SyliusGutenbrPlugin\Client\GutenbrClientInterface;
use SyliusGutenbrPlugin\Entity\GutenbrConfig;
use SyliusGutenbrPlugin\Form\Type\GutenbrConfigType;
use SyliusGutenbrPlugin\Security\ApiKeyEncryptor;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[IsGranted('ROLE_ADMINISTRATION_ACCESS')]
#[Route('/gutenbr-configurations', name: 'gutenbr_config_')]
final class GutenbrConfigController extends AbstractController
{
    /** @param RepositoryInterface<LocaleInterface> $localeRepository */
    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly RepositoryInterface $localeRepository,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(
        EntityManagerInterface $entityManager,
        ApiKeyEncryptor $apiKeyEncryptor,
        GutenbrClientFactoryInterface $clientFactory,
    ): Response {
        /** @var list<GutenbrConfig> $configurations */
        $configurations = $entityManager->getRepository(GutenbrConfig::class)->findBy([], ['id' => 'DESC']);
        $balances = [];

        foreach ($configurations as $configuration) {
            $configId = $configuration->getId();
            if ($configId === null) {
                continue;
            }

            $encryptedKey = $configuration->getApiKeyEncrypted();
            if ($encryptedKey === null || trim($encryptedKey) === '') {
                continue;
            }

            try {
                $apiKey = $apiKeyEncryptor->decrypt($encryptedKey);
                $client = $clientFactory->createClient($apiKey);
                $balances[$configId] = $client->getBalance();
            } catch (\Throwable $exception) {
                $balances[$configId] = ['error' => $exception->getMessage()];
            }
        }

        return $this->render('@SyliusGutenbrPlugin/admin/gutenbr_config/index.html.twig', [
            'configurations' => $configurations,
            'balances' => $balances,
        ]);
    }

    #[Route('/new', name: 'create', methods: ['GET', 'POST'])]
    public function create(Request $request, EntityManagerInterface $entityManager, ApiKeyEncryptor $apiKeyEncryptor): Response
    {
        $configuration = new GutenbrConfig();
        $form = $this->createForm(GutenbrConfigType::class, $configuration);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if ($this->hasDuplicateChannel($configuration, $entityManager)) {
                $form->get('channel')->addError(new FormError($this->translator->trans('gutenbr_config.channel_already_configured')));
            } else {
                $this->encryptSubmittedApiKey($form, $configuration, $apiKeyEncryptor);
                $entityManager->persist($configuration);
                $entityManager->flush();

                $this->addFlash('success', 'gutenbr_config.created');

                return $this->redirectToRoute('sylius_admin_gutenbr_config_index');
            }
        }

        return $this->render('@SyliusGutenbrPlugin/admin/gutenbr_config/form.html.twig', [
            'form' => $form->createView(),
            'page_title' => 'gutenbr_config.create_title',
        ]);
    }

    #[Route('/{id}/edit', name: 'update', methods: ['GET', 'POST'], requirements: ['id' => '\\d+'])]
    public function update(int $id, Request $request, EntityManagerInterface $entityManager, ApiKeyEncryptor $apiKeyEncryptor): Response
    {
        $configuration = $entityManager->find(GutenbrConfig::class, $id);
        if (!$configuration instanceof GutenbrConfig) {
            throw new NotFoundHttpException();
        }

        $form = $this->createForm(GutenbrConfigType::class, $configuration);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if ($this->hasDuplicateChannel($configuration, $entityManager)) {
                $form->get('channel')->addError(new FormError($this->translator->trans('gutenbr_config.channel_already_configured')));
            } else {
                $this->encryptSubmittedApiKey($form, $configuration, $apiKeyEncryptor);
                $entityManager->flush();

                $this->addFlash('success', 'gutenbr_config.updated');

                return $this->redirectToRoute('sylius_admin_gutenbr_config_index');
            }
        }

        return $this->render('@SyliusGutenbrPlugin/admin/gutenbr_config/form.html.twig', [
            'form' => $form->createView(),
            'page_title' => 'gutenbr_config.update_title',
            'config_id' => $configuration->getId(),
            'locales' => $this->getLocaleChoices(),
        ]);
    }

    #[Route('/{id}/languages', name: 'languages', methods: ['GET'], requirements: ['id' => '\\d+'])]
    public function languages(
        int $id,
        EntityManagerInterface $entityManager,
        ApiKeyEncryptor $apiKeyEncryptor,
        GutenbrClientFactoryInterface $clientFactory,
    ): JsonResponse {
        $configuration = $entityManager->find(GutenbrConfig::class, $id);
        if (!$configuration instanceof GutenbrConfig) {
            throw new NotFoundHttpException();
        }

        return $this->loadCatalog(
            $configuration,
            $apiKeyEncryptor,
            $clientFactory,
            static fn (GutenbrClientInterface $client): array => $client->getLanguages(),
            'languages',
        );
    }

    #[Route('/{id}/services', name: 'services', methods: ['GET'], requirements: ['id' => '\\d+'])]
    public function services(
        int $id,
        EntityManagerInterface $entityManager,
        ApiKeyEncryptor $apiKeyEncryptor,
        GutenbrClientFactoryInterface $clientFactory,
    ): JsonResponse {
        $configuration = $entityManager->find(GutenbrConfig::class, $id);
        if (!$configuration instanceof GutenbrConfig) {
            throw new NotFoundHttpException();
        }

        $encryptedKey = $configuration->getApiKeyEncrypted();
        if ($encryptedKey === null || trim($encryptedKey) === '') {
            return new JsonResponse(['error' => 'api_key_missing'], JsonResponse::HTTP_BAD_REQUEST);
        }

        try {
            $client = $clientFactory->createClient($apiKeyEncryptor->decrypt($encryptedKey));
            $catalog = $this->normalizeCatalog($client->getServices(), 'services', false, true);
            if ($catalog === null) {
                throw new \UnexpectedValueException('The Gutenbr services catalog is invalid.');
            }

            $services = [];
            foreach ($catalog as $catalogService) {
                $service = $client->getService($catalogService['code']);
                if (!array_key_exists('fields', $service) || (!is_array($service['fields']) && !is_string($service['fields']) && $service['fields'] !== null)) {
                    throw new \UnexpectedValueException('A Gutenbr service has no valid field definition.');
                }

                $configuredService = $configuration->getServices()[$catalogService['code']] ?? null;
                $serviceName = is_string($service['name'] ?? null) && trim($service['name']) !== ''
                    ? $service['name']
                    : $catalogService['name'];
                $serviceCategory = $this->normalizeCategory($service['category'] ?? null)
                    ?? ($catalogService['category'] ?? null);
                if ($serviceName === null && is_array($configuredService)) {
                    $serviceName = is_string($configuredService['name'] ?? null) && trim($configuredService['name']) !== ''
                        ? $configuredService['name']
                        : null;
                }

                $serviceData = [
                    'code' => $catalogService['code'],
                    'name' => $serviceName,
                ];
                $serviceCost = $service['cost'] ?? null;
                if ($serviceCategory !== null) {
                    $serviceData['category'] = $serviceCategory;
                }
                $serviceData['fields'] = $service['fields'];
                if ($this->isValidCreditAmount($serviceCost)) {
                    $serviceData['cost'] = $serviceCost;
                }
                $services[] = $serviceData;
            }

            return new JsonResponse(['services' => $services]);
        } catch (\Throwable) {
            return new JsonResponse(['error' => 'api_error'], JsonResponse::HTTP_BAD_GATEWAY);
        }
    }

    #[Route('/{id}/delete', name: 'delete', methods: ['POST'], requirements: ['id' => '\\d+'])]
    public function delete(int $id, Request $request, EntityManagerInterface $entityManager): Response
    {
        $configuration = $entityManager->find(GutenbrConfig::class, $id);
        if (!$configuration instanceof GutenbrConfig) {
            throw new NotFoundHttpException();
        }

        if (!$this->isCsrfTokenValid('delete_gutenbr_config' . $id, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }

        $entityManager->remove($configuration);
        $entityManager->flush();
        $this->addFlash('success', 'gutenbr_config.deleted');

        return $this->redirectToRoute('sylius_admin_gutenbr_config_index');
    }

    private function hasDuplicateChannel(GutenbrConfig $configuration, EntityManagerInterface $entityManager): bool
    {
        $existing = $entityManager->getRepository(GutenbrConfig::class)->findOneBy(['channel' => $configuration->getChannel()]);

        return $existing instanceof GutenbrConfig && $existing->getId() !== $configuration->getId();
    }

    private function encryptSubmittedApiKey(FormInterface $form, GutenbrConfig $configuration, ApiKeyEncryptor $apiKeyEncryptor): void
    {
        $apiKey = $form->get('apiKey')->getData();
        if (is_string($apiKey) && trim($apiKey) !== '') {
            $configuration->setApiKeyEncrypted($apiKeyEncryptor->encrypt($apiKey));
        }
    }

    /**
     * @return list<array{code: string, name: string}>
     */
    private function getLocaleChoices(): array
    {
        $locales = [];
        foreach ($this->localeRepository->findAll() as $locale) {
            if (!$locale instanceof LocaleInterface) {
                continue;
            }

            $code = $locale->getCode();
            if (!is_string($code) || trim($code) === '') {
                continue;
            }

            $locales[] = ['code' => $code, 'name' => $locale->getName() ?: $code];
        }

        return $locales;
    }

    /**
     * @param callable(GutenbrClientInterface): array<array-key, mixed> $fetchCatalog
     */
    private function loadCatalog(
        GutenbrConfig $configuration,
        ApiKeyEncryptor $apiKeyEncryptor,
        GutenbrClientFactoryInterface $clientFactory,
        callable $fetchCatalog,
        string $catalogName,
    ): JsonResponse {
        $encryptedKey = $configuration->getApiKeyEncrypted();
        if ($encryptedKey === null || trim($encryptedKey) === '') {
            return new JsonResponse(['error' => 'api_key_missing'], JsonResponse::HTTP_BAD_REQUEST);
        }

        try {
            $client = $clientFactory->createClient($apiKeyEncryptor->decrypt($encryptedKey));
            $catalog = $this->normalizeCatalog($fetchCatalog($client), $catalogName);
            if ($catalog === null) {
                throw new \UnexpectedValueException('The Gutenbr catalog response is invalid.');
            }

            return new JsonResponse([$catalogName => $catalog]);
        } catch (\Throwable) {
            return new JsonResponse(['error' => 'api_error'], JsonResponse::HTTP_BAD_GATEWAY);
        }
    }

    /**
     * @return string|array{code: string, name: string, ...}|null
     */
    private function normalizeCategory(mixed $category): string|array|null
    {
        if (is_string($category) && trim($category) !== '') {
            return $category;
        }

        if (!is_array($category) ||
            array_is_list($category) ||
            !is_string($category['code'] ?? null) ||
            trim($category['code']) === '' ||
            !is_string($category['name'] ?? null) ||
            trim($category['name']) === '') {
            return null;
        }

        return $category;
    }

    private function isValidCreditAmount(mixed $amount): bool
    {
        return (is_int($amount) || is_float($amount)) && $amount >= 0 && (!is_float($amount) || is_finite($amount));
    }

    /**
     * @param array<array-key, mixed> $response
     *
     * @return list<array{code: string, name: string|null, category?: string|array{code: string, name: string, ...}}>|null
     */
    private function normalizeCatalog(array $response, string $catalogName, bool $fallbackNameToCode = true, bool $includeCategory = false): ?array
    {
        $entries = null;
        foreach ([$catalogName, 'results', 'data'] as $key) {
            if (isset($response[$key]) && is_array($response[$key])) {
                $entries = $response[$key];

                break;
            }
        }

        if ($entries === null) {
            if (!array_is_list($response)) {
                return null;
            }

            $entries = $response;
        }

        if (!array_is_list($entries)) {
            return null;
        }

        $catalog = [];
        foreach ($entries as $entry) {
            if (!is_array($entry) || !is_string($entry['code'] ?? null) || trim($entry['code']) === '') {
                continue;
            }

            $catalogService = [
                'code' => $entry['code'],
                'name' => is_string($entry['name'] ?? null) && trim($entry['name']) !== ''
                    ? $entry['name']
                    : ($fallbackNameToCode ? $entry['code'] : null),
            ];
            if ($includeCategory && ($category = $this->normalizeCategory($entry['category'] ?? null)) !== null) {
                $catalogService['category'] = $category;
            }
            $catalog[] = $catalogService;
        }

        if ($entries !== [] && $catalog === []) {
            return null;
        }

        return $catalog;
    }
}
