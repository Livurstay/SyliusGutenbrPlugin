<?php

declare(strict_types=1);

namespace SyliusGutenbrPlugin\DependencyInjection;

use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;

final class SyliusGutenbrExtension extends Extension implements PrependExtensionInterface
{
    public function load(array $configs, ContainerBuilder $container): void
    {
        $loader = new YamlFileLoader($container, new FileLocator(__DIR__ . '/../../config'));
        $loader->load('services.yaml');
    }

    public function prepend(ContainerBuilder $container): void
    {
        if ($container->hasExtension('framework')) {
            $container->prependExtensionConfig('framework', [
                'translator' => [
                    'paths' => [
                        \dirname(__DIR__, 2) . '/translations',
                        __DIR__ . '/../Resources/translations',
                    ],
                ],
            ]);
        }

        if ($container->hasExtension('twig')) {
            $container->prependExtensionConfig('twig', [
                'paths' => [
                    \dirname(__DIR__, 2) . '/templates' => 'SyliusGutenbrPlugin',
                ],
            ]);
        }

        $container->prependExtensionConfig('doctrine', [
            'orm' => ['mappings' => ['SyliusGutenbrPlugin' => [
                'type' => 'attribute',
                'is_bundle' => false,
                'dir' => __DIR__ . '/../Entity',
                'prefix' => 'SyliusGutenbrPlugin\Entity',
                'alias' => 'SyliusGutenbrPlugin',
            ]]],
        ]);

        $container->prependExtensionConfig('doctrine_migrations', [
            'migrations_paths' => [
                'SyliusGutenbrPlugin\Migrations' => __DIR__ . '/../../migrations',
            ],
        ]);
    }
}
