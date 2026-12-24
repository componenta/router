<?php

declare(strict_types=1);

namespace Componenta\Http\Router\Internal;

use Componenta\Http\HttpMethod;
use Componenta\Http\Router\Exception\RoutePatternException;
use Componenta\Reflection\CallableInspector;
use InvalidArgumentException;
use ReflectionReference;

/** @internal Shared validation of route definition slots, independent of object construction. */
final class RouteDefinition
{
    public static function validateName(string $name): void
    {
        if ($name === '' || str_contains($name, "\0")) {
            throw new InvalidArgumentException('Route name must be non-empty and must not contain NUL.');
        }
    }

    public static function normalizePath(string $path): string
    {
        // Interior slashes belong to the path/template, including inline PCRE.
        return '/' . trim($path, '/');
    }

    /**
     * @param array<array-key, mixed> $methods
     * @return non-empty-list<string>
     */
    public static function normalizeMethods(array $methods): array
    {
        if ($methods === []) { throw new InvalidArgumentException('Route must have at least one HTTP method'); }
        $normalized = [];
        foreach ($methods as $method) {
            if (!is_string($method)) { throw new InvalidArgumentException('HTTP method must be a string'); }
            HttpMethod::assertValid($method);
            if (!in_array($method, $normalized, true)) { $normalized[] = $method; }
        }
        return $normalized;
    }

    /**
     * @param array<array-key, mixed> $tokens
     * @param array<array-key, true>|null $checked
     * @param-out ($checked is null ? null : array<array-key, true>) $checked
     * @return array<string, string>
     */
    public static function tokens(array $tokens, ?array &$checked = null): array
    {
        $snapshot = [];
        foreach ($tokens as $name => $pattern) {
            if (!is_string($name) || $name === '') { throw new InvalidArgumentException('Token name must be a non-empty string'); }
            if (!is_string($pattern)) { throw new InvalidArgumentException("Token pattern for '$name' must be a string"); }
            if ($checked === null || !isset($checked[$pattern])) {
                try {
                    RouteRegex::validateFragment($pattern);
                } catch (RoutePatternException $error) {
                    throw new InvalidArgumentException("Invalid regex pattern for token '$name': $pattern", previous: $error);
                }
                if ($checked !== null) { $checked[$pattern] = true; }
            }
            $snapshot[$name] = $pattern;
        }
        return $snapshot;
    }

    /**
     * @param array<array-key, mixed> $defaults
     * @return array<string, scalar|null>
     */
    public static function defaults(array $defaults): array
    {
        $snapshot = [];
        foreach ($defaults as $name => $value) {
            if (!is_string($name) || $name === '') { throw new InvalidArgumentException('Default parameter name must be a non-empty string'); }
            if (!is_scalar($value) && $value !== null) { throw new InvalidArgumentException("Default value for '$name' must be scalar or null"); }
            $snapshot[$name] = $value;
        }
        return $snapshot;
    }

    /**
     * Preserve copy-on-write sharing for ordinary compiler and match results.
     *
     * @template K of array-key
     * @template V
     * @param array<K, V> $values
     * @return array<K, V>
     */
    public static function snapshot(array $values): array
    {
        foreach ($values as $key => $_) {
            if (ReflectionReference::fromArrayElement($values, $key) !== null) {
                return CallableInspector::snapshot($values);
            }
        }
        return $values;
    }

    private function __construct() {}
}
