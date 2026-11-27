<?php

declare(strict_types=1);

namespace SyliusGutenbrPlugin\Form\Transformer;

use JsonException;
use Symfony\Component\Form\DataTransformerInterface;
use Symfony\Component\Form\Exception\TransformationFailedException;

/** @implements DataTransformerInterface<array<string, mixed>, string> */
final class JsonArrayTransformer implements DataTransformerInterface
{
    public function __construct(private readonly string $shape)
    {
    }

    public function transform(mixed $value): string
    {
        if (!is_array($value)) {
            $value = [];
        }

        try {
            return json_encode((object) $value, \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new TransformationFailedException('The configuration cannot be represented as JSON.', 0, $exception);
        }
    }

    /** @return array<string, mixed> */
    public function reverseTransform(mixed $value): array
    {
        if (!is_string($value)) {
            throw new TransformationFailedException('The configuration must be a JSON object.');
        }

        if (trim($value) === '') {
            return [];
        }

        try {
            $decodedObject = json_decode($value, flags: \JSON_THROW_ON_ERROR);
            $decoded = json_decode($value, true, flags: \JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new TransformationFailedException('Please provide valid JSON.', 0, $exception);
        }

        if (!is_object($decodedObject) || !is_array($decoded)) {
            throw new TransformationFailedException('The configuration must be a JSON object.');
        }

        $this->validateShape($decoded);

        return $decoded;
    }

    /** @param array<string, mixed> $value */
    private function validateShape(array $value): void
    {
        if ($this->shape === 'services') {
            foreach ($value as $service) {
                if (!is_array($service) ||
                    !isset($service['enabled']) ||
                    !is_bool($service['enabled']) ||
                    !array_key_exists('target', $service) ||
                    ($service['target'] !== null && !is_string($service['target']))) {
                    throw new TransformationFailedException('Each service must contain a boolean "enabled" and a string or null "target".');
                }
            }

            return;
        }

        foreach ($value as $mappedValue) {
            if (!is_string($mappedValue)) {
                throw new TransformationFailedException('Each mapping value must be a string.');
            }
        }
    }
}
