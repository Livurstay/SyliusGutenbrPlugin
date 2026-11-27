<?php

declare(strict_types=1);

namespace SyliusGutenbrPlugin;

use Sylius\Bundle\CoreBundle\Application\SyliusPluginTrait;
use SyliusGutenbrPlugin\DependencyInjection\Compiler\ReplaceProductTranslationsTemplatePass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;

final class SyliusGutenbrPlugin extends Bundle
{
    use SyliusPluginTrait;

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        $container->addCompilerPass(new ReplaceProductTranslationsTemplatePass());
    }

    public function getPath(): string
    {
        return \dirname(__DIR__);
    }
}
