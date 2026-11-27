<?php

declare(strict_types=1);

namespace SyliusGutenbrPlugin\DependencyInjection\Compiler;

use Sylius\TwigHooks\Hookable\HookableTemplate;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class ReplaceProductTranslationsTemplatePass implements CompilerPassInterface
{
    private const HOOKS = [
        'sylius_twig_hooks.hook.sylius_admin.product.create.content.form.sections.hookable.translations' => [
            '@SyliusAdmin/product/form/sections/translations.html.twig',
            '@SyliusGutenbrPlugin/admin/product/translations.html.twig',
        ],
        'sylius_twig_hooks.hook.sylius_admin.product.update.content.form.sections.hookable.translations' => [
            '@SyliusAdmin/product/form/sections/translations.html.twig',
            '@SyliusGutenbrPlugin/admin/product/translations.html.twig',
        ],
        'sylius_twig_hooks.hook.sylius_admin.taxon.create.content.sections.form.hookable.translations' => [
            '@SyliusAdmin/taxon/sections/form/translations.html.twig',
            '@SyliusGutenbrPlugin/admin/taxon/translations.html.twig',
        ],
        'sylius_twig_hooks.hook.sylius_admin.taxon.update.content.sections.form.hookable.translations' => [
            '@SyliusAdmin/taxon/sections/form/translations.html.twig',
            '@SyliusGutenbrPlugin/admin/taxon/translations.html.twig',
        ],
        'sylius_twig_hooks.hook.sylius_admin.catalog_promotion.create.content.form.sections.hookable.translations' => [
            '@SyliusAdmin/catalog_promotion/form/sections/translations.html.twig',
            '@SyliusGutenbrPlugin/admin/catalog_promotion/translations.html.twig',
        ],
        'sylius_twig_hooks.hook.sylius_admin.catalog_promotion.update.content.form.sections.hookable.translations' => [
            '@SyliusAdmin/catalog_promotion/form/sections/translations.html.twig',
            '@SyliusGutenbrPlugin/admin/catalog_promotion/translations.html.twig',
        ],
    ];

    public function process(ContainerBuilder $container): void
    {
        foreach (self::HOOKS as $serviceId => [$syliusTemplate, $gutenbrTemplate]) {
            if (!$container->hasDefinition($serviceId)) {
                continue;
            }

            $definition = $container->getDefinition($serviceId);
            if ($definition->getClass() !== HookableTemplate::class) {
                continue;
            }

            if ($definition->getArgument(2) === $syliusTemplate) {
                $definition->setArgument(2, $gutenbrTemplate);
            }
        }
    }
}
