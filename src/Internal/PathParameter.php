<?php

declare(strict_types=1);

namespace Componenta\Http\Router\Internal;

use InvalidArgumentException;
use Stringable;

/** @internal URI path encoding and complete-pattern round-trip validation. */
final class PathParameter
{
    private const string CONTROL_BYTES = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f\x7f";

    // RFC 3986 pchar, slash separators and the percent-escape introducer.
    private const string PATH_BYTES = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~!$&\'()*+,;=:@/%';
    private const string HEX_BYTES = '0123456789abcdefABCDEF';

    public static function encode(mixed $parameter, string $name): string
    {
        if (!is_scalar($parameter) && !$parameter instanceof Stringable) {
            throw new InvalidArgumentException(sprintf('Invalid path parameter "%s".', $name));
        }

        $value = (string) $parameter;
        if (strcspn($value, self::CONTROL_BYTES) !== strlen($value)
            || str_starts_with($value, '/')
            || str_contains($value, '\\')) {
            throw new InvalidArgumentException(sprintf('Invalid path parameter "%s".', $name));
        }

        $segments = explode('/', $value);
        foreach ($segments as $segment) {
            if ($segment === '.' || $segment === '..') {
                throw new InvalidArgumentException(sprintf('Path parameter "%s" contains a dot segment.', $name));
            }
        }
        // A literal slash is legal only when the complete route expression
        // captures it as part of the supplied multi-segment parameter.
        return implode('/', array_map('rawurlencode', $segments));
    }

    public static function finish(string $path, bool $requireRoot = false): string
    {
        if (str_starts_with($path, '//') || str_contains($path, '?') || str_contains($path, '#')) {
            throw new InvalidArgumentException('Generated route must be a path without authority, query or fragment.');
        }
        if ($requireRoot && $path !== '' && !str_starts_with($path, '/')) {
            throw new InvalidArgumentException('Generated route must retain its leading slash.');
        }
        // The matcher consumes the wire-encoded PSR-7 path. Returning a
        // literal which a URI implementation would encode breaks round trips.
        // Do not rewrite the configured template or double-encode escapes.
        if (strspn($path, self::PATH_BYTES) !== strlen($path)) {
            throw new InvalidArgumentException('Generated route contains a literal character which must be percent-encoded.');
        }
        for ($start = 0; ($offset = strpos($path, '%', $start)) !== false; $start = $offset + 3) {
            if (strspn($path, self::HEX_BYTES, $offset + 1, 2) !== 2) {
                throw new InvalidArgumentException('Generated route contains an invalid percent escape.');
            }
        }
        // A client may normalize literal and percent-encoded dot segments.
        // Validate the assembled path, not just individually encoded parameters.
        if (str_contains($path, '.') || stripos($path, '%2e') !== false) {
            foreach (explode('/', $path) as $segment) {
                $decoded = rawurldecode($segment);
                if ($decoded === '.' || $decoded === '..') {
                    throw new InvalidArgumentException('Generated route contains a dot segment.');
                }
            }
        }
        return $path === '' ? '/' : $path;
    }

    /** @param array<string, string|null> $expected Encoded values; null means omitted. */
    public static function verify(string $path, string $expression, array $expected, string $routeName): string
    {
        if ($expected === []) {
            return $path;
        }

        if ($path === '/') {
            $expression = RouteRegex::withOptionalRoot($expression);
        }
        $regex = RouteRegex::anchored($expression);
        if (str_contains($regex, 'J')) { RouteRegex::assertUniqueParameterCaptures($regex, array_keys($expected)); }
        if (!RouteRegex::match($regex, $path, $matches, array_key_exists('MARK', $expected))) {
            throw new InvalidArgumentException(sprintf('Generated path does not match route "%s".', $routeName));
        }

        foreach ($expected as $name => $value) {
            if (($matches[$name] ?? null) !== $value) {
                throw new InvalidArgumentException(sprintf('Path parameter "%s" is ambiguous for route "%s".', $name, $routeName));
            }
        }
        return $path;
    }

    private function __construct() {}
}
