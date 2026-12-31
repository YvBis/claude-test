<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Api;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Guards runtime-schema agreement for the frontend-facing codegen contract (10.32).
 *
 * OpenApiSpecTest freezes keys/required fields and the freshness gate proves the
 * committed dump equals a fresh one; neither checks that the declared types
 * match what the API actually returns or accepts.
 */
#[CoversNothing]
final class OpenApiSchemaContractTest extends TestCase
{
    private const ITEM_SLOT_TYPES = ['string', 'number', 'boolean'];

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        $path = \dirname(__DIR__, 3).'/public/api/openapi.json';
        self::assertFileExists($path);

        $decoded = \json_decode((string) \file_get_contents($path), true);
        self::assertIsArray($decoded, 'openapi.json must decode to an array');

        /* @var array<string, mixed> $decoded */
        return $decoded;
    }

    public function testItemResponseSlotValueIsAUnionOfRuntimeTypes(): void
    {
        $value = self::spec()['components']['schemas']['Item']['properties']['slots']['items']['properties']['value'] ?? null;
        self::assertIsArray($value);

        self::assertSame(self::ITEM_SLOT_TYPES, self::oneOfTypes($value));
        self::assertArrayNotHasKey('type', $value, 'value must use oneOf, not a single scalar type');
        self::assertArrayNotHasKey('nullable', $value, 'responses emit filled slots only, value is never null');
    }

    public function testCreateAndPatchSlotValueIsNullableUnion(): void
    {
        $spec = self::spec();

        $create = $spec['paths']['/api/collections/{collectionId}/items']['post']['requestBody']['content']['application/json']['schema']['properties']['slots']['items'] ?? null;
        $patch = $spec['paths']['/api/items/{id}']['patch']['requestBody']['content']['application/json']['schema']['properties']['slots']['items'] ?? null;

        foreach (['create' => $create, 'patch' => $patch] as $name => $slot) {
            self::assertIsArray($slot, $name.' slot schema must be an object');
            self::assertSame(['slot', 'type', 'value'], self::sortedStrings($slot['required'] ?? []), $name.' slot requires type, slot and explicit value (nullable)');
            self::assertIsArray($slot['properties'] ?? null);

            $value = $slot['properties']['value'] ?? null;
            self::assertIsArray($value, $name.' slot value schema must exist');
            self::assertArrayNotHasKey('oneOf', $value, $name.' slot value must not use null-less oneOf');
            self::assertSame(self::ITEM_SLOT_TYPES, self::variantTypes($value), $name.' slot value must allow string/number/boolean');
            foreach ($value['anyOf'] as $variant) {
                self::assertIsArray($variant);
                self::assertTrue($variant['nullable'] ?? false, $name.' slot value variants must be nullable (OAS 3.0 nullability)');
            }
        }
    }

    public function testCollectionResponsesMarkNullableTextFields(): void
    {
        $spec = self::spec();

        $schemas = [
            'GET /api/collections' => $spec['paths']['/api/collections']['get']['responses']['200']['content']['application/json']['schema']['items'] ?? null,
            'GET /api/collections/{id}' => $spec['paths']['/api/collections/{id}']['get']['responses']['200']['content']['application/json']['schema'] ?? null,
            'POST /api/collections' => $spec['paths']['/api/collections']['post']['responses']['201']['content']['application/json']['schema'] ?? null,
            'PATCH /api/collections/{id}' => $spec['paths']['/api/collections/{id}']['patch']['responses']['200']['content']['application/json']['schema'] ?? null,
        ];

        foreach ($schemas as $operation => $schema) {
            self::assertIsArray($schema, $operation.' response schema missing');
            self::assertTrue($schema['properties']['description']['nullable'] ?? false, $operation.' description must be nullable');
            self::assertTrue($schema['properties']['image']['nullable'] ?? false, $operation.' image must be nullable');
            self::assertSame(
                ['books', 'games', 'movies', 'drinks'],
                $schema['properties']['theme']['enum'] ?? null,
                $operation.' theme must carry the canonical enum',
            );
            self::assertSame(
                ['created_at', 'description', 'id', 'image', 'name', 'owner_id', 'theme', 'updated_at'],
                self::sortedStrings($schema['required'] ?? []),
                $operation.' must require every emitted collection field',
            );
        }

        $create = $spec['paths']['/api/collections']['post']['requestBody']['content']['application/json']['schema']['properties'] ?? null;
        self::assertIsArray($create);
        self::assertTrue($create['description']['nullable'] ?? false, 'create request description must be nullable');
        self::assertTrue($create['image']['nullable'] ?? false, 'create request image must be nullable');
    }

    public function testSearchThemeFilterHasCanonicalEnum(): void
    {
        $parameters = self::spec()['paths']['/api/search/collections']['get']['parameters'] ?? [];
        $theme = \array_values(\array_filter(
            $parameters,
            static fn (mixed $parameter): bool => \is_array($parameter) && 'theme' === ($parameter['name'] ?? null),
        ));

        self::assertCount(1, $theme);
        self::assertSame(
            ['books', 'games', 'movies', 'drinks'],
            $theme[0]['schema']['enum'] ?? null,
        );
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return list<string>
     */
    private static function oneOfTypes(array $schema): array
    {
        return self::typesOf($schema['oneOf'] ?? []);
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return list<string>
     */
    private static function variantTypes(array $schema): array
    {
        return self::typesOf($schema['anyOf'] ?? []);
    }

    /**
     * @return list<string>
     */
    private static function typesOf(mixed $variants): array
    {
        self::assertIsArray($variants);
        $types = [];
        foreach ($variants as $variant) {
            self::assertIsArray($variant);
            $types[] = (string) ($variant['type'] ?? '');
        }

        return $types;
    }

    /**
     * @return list<string>
     */
    private static function sortedStrings(mixed $values): array
    {
        self::assertIsArray($values);
        $list = \array_map(\strval(...), $values);
        \sort($list);

        return $list;
    }
}
