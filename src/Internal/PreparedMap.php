<?php

declare(strict_types=1);

namespace Componenta\Http\Router\Internal;

use Componenta\Http\Router\Contract\SyntaxParserInterface;
use Componenta\Http\Router\Syntax\AngleBracketSyntax;
use Componenta\Http\Router\Syntax\ColonSyntax;
use Componenta\Http\Router\Syntax\CompositeSyntax;
use Componenta\Http\Router\Syntax\CurlySyntax;
use Componenta\Http\Router\Syntax\SquareBracketSyntax;
use ReflectionReference;
use UnitEnum;

/**
 * @internal Consistency check for trusted deployment data.
 *
 * @phpstan-import-type StaticRoutes from RouteMatchIndex
 * @phpstan-import-type DynamicIndex from RouteMatchIndex
 * @phpstan-type RouteData array{
 *     path: string, handler: mixed, methods?: list<string>, middlewares?: list<mixed>, group?: string|null,
 *     record?: array{tokens?: array<string, string>, defaults?: array<string, scalar|null>},
 *     tokens?: array<string, string>, defaults?: array<string, mixed>,
 *     paramNames?: list<string>, optionalParams?: array<string, string|null>, regex?: string
 * }
 * @phpstan-type Payload array{
 *     version: int, fingerprint: string, routeData?: array<array-key, RouteData>,
 *     staticRoutes?: StaticRoutes, dynamicIndex?: DynamicIndex, methodAliases?: array<array-key, string>,
 *     defaultTokens?: array<string, string>, compilerSyntax?: class-string<SyntaxParserInterface>,
 *     generationSyntax?: class-string<SyntaxParserInterface>, explicitGenerationSyntax?: bool
 * }
 */
final class PreparedMap
{
    public const array SYNTAXES = [
        CompositeSyntax::class, CurlySyntax::class, SquareBracketSyntax::class,
        AngleBracketSyntax::class, ColonSyntax::class,
    ];

    private const int FLOATS = 1;
    private const int OPAQUE = 2;
    private const int REFERENCED = 4;

    /**
     * @param array<array-key, mixed> $map
     * @return array{fingerprint: string|null, ...}
     */
    public static function seal(array $map): array
    {
        unset($map['fingerprint']);
        $map['fingerprint'] = self::fingerprint($map);
        return $map;
    }

    /** @param array<array-key, mixed> $map */
    public static function valid(array $map): bool
    {
        $fingerprint = $map['fingerprint'] ?? null;
        if (!is_string($fingerprint)) { return false; }
        unset($map['fingerprint']);
        $expected = self::fingerprint($map);
        return $expected !== null && hash_equals($expected, $fingerprint);
    }

    /** @param array<array-key, mixed> $map */
    public static function fingerprint(array $map): ?string
    {
        $state = self::inspect($map);
        if (($state & self::REFERENCED) !== 0) { return null; }
        if ($state === 0) { return hash('xxh128', serialize($map)); }

        // Serialize only scalar, array and enum data. Float bytes are independent
        // of serialize_precision; opaque runtime handlers retain their identity.
        // Positions and types are stored separately to avoid placeholder collisions.
        $special = [];
        $normalized = self::normalize($map, [], $special) ?? $map;
        return hash('xxh128', serialize([$normalized, $special]));
    }

    /** @param array<array-key, mixed> $map */
    private static function inspect(array $map): int
    {
        $state = 0;
        foreach ($map as $key => $value) {
            if (ReflectionReference::fromArrayElement($map, $key) !== null) { return self::REFERENCED; }
            if (is_array($value)) {
                $nested = self::inspect($value);
                if (($nested & self::REFERENCED) !== 0) { return $nested; }
                $state |= $nested;
            } elseif (is_float($value)) {
                $state |= self::FLOATS;
            } elseif (!is_scalar($value) && $value !== null && !$value instanceof UnitEnum) {
                $state |= self::OPAQUE;
            }
        }
        return $state;
    }

    /**
     * Return null when the subtree needs no normalization, preserving copy-on-write sharing.
     * @param array<array-key, mixed> $map
     * @param list<array-key> $path
     * @param list<array{list<array-key>, string, string, 3?: int}> $special
     * @return array<array-key, mixed>|null
     */
    private static function normalize(array $map, array $path, array &$special): ?array
    {
        $changed = false;
        foreach ($map as $key => $value) {
            if (is_array($value)) {
                $child = self::normalize($value, [...$path, $key], $special);
                if ($child !== null) {
                    $map[$key] = $child;
                    $changed = true;
                }
            } elseif (is_float($value)) {
                $special[] = [[...$path, $key], 'float', is_nan($value) ? 'nan' : pack('E', $value)];
                $map[$key] = null;
                $changed = true;
            } elseif (is_object($value) && !$value instanceof UnitEnum) {
                $special[] = [[...$path, $key], 'object', $value::class, spl_object_id($value)];
                $map[$key] = null;
                $changed = true;
            } elseif (is_resource($value) || gettype($value) === 'resource (closed)') {
                $special[] = [[...$path, $key], 'resource', gettype($value), (int) $value];
                $map[$key] = null;
                $changed = true;
            }
        }
        return $changed ? $map : null;
    }

    private function __construct() {}
}
