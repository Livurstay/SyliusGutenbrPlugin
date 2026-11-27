<?php

declare(strict_types=1);

namespace Tests\SyliusGutenbrPlugin\Validation;

use PHPUnit\Framework\TestCase;
use SyliusGutenbrPlugin\Validation\FieldValidator;

final class FieldValidatorTest extends TestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWNgYGAAAAAEAAGjChXjAAAAAElFTkSuQmCC';

    public function testSupportedDefinitionsAndConstraints(): void
    {
        $validator = new FieldValidator();
        $validator->validate([], []);
        $validator->validate(['fields' => []], []);
        $validator->validate(['properties' => []], []);
        $validator->validate(['fields' => [['key' => 'name', 'required' => true, 'minLength' => 2, 'maxLength' => 2], ['code' => 'count', 'type' => 'integer', 'minimum' => 0, 'maximum' => 2]]], ['name' => 'éa', 'count' => 2]);
        $validator->validate('{"properties":{"email":{"type":"email"},"url":{"type":"url"},"active":{"type":"boolean"},"choice":{"enum":["a","b"]}}}', ['email' => 'a@example.com', 'url' => 'https://example.com', 'active' => false, 'choice' => 'a']);
        $validator->validate(['name' => 'A description', 'other' => []], ['name' => 'hello']);
        $validator->validate(['picture' => ['type' => 'image'], 'image' => []], ['picture' => 'data:image/png;base64,' . self::PNG, 'image' => 'data:image/png;base64,' . self::PNG]);
        self::assertTrue(true);
    }

    public function testRejectsInvalidInputs(): void
    {
        $png = base64_decode(self::PNG, true);
        self::assertIsString($png);
        $cases = [
            [[], ['unexpected' => 'value']],
            ['{', []],
            [['fields' => ['x'], 'extra' => true], []],
            [['properties' => ['x']], []],
            [['x', 'x'], []],
            [['bad name'], []],
            [[['key' => 'x', 'code' => 'y']], []],
            [['x' => ['type' => null]], []],
            [['x' => ['type' => 'object']], []],
            [['x' => ['pattern' => '.*']], []],
            [['x' => ['required' => 'true']], []],
            [['x' => ['type' => 'number', 'minLength' => 1]], []],
            [['x' => ['minLength' => 3, 'maxLength' => 2]], []],
            [['image' => ['type' => 'boolean']], []],
            [['x'], ['unknown' => 'value']],
            [['x' => ['required' => true]], []],
            [['x' => ['required' => true]], ['x' => '']],
            [['x' => []], ['x' => null]],
            [['x' => ['type' => 'integer']], ['x' => '1']],
            [['x' => ['type' => 'number', 'minimum' => 1]], ['x' => 0]],
            [['x' => ['maxLength' => 1]], ['x' => 'éa']],
            [['x' => ['enum' => ['a']]], ['x' => 'b']],
            [['x' => ['type' => 'email']], ['x' => 'invalid']],
            [['x' => ['type' => 'url']], ['x' => 'ftp://example.com']],
            [['image'], ['image' => 'not an image']],
            [['image'], ['image' => 'data:image/png;base64,' . base64_encode('not an image')]],
            [['image'], ['image' => 'data:image/png;base64,' . base64_encode(substr($png, 0, 40))]],
            [['image'], ['image' => 'data:image/jpeg;base64,' . self::PNG]],
            [['image'], ['image' => 'data:image/svg+xml;base64,' . base64_encode('<svg/>')]],
        ];
        foreach ($cases as [$definitions, $values]) {
            try {
                (new FieldValidator())->validate($definitions, $values);
                self::fail('Expected rejection: ' . json_encode([$definitions, $values]));
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testSizeLimits(): void
    {
        $image = 'data:image/png;base64,' . self::PNG;
        $png = base64_decode(self::PNG, true);
        self::assertIsString($png);
        $bytes = strlen($png);
        (new FieldValidator(strlen(json_encode(['image' => $image], \JSON_THROW_ON_ERROR)), $bytes))->validate(['image'], ['image' => $image]);
        foreach ([new FieldValidator(10, $bytes), new FieldValidator(1000, $bytes - 1)] as $validator) {
            try {
                $validator->validate(['image'], ['image' => $image]);
                self::fail('Expected size rejection.');
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }
}
