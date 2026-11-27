<?php

declare(strict_types=1);

namespace SyliusGutenbrPlugin\EventListener;

use Sylius\Bundle\UiBundle\Menu\Event\MenuBuilderEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class AdminMenuListener implements EventSubscriberInterface
{
    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return ['sylius.menu.admin.main' => 'addGutenbrConfiguration'];
    }

    public function addGutenbrConfiguration(MenuBuilderEvent $event): void
    {
        $configuration = $event->getMenu()->getChild('configuration');
        if ($configuration === null) {
            return;
        }

        $configuration
            ->addChild('gutenbr_configurations', ['route' => 'sylius_admin_gutenbr_config_index'])
            ->setLabel($this->translator->trans('gutenbr_config.menu', [], 'messages'))
            ->setLabelAttribute('icon', 'tabler:plug')
        ;

        $configuration
            ->addChild('gutenbr_generations', ['route' => 'sylius_admin_gutenbr_generation_index'])
            ->setLabel($this->translator->trans('gutenbr_generation.menu', [], 'messages'))
            ->setLabelAttribute('icon', 'tabler:sparkles')
        ;
    }
}
