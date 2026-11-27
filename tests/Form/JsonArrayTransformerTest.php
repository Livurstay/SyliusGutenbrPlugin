<?php

declare(strict_types=1);

namespace Tests\SyliusGutenbrPlugin\Form;

use PHPUnit\Framework\TestCase;
use SyliusGutenbrPlugin\Form\Transformer\JsonArrayTransformer;
use Symfony\Component\Form\Exception\TransformationFailedException;

final class JsonArrayTransformerTest extends TestCase
{
    public function testTransformsMappingToAndFromJson(): void
    {
        $transformer = new JsonArrayTransformer('mapping');
        $json = $transformer->transform(['fr_FR' => 'FR']);

        self::assertSame(['fr_FR' => 'FR'], $transformer->reverseTransform($json));
    }

    public function testRejectsInvalidJson(): void
    {
        $this->expectException(TransformationFailedException::class);

        (new JsonArrayTransformer('mapping'))->reverseTransform('{invalid');
    }

    public function testRejectsNonObjectJson(): void
    {
        $this->expectException(TransformationFailedException::class);

        (new JsonArrayTransformer('mapping'))->reverseTransform('["FR"]');
    }

    public function testValidatesServiceEntryStructure(): void
    {
        $transformer = new JsonArrayTransformer('services');

        self::assertSame(
            ['DESC01' => ['enabled' => true, 'target' => 'product.description']],
            $transformer->reverseTransform('{"DESC01":{"enabled":true,"target":"product.description"}}'),
        );
    }

    public function testRejectsInvalidServiceEntry(): void
    {
        $this->expectException(TransformationFailedException::class);

        (new JsonArrayTransformer('services'))->reverseTransform('{"DESC01":{"enabled":"yes","target":false}}');
    }
}
