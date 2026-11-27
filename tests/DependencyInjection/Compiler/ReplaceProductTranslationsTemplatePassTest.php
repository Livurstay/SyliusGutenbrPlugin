<?php

declare(strict_types=1);

namespace Tests\SyliusGutenbrPlugin\DependencyInjection\Compiler;

use PHPUnit\Framework\TestCase;
use Sylius\TwigHooks\Hookable\DisabledHookable;
use Sylius\TwigHooks\Hookable\HookableTemplate;
use SyliusGutenbrPlugin\DependencyInjection\Compiler\ReplaceProductTranslationsTemplatePass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class ReplaceProductTranslationsTemplatePassTest extends TestCase
{
    private const UPDATE_HOOK_SERVICE_ID = 'sylius_twig_hooks.hook.sylius_admin.product.update.content.form.sections.hookable.translations';

    private const CREATE_HOOK_SERVICE_ID = 'sylius_twig_hooks.hook.sylius_admin.product.create.content.form.sections.hookable.translations';

    private const SYLIUS_TEMPLATE = '@SyliusAdmin/product/form/sections/translations.html.twig';

    private const GUTENBR_TEMPLATE = '@SyliusGutenbrPlugin/admin/product/translations.html.twig';

    public function testReplacesDefaultEditHookAndPreservesItsOtherArguments(): void
    {
        $container = new ContainerBuilder();
        $arguments = [
            'sylius_admin.product.update.content.form.sections',
            'translations',
            self::SYLIUS_TEMPLATE,
            ['resource' => '@=_context.resource'],
            ['active' => true],
            400,
            null,
        ];
        $container->register(self::UPDATE_HOOK_SERVICE_ID, HookableTemplate::class)->setArguments($arguments);

        (new ReplaceProductTranslationsTemplatePass())->process($container);

        $arguments[2] = self::GUTENBR_TEMPLATE;
        self::assertSame($arguments, $container->getDefinition(self::UPDATE_HOOK_SERVICE_ID)->getArguments());
    }

    public function testPreservesCustomEditTemplate(): void
    {
        $container = new ContainerBuilder();
        $container->register(self::UPDATE_HOOK_SERVICE_ID, HookableTemplate::class)->setArguments([
            'sylius_admin.product.update.content.form.sections',
            'translations',
            '@App/admin/product/translations.html.twig',
        ]);

        (new ReplaceProductTranslationsTemplatePass())->process($container);

        self::assertSame(
            '@App/admin/product/translations.html.twig',
            $container->getDefinition(self::UPDATE_HOOK_SERVICE_ID)->getArgument(2),
        );
    }

    public function testPreservesDisabledHook(): void
    {
        $container = new ContainerBuilder();
        $container->register(self::UPDATE_HOOK_SERVICE_ID, DisabledHookable::class)->setArguments([
            'sylius_admin.product.update.content.form.sections',
            'translations',
            [],
            [],
            null,
        ]);

        (new ReplaceProductTranslationsTemplatePass())->process($container);

        self::assertSame(DisabledHookable::class, $container->getDefinition(self::UPDATE_HOOK_SERVICE_ID)->getClass());
    }

    public function testReplacesProductCreationHook(): void
    {
        $container = new ContainerBuilder();
        $container->register(self::CREATE_HOOK_SERVICE_ID, HookableTemplate::class)->setArguments([
            'sylius_admin.product.create.content.form.sections',
            'translations',
            self::SYLIUS_TEMPLATE,
        ]);

        (new ReplaceProductTranslationsTemplatePass())->process($container);

        self::assertSame(self::GUTENBR_TEMPLATE, $container->getDefinition(self::CREATE_HOOK_SERVICE_ID)->getArgument(2));
    }

    public function testReplacesAllDefaultTranslationHooksAndPreservesTheirArguments(): void
    {
        $hooks = [
            [
                'sylius_twig_hooks.hook.sylius_admin.product.create.content.form.sections.hookable.translations',
                '@SyliusAdmin/product/form/sections/translations.html.twig',
                '@SyliusGutenbrPlugin/admin/product/translations.html.twig',
            ],
            [
                self::UPDATE_HOOK_SERVICE_ID,
                self::SYLIUS_TEMPLATE,
                self::GUTENBR_TEMPLATE,
            ],
            [
                'sylius_twig_hooks.hook.sylius_admin.taxon.create.content.sections.form.hookable.translations',
                '@SyliusAdmin/taxon/sections/form/translations.html.twig',
                '@SyliusGutenbrPlugin/admin/taxon/translations.html.twig',
            ],
            [
                'sylius_twig_hooks.hook.sylius_admin.taxon.update.content.sections.form.hookable.translations',
                '@SyliusAdmin/taxon/sections/form/translations.html.twig',
                '@SyliusGutenbrPlugin/admin/taxon/translations.html.twig',
            ],
            [
                'sylius_twig_hooks.hook.sylius_admin.catalog_promotion.create.content.form.sections.hookable.translations',
                '@SyliusAdmin/catalog_promotion/form/sections/translations.html.twig',
                '@SyliusGutenbrPlugin/admin/catalog_promotion/translations.html.twig',
            ],
            [
                'sylius_twig_hooks.hook.sylius_admin.catalog_promotion.update.content.form.sections.hookable.translations',
                '@SyliusAdmin/catalog_promotion/form/sections/translations.html.twig',
                '@SyliusGutenbrPlugin/admin/catalog_promotion/translations.html.twig',
            ],
        ];
        $container = new ContainerBuilder();
        foreach ($hooks as [$serviceId, $syliusTemplate]) {
            $container->register($serviceId, HookableTemplate::class)->setArguments([
                'hook.name',
                'translations',
                $syliusTemplate,
                ['resource' => '@=_context.resource'],
                ['active' => true],
                400,
                null,
            ]);
        }

        (new ReplaceProductTranslationsTemplatePass())->process($container);

        foreach ($hooks as [$serviceId, , $gutenbrTemplate]) {
            self::assertSame($gutenbrTemplate, $container->getDefinition($serviceId)->getArgument(2));
            self::assertSame(['resource' => '@=_context.resource'], $container->getDefinition($serviceId)->getArgument(3));
        }
    }

    public function testDoesNothingWhenTheEditHookIsAbsent(): void
    {
        $container = new ContainerBuilder();

        (new ReplaceProductTranslationsTemplatePass())->process($container);

        self::assertFalse($container->hasDefinition(self::UPDATE_HOOK_SERVICE_ID));
    }
}
