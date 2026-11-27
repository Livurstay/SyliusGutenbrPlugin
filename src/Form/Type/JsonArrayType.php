<?php

declare(strict_types=1);

namespace SyliusGutenbrPlugin\Form\Type;

use SyliusGutenbrPlugin\Form\Transformer\JsonArrayTransformer;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class JsonArrayType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->addModelTransformer(new JsonArrayTransformer($options['shape']));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'shape' => 'mapping',
            'required' => false,
            'invalid_message' => 'gutenbr_config.invalid_json',
            'attr' => ['rows' => 6, 'spellcheck' => 'false'],
        ]);
        $resolver->setAllowedValues('shape', ['mapping', 'services']);
    }

    public function getParent(): string
    {
        return TextareaType::class;
    }
}
