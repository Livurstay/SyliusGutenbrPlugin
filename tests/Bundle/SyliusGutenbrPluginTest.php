<?php

declare(strict_types=1);

namespace Tests\SyliusGutenbrPlugin\Bundle;

use PHPUnit\Framework\TestCase;
use Sylius\Bundle\AdminBundle\Menu\MenuBuilderInterface;
use Sylius\TestApplication\Kernel;
use Sylius\TwigHooks\Hookable\HookableTemplate;
use SyliusGutenbrPlugin\Client\GutenbrClientFactoryInterface;
use SyliusGutenbrPlugin\Client\GutenbrClientInterface;
use SyliusGutenbrPlugin\DependencyInjection\SyliusGutenbrExtension;
use SyliusGutenbrPlugin\Entity\GutenbrConfig;
use SyliusGutenbrPlugin\Form\Type\GutenbrConfigType;
use SyliusGutenbrPlugin\Security\ApiKeyEncryptor;
use SyliusGutenbrPlugin\SyliusGutenbrPlugin;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final class SyliusGutenbrPluginTest extends TestCase
{
    public function testBundleExposesItsDependencyInjectionExtension(): void
    {
        $bundle = new SyliusGutenbrPlugin();

        self::assertInstanceOf(Extension::class, $bundle->getContainerExtension());
        self::assertInstanceOf(SyliusGutenbrExtension::class, $bundle->getContainerExtension());
    }

    public function testExtensionLoadsServiceConfiguration(): void
    {
        $container = new ContainerBuilder();
        (new SyliusGutenbrExtension())->load([], $container);

        self::assertContains(
            realpath(__DIR__ . '/../../config/services.yaml'),
            array_map('strval', $container->getResources()),
        );
    }

    public function testExtensionPrependsFrameworkTranslatorAndTwigPaths(): void
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new class() extends Extension {
            public function getAlias(): string
            {
                return 'framework';
            }

            public function load(array $configs, ContainerBuilder $container): void
            {
            }
        });
        $container->registerExtension(new class() extends Extension {
            public function getAlias(): string
            {
                return 'twig';
            }

            public function load(array $configs, ContainerBuilder $container): void
            {
            }
        });
        (new SyliusGutenbrExtension())->prepend($container);

        $frameworkConfigs = $container->getExtensionConfig('framework');
        self::assertNotEmpty($frameworkConfigs);
        self::assertArrayHasKey('translator', $frameworkConfigs[0]);
        self::assertContains(
            realpath(__DIR__ . '/../../translations'),
            array_map(static fn (string $path): string => realpath($path) ?: $path, $frameworkConfigs[0]['translator']['paths']),
        );

        $twigConfigs = $container->getExtensionConfig('twig');
        self::assertNotEmpty($twigConfigs);
        self::assertArrayHasKey('paths', $twigConfigs[0]);
    }

    public function testCompiledTranslationHooksUseGutenbrTemplates(): void
    {
        $kernel = new Kernel('test', true);

        try {
            $kernel->boot();
            $container = $kernel->getContainer()->get('test.service_container');
            self::assertInstanceOf(ContainerInterface::class, $container);
            $hooks = [
                'sylius_admin.product.create.content.form.sections.hookable.translations' => '@SyliusGutenbrPlugin/admin/product/translations.html.twig',
                'sylius_admin.product.update.content.form.sections.hookable.translations' => '@SyliusGutenbrPlugin/admin/product/translations.html.twig',
                'sylius_admin.taxon.create.content.sections.form.hookable.translations' => '@SyliusGutenbrPlugin/admin/taxon/translations.html.twig',
                'sylius_admin.taxon.update.content.sections.form.hookable.translations' => '@SyliusGutenbrPlugin/admin/taxon/translations.html.twig',
                'sylius_admin.catalog_promotion.create.content.form.sections.hookable.translations' => '@SyliusGutenbrPlugin/admin/catalog_promotion/translations.html.twig',
                'sylius_admin.catalog_promotion.update.content.form.sections.hookable.translations' => '@SyliusGutenbrPlugin/admin/catalog_promotion/translations.html.twig',
            ];
            foreach ($hooks as $hookName => $template) {
                $hookable = $container->get('sylius_twig_hooks.hook.' . $hookName);
                self::assertInstanceOf(HookableTemplate::class, $hookable);
                self::assertSame($template, $hookable->template);
            }
        } finally {
            $kernel->shutdown();
        }
    }

    public function testProductTranslationsTemplateRendersGutenbrButtonAndModal(): void
    {
        $kernel = new Kernel('test', true);

        try {
            $kernel->boot();
            $container = $kernel->getContainer()->get('test.service_container');
            self::assertInstanceOf(ContainerInterface::class, $container);
            $twig = $container->get('twig');
            self::assertInstanceOf(Environment::class, $twig);
            $requestStack = $container->get('request_stack');
            self::assertInstanceOf(RequestStack::class, $requestStack);
            $request = Request::create('/admin/products/42/update');
            $session = new Session(new MockArraySessionStorage());
            $session->start();
            $request->setSession($session);
            $requestStack->push($request);

            try {
                $html = $twig->render('@SyliusGutenbrPlugin/admin/product/translations.html.twig', [
                    'hookable_metadata' => [
                        'context' => [
                            'form' => ['translations' => []],
                            'resource' => ['id' => 42],
                        ],
                        'prefixes' => [],
                        'configuration' => ['active' => true],
                    ],
                ]);
            } finally {
                $requestStack->pop();
            }

            self::assertStringContainsString('Write with Gutenbr', $html);
            self::assertStringContainsString('data-bs-target="#gutenbr-writing-modal-42"', $html);
            self::assertStringContainsString('id="gutenbr-writing-modal-42"', $html);
            self::assertStringContainsString('data-gutenbr-generate', $html);
            self::assertStringContainsString('data-generation-url-template=', $html);
            self::assertStringContainsString('data-gutenbr-notification-message', $html);
            self::assertStringContainsString('data-gutenbr-dismiss-notification', $html);
            self::assertStringContainsString('Gutenbr Generations', $html);
            self::assertStringContainsString('data-gutenbr-history-list', $html);
            self::assertStringContainsString('data-gutenbr-history-responses', $html);
            self::assertStringContainsString('/gutenbr-generations/product/42', $html);
        } finally {
            $kernel->shutdown();
        }
    }

    public function testTaxonAndCatalogPromotionTemplatesRenderTheirOwnResourceEndpoints(): void
    {
        $kernel = new Kernel('test', true);

        try {
            $kernel->boot();
            $container = $kernel->getContainer()->get('test.service_container');
            self::assertInstanceOf(ContainerInterface::class, $container);
            $twig = $container->get('twig');
            self::assertInstanceOf(Environment::class, $twig);
            $requestStack = $container->get('request_stack');
            self::assertInstanceOf(RequestStack::class, $requestStack);
            $request = Request::create('/admin/taxons/42/update');
            $session = new Session(new MockArraySessionStorage());
            $session->start();
            $request->setSession($session);
            $requestStack->push($request);

            try {
                foreach ([
                    ['taxon', '@SyliusGutenbrPlugin/admin/taxon/translations.html.twig', 'taxon-42'],
                    ['catalog_promotion', '@SyliusGutenbrPlugin/admin/catalog_promotion/translations.html.twig', 'catalog_promotion-42'],
                ] as [$resourceType, $template, $modalKey]) {
                    $html = $twig->render($template, [
                        'hookable_metadata' => [
                            'context' => ['form' => ['translations' => []], 'resource' => ['id' => 42]],
                            'prefixes' => [],
                            'configuration' => [],
                        ],
                    ]);

                    self::assertStringContainsString('Write with Gutenbr', $html);
                    self::assertStringContainsString('Gutenbr Generations', $html);
                    self::assertStringContainsString('id="gutenbr-writing-modal-' . $modalKey . '"', $html);
                    self::assertStringContainsString('/gutenbr/resources/' . $resourceType . '/42/services', $html);
                }
            } finally {
                $requestStack->pop();
            }
        } finally {
            $kernel->shutdown();
        }
    }

    public function testTaxonCreationPreservesGutenbrControlsAndDraftIdDuringLiveUpdates(): void
    {
        $kernel = new Kernel('test', true);
        $draftId = str_repeat('a', 32);

        try {
            $kernel->boot();
            $container = $kernel->getContainer()->get('test.service_container');
            self::assertInstanceOf(ContainerInterface::class, $container);
            $twig = $container->get('twig');
            self::assertInstanceOf(Environment::class, $twig);
            $requestStack = $container->get('request_stack');
            self::assertInstanceOf(RequestStack::class, $requestStack);
            $request = Request::create('/admin/taxons/new', 'POST', ['_gutenbr_draft_id' => $draftId]);
            $session = new Session(new MockArraySessionStorage());
            $session->start();
            $request->setSession($session);
            $requestStack->push($request);

            try {
                $html = $twig->render('@SyliusGutenbrPlugin/admin/taxon/translations.html.twig', [
                    'hookable_metadata' => [
                        'context' => ['form' => ['translations' => []], 'resource' => []],
                        'prefixes' => [],
                        'configuration' => [],
                    ],
                ]);
            } finally {
                $requestStack->pop();
            }

            self::assertStringContainsString('data-bs-target="#gutenbr-writing-modal-taxon-new"', $html);
            self::assertMatchesRegularExpression('/<button[^>]*data-live-ignore/', $html);
            self::assertMatchesRegularExpression('/<div class="dropdown" data-gutenbr-history[^>]*data-live-ignore/', $html);
            self::assertMatchesRegularExpression('/<div class="modal fade" id="gutenbr-writing-modal-taxon-new"[^>]*data-live-ignore/', $html);
            self::assertStringContainsString('name="_gutenbr_draft_id"', $html);
            self::assertStringContainsString('value="' . $draftId . '" data-gutenbr-draft-input data-live-ignore', $html);
            self::assertGreaterThanOrEqual(8, substr_count($html, 'data-live-ignore'));
        } finally {
            $kernel->shutdown();
        }
    }

    public function testSyliusApplicationLoadsPluginAndShopRoutes(): void
    {
        $kernel = new Kernel('test', true);

        try {
            $kernel->boot();

            self::assertArrayHasKey('SyliusCoreBundle', $kernel->getBundles());
            self::assertInstanceOf(SyliusGutenbrPlugin::class, $kernel->getBundle('SyliusGutenbrPlugin'));
            $router = $kernel->getContainer()->get('router');
            self::assertInstanceOf(RouterInterface::class, $router);
            self::assertNotNull($router->getRouteCollection()->get('sylius_shop_homepage'));
            self::assertNotNull($router->getRouteCollection()->get('sylius_admin_gutenbr_config_index'));
            self::assertNotNull($router->getRouteCollection()->get('sylius_admin_gutenbr_config_create'));
            self::assertNotNull($router->getRouteCollection()->get('sylius_admin_gutenbr_config_update'));
            self::assertNotNull($router->getRouteCollection()->get('sylius_admin_gutenbr_config_delete'));
            self::assertNotNull($router->getRouteCollection()->get('sylius_admin_gutenbr_config_languages'));
            self::assertNotNull($router->getRouteCollection()->get('sylius_admin_gutenbr_config_services'));
            self::assertNotNull($router->getRouteCollection()->get('sylius_admin_gutenbr_product_services_index'));
            self::assertNotNull($router->getRouteCollection()->get('sylius_admin_gutenbr_product_services_show'));
            self::assertNotNull($router->getRouteCollection()->get('sylius_admin_gutenbr_product_services_generate'));
            self::assertNotNull($router->getRouteCollection()->get('sylius_admin_gutenbr_resource_services_index'));
            self::assertNotNull($router->getRouteCollection()->get('sylius_admin_gutenbr_resource_draft_services_generate'));
            self::assertNotNull($router->getRouteCollection()->get('sylius_admin_gutenbr_generation_resource_history'));
            self::assertNotNull($router->getRouteCollection()->get('sylius_admin_gutenbr_generation_draft_history'));

            $container = $kernel->getContainer()->get('test.service_container');
            self::assertInstanceOf(\Symfony\Component\DependencyInjection\ContainerInterface::class, $container);
            self::assertTrue($container->has(GutenbrClientInterface::class));
            self::assertTrue($container->has(GutenbrClientFactoryInterface::class));
            self::assertInstanceOf(GutenbrClientInterface::class, $container->get(GutenbrClientInterface::class));
            self::assertInstanceOf(GutenbrClientFactoryInterface::class, $container->get(GutenbrClientFactoryInterface::class));
            self::assertInstanceOf(ApiKeyEncryptor::class, $container->get(ApiKeyEncryptor::class));

            $menuBuilder = $container->get('sylius_admin.menu_builder.main.composite');
            self::assertInstanceOf(MenuBuilderInterface::class, $menuBuilder);

            $twig = $container->get('twig');
            self::assertInstanceOf(Environment::class, $twig);
            $twig->load('@SyliusGutenbrPlugin/admin/gutenbr_config/index.html.twig');
            $twig->load('@SyliusGutenbrPlugin/admin/gutenbr_config/form.html.twig');
            $twig->load('@SyliusGutenbrPlugin/admin/product/translations.html.twig');
            $twig->load('@SyliusGutenbrPlugin/admin/taxon/translations.html.twig');
            $twig->load('@SyliusGutenbrPlugin/admin/catalog_promotion/translations.html.twig');

            $translator = $container->get('translator');
            self::assertInstanceOf(TranslatorInterface::class, $translator);
            self::assertInstanceOf(LocaleAwareInterface::class, $translator);

            $translator->setLocale('fr');
            $frenchMenu = $menuBuilder->createMenu([]);
            $frenchMenuItem = $frenchMenu->getChild('configuration')?->getChild('gutenbr_configurations');
            self::assertNotNull($frenchMenuItem);
            self::assertSame('Configuration Gutenbr', $frenchMenuItem->getLabel());
            self::assertSame('Configurations Gutenbr', $translator->trans('gutenbr_config.title', [], 'messages', 'fr'));
            self::assertSame('Ajouter une locale', $translator->trans('gutenbr_config.add_locale', [], 'messages', 'fr'));
            self::assertSame('Mettre à jour les services Gutenbr', $translator->trans('gutenbr_config.update_services', [], 'messages', 'fr'));
            self::assertSame('Rédiger avec Gutenbr', $translator->trans('gutenbr_writer.button', [], 'messages', 'fr'));
            self::assertSame('Certains services activés n’ont pas de nom. Synchronisez les services du canal et enregistrez, ou renseignez leur propriété name dans le JSON.', $translator->trans('gutenbr_writer.service_name_missing', [], 'messages', 'fr'));
            self::assertSame('Saisissez un objet JSON valide avec la structure attendue.', $translator->trans('gutenbr_config.invalid_json', [], 'validators', 'fr'));
            self::assertSame('La configuration Gutenbr a été créée.', $translator->trans('gutenbr_config.created', [], 'flashes', 'fr'));

            $translator->setLocale('en');
            $englishMenu = $menuBuilder->createMenu([]);
            $englishMenuItem = $englishMenu->getChild('configuration')?->getChild('gutenbr_configurations');
            self::assertNotNull($englishMenuItem);
            self::assertSame('Gutenbr configuration', $englishMenuItem->getLabel());
            self::assertSame('Add a locale', $translator->trans('gutenbr_config.add_locale', [], 'messages', 'en'));
            self::assertSame('Update Gutenbr services', $translator->trans('gutenbr_config.update_services', [], 'messages', 'en'));
            self::assertSame('Write with Gutenbr', $translator->trans('gutenbr_writer.button', [], 'messages', 'en'));
            self::assertSame('Some enabled services have no name. Sync the channel\'s services and save, or fill in their name property in the JSON.', $translator->trans('gutenbr_writer.service_name_missing', [], 'messages', 'en'));
            self::assertSame('The Gutenbr configuration was created.', $translator->trans('gutenbr_config.created', [], 'flashes', 'en'));

            $formFactory = $container->get('form.factory');
            self::assertInstanceOf(FormFactoryInterface::class, $formFactory);
            $form = $formFactory->create(GutenbrConfigType::class, new GutenbrConfig(), ['csrf_protection' => false]);
            $form->submit(['channel' => '', 'localeMap' => '{invalid', 'services' => '{}', 'brandSource' => '{}']);
            self::assertFalse($form->isValid());
            self::assertGreaterThan(0, $form->get('channel')->getErrors()->count());
            self::assertSame('{invalid', $form->get('localeMap')->getViewData());
        } finally {
            $kernel->shutdown();
        }
    }
}
