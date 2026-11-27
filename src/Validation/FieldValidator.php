<?php

declare(strict_types=1);

namespace SyliusGutenbrPlugin\Validation;

/**
 * Validates decoded field values against service field definitions; throws InvalidArgumentException on rejection.
 * Definitions may be a JSON string, a list, a name-to-definition map, or {fields: [...]} / {properties: {...}}.
 * A list entry is a name or an object with name, key or code. Missing type means text.
 * Supported types: text, string, textarea, email, url, number, integer, boolean, image, images, file.
 * Supported constraints: required, minLength, maxLength, minimum, maximum and enum, directly on a field.
 * Lengths count UTF-8 characters; image and total limits count decoded image and JSON payload bytes respectively.
 * Image validation requires GD and rejects images exceeding 20 million pixels.
 */
final class FieldValidator
{
    public function __construct(
        private readonly int $maxPayloadBytes = 2_000_000,
        private readonly int $maxImageBytes = 1_000_000,
    ) {
        if ($maxPayloadBytes < 1 || $maxImageBytes < 1) {
            throw new \InvalidArgumentException('Size limits must be positive.');
        }
    }

    /** @param array<array-key, mixed> $values */
    public function validate(mixed $definitions, array $values): void
    {
        try {
            $encoded = json_encode($values, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \InvalidArgumentException('Values must be JSON serializable.', 0, $exception);
        }
        if (strlen($encoded) > $this->maxPayloadBytes) {
            throw new \InvalidArgumentException('Payload size limit exceeded.');
        }

        if (is_string($definitions)) {
            try {
                $definitions = json_decode($definitions, true, 512, \JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                throw new \InvalidArgumentException('Invalid definitions JSON.', 0, $exception);
            }
        }
        if (!is_array($definitions)) {
            throw new \InvalidArgumentException('Invalid field definitions.');
        }
        if (isset($definitions['fields']) || isset($definitions['properties'])) {
            if (count($definitions) !== 1) {
                throw new \InvalidArgumentException('Unknown definition wrapper properties.');
            }
            $key = array_key_first($definitions);
            $definitions = $definitions[$key];
            if (!is_array($definitions) || ($key === 'fields' && !array_is_list($definitions)) || ($key === 'properties' && $definitions !== [] && array_is_list($definitions))) {
                throw new \InvalidArgumentException('Invalid definition wrapper.');
            }
        }

        $fields = [];
        $list = array_is_list($definitions);
        foreach ($definitions as $key => $definition) {
            if ($list && is_string($definition)) {
                $definition = ['name' => $definition];
            }
            if (!$list && is_string($definition)) {
                $definition = ['description' => $definition];
            }
            if (!is_array($definition) || array_is_list($definition) && $definition !== []) {
                throw new \InvalidArgumentException('Invalid field definition.');
            }
            $aliases = array_values(array_intersect(['name', 'key', 'code'], array_keys($definition)));
            if (count($aliases) > 1 || (!$list && $aliases !== [])) {
                throw new \InvalidArgumentException('Ambiguous field name.');
            }
            $name = $list ? ($definition[$aliases[0] ?? 'name'] ?? null) : $key;
            if (!is_string($name) || !preg_match('/\A[A-Za-z_][A-Za-z0-9_-]*\z/D', $name) || isset($fields[$name])) {
                throw new \InvalidArgumentException('Invalid or duplicate field name.');
            }
            $this->validateDefinition($definition);
            if (in_array(strtolower($name), ['image', 'images'], true) && (!in_array($definition['type'] ?? 'text', ['text', 'string', 'image', 'images', 'file'], true) || isset($definition['minLength']) || isset($definition['maxLength']))) {
                throw new \InvalidArgumentException('Incompatible image definition.');
            }
            $fields[$name] = $definition;
        }

        foreach ($values as $name => $value) {
            if (!is_string($name) || !isset($fields[$name])) {
                throw new \InvalidArgumentException('Unknown field.');
            }
        }
        foreach ($fields as $name => $definition) {
            $present = array_key_exists($name, $values);
            if (($definition['required'] ?? false) && (!$present || $values[$name] === null || $values[$name] === '')) {
                throw new \InvalidArgumentException(sprintf('Field "%s" is required.', $name));
            }
            if ($present) {
                $this->validateValue($name, $values[$name], $definition);
            }
        }
    }

    /** @param array<string, mixed> $definition */
    private function validateDefinition(array $definition): void
    {
        $allowed = ['name', 'key', 'code', 'type', 'label', 'title', 'description', 'required', 'minLength', 'maxLength', 'minimum', 'maximum', 'enum'];
        if (array_diff(array_keys($definition), $allowed) !== []) {
            throw new \InvalidArgumentException('Unknown field definition or constraint.');
        }
        foreach (['label', 'title', 'description'] as $key) {
            if (array_key_exists($key, $definition) && !is_string($definition[$key])) {
                throw new \InvalidArgumentException('Invalid field metadata.');
            }
        }
        $type = array_key_exists('type', $definition) ? $definition['type'] : 'text';
        if (!is_string($type) || !in_array($type, ['text', 'string', 'textarea', 'email', 'url', 'number', 'integer', 'boolean', 'image', 'images', 'file'], true)) {
            throw new \InvalidArgumentException('Unsupported field type.');
        }
        if (array_key_exists('required', $definition) && !is_bool($definition['required'])) {
            throw new \InvalidArgumentException('Invalid required constraint.');
        }
        foreach (['minLength', 'maxLength'] as $key) {
            if (array_key_exists($key, $definition) && (!in_array($type, ['text', 'string', 'textarea', 'email', 'url'], true) || !is_int($definition[$key]) || $definition[$key] < 0)) {
                throw new \InvalidArgumentException('Invalid length constraint.');
            }
        }
        foreach (['minimum', 'maximum'] as $key) {
            if (array_key_exists($key, $definition) && (!in_array($type, ['number', 'integer'], true) || (!is_int($definition[$key]) && !is_float($definition[$key])) || !is_finite((float) $definition[$key]))) {
                throw new \InvalidArgumentException('Invalid numeric constraint.');
            }
        }
        if (isset($definition['minLength'], $definition['maxLength']) && $definition['minLength'] > $definition['maxLength'] || isset($definition['minimum'], $definition['maximum']) && $definition['minimum'] > $definition['maximum']) {
            throw new \InvalidArgumentException('Contradictory constraints.');
        }
        if (array_key_exists('enum', $definition) && (!is_array($definition['enum']) || !array_is_list($definition['enum']) || $definition['enum'] === [] || count(array_filter($definition['enum'], static fn ($value) => !is_scalar($value))) > 0)) {
            throw new \InvalidArgumentException('Invalid enum constraint.');
        }
    }

    /** @param array<string, mixed> $definition */
    private function validateValue(string $name, mixed $value, array $definition): void
    {
        $type = $definition['type'] ?? 'text';
        if (in_array(strtolower($name), ['image', 'images'], true)) {
            if (!in_array($type, ['text', 'string', 'image', 'images', 'file'], true) || isset($definition['minLength']) || isset($definition['maxLength'])) {
                throw new \InvalidArgumentException('Incompatible image definition.');
            }
            $type = 'image';
        }
        $valid = match ($type) {
            'number' => (is_int($value) || is_float($value)) && is_finite((float) $value),
            'integer' => is_int($value),
            'boolean' => is_bool($value),
            default => is_string($value) && preg_match('//u', $value) === 1,
        };
        if (!$valid) {
            throw new \InvalidArgumentException(sprintf('Invalid value for "%s".', $name));
        }
        if (isset($definition['enum']) && !in_array($value, $definition['enum'], true)) {
            throw new \InvalidArgumentException('Value is outside the enum.');
        }
        if (in_array($type, ['image', 'images', 'file'], true)) {
            if (!preg_match('~\Adata:(image/(?:png|jpeg|gif|webp));base64,([A-Za-z0-9+/]*={0,2})\z~D', $value, $matches) || strlen($matches[2]) > 4 * (int) ceil($this->maxImageBytes / 3)) {
                throw new \InvalidArgumentException('Invalid image data URL.');
            }
            $image = base64_decode($matches[2], true);
            if ($image === false || base64_encode($image) !== $matches[2] || strlen($image) > $this->maxImageBytes || ($info = @getimagesizefromstring($image)) === false || $info['mime'] !== $matches[1] || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > 20_000_000 || !function_exists('imagecreatefromstring') || @imagecreatefromstring($image) === false) {
                throw new \InvalidArgumentException('Invalid image content or size.');
            }

            return;
        }
        if (($type === 'email' && filter_var($value, \FILTER_VALIDATE_EMAIL) === false) || ($type === 'url' && (filter_var($value, \FILTER_VALIDATE_URL) === false || !in_array(parse_url($value, \PHP_URL_SCHEME), ['http', 'https'], true)))) {
            throw new \InvalidArgumentException('Invalid email or URL.');
        }
        if (is_string($value)) {
            $length = preg_match_all('/./us', $value);
            if ($length < ($definition['minLength'] ?? 0) || $length > ($definition['maxLength'] ?? \PHP_INT_MAX)) {
                throw new \InvalidArgumentException('String length constraint violated.');
            }
        } elseif (in_array($type, ['number', 'integer'], true) && ($value < ($definition['minimum'] ?? -\INF) || $value > ($definition['maximum'] ?? \INF))) {
            throw new \InvalidArgumentException('Numeric constraint violated.');
        }
    }
}
