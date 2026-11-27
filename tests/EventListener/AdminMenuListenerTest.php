<?php

declare(strict_types=1);

namespace Tests\SyliusGutenbrPlugin\EventListener;

use Knp\Menu\MenuFactory;
use PHPUnit\Framework\TestCase;
use Sylius\Bundle\UiBundle\Menu\Event\MenuBuilderEvent;
use SyliusGutenbrPlugin\EventListener\AdminMenuListener;
use Symfony\Contracts\Translation\TranslatorInterface;

final class AdminMenuListenerTest extends TestCase
{
    public function testAddsTheConfigurationLinkToTheAdminMenu(): void
    {
        $factory = new MenuFactory();
        $menu = $factory->createItem('root');
        $menu->addChild('configuration');
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->expects(self::exactly(2))
            ->method('trans')
            ->willReturnMap([
                ['gutenbr_config.menu', [], 'messages', null, 'Configuration Gutenbr'],
                ['gutenbr_generation.menu', [], 'messages', null, 'Générations'],
            ])
        ;

        (new AdminMenuListener($translator))->addGutenbrConfiguration(new MenuBuilderEvent($factory, $menu));

        $configItem = $menu->getChild('configuration')?->getChild('gutenbr_configurations');
        self::assertNotNull($configItem);
        self::assertSame('Configuration Gutenbr', $configItem->getLabel());

        $genItem = $menu->getChild('configuration')?->getChild('gutenbr_generations');
        self::assertNotNull($genItem);
        self::assertSame('Générations', $genItem->getLabel());
    }
}
