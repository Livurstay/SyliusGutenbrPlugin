<?php

declare(strict_types=1);

namespace SyliusGutenbrPlugin\Form\Type;

use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotNull;

final class GutenbrConfigType extends AbstractType
{
    public function __construct(private readonly string $channelClass)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('channel', EntityType::class, [
                'class' => $this->channelClass,
                'choice_label' => 'name',
                'label' => 'gutenbr_config.channel',
                'constraints' => [new NotNull()],
            ])
            ->add('apiKey', PasswordType::class, [
                'mapped' => false,
                'required' => false,
                'always_empty' => true,
                'label' => 'gutenbr_config.api_key',
                'help' => 'gutenbr_config.api_key_help',
                'attr' => ['autocomplete' => 'new-password'],
            ])
            ->add('defaultWriterCode', TextType::class, [
                'required' => false,
                'label' => 'gutenbr_config.default_writer_code',
                'constraints' => [new Length(max: 20)],
            ])
            ->add('localeMap', JsonArrayType::class, [
                'shape' => 'mapping',
                'label' => 'gutenbr_config.locale_map',
                'help' => 'gutenbr_config.locale_map_help',
            ])
            ->add('services', JsonArrayType::class, [
                'shape' => 'services',
                'label' => 'gutenbr_config.services',
                'help' => 'gutenbr_config.services_help',
            ])
            ->add('brandSource', JsonArrayType::class, [
                'shape' => 'mapping',
                'label' => 'gutenbr_config.brand_source',
                'help' => 'gutenbr_config.brand_source_help',
            ])
//            ->add('autoApply', CheckboxType::class, [
//                'required' => false,
//                'label' => 'gutenbr_config.auto_apply',
//            ])
            ->add('enabled', CheckboxType::class, [
                'required' => false,
                'label' => 'gutenbr_config.enabled',
            ])
        ;
    }
}
