<?php

declare(strict_types=1);

namespace Componenta\Http\Router\Internal;

use Componenta\Http\Router\Exception\MethodNotAllowedException;
use Componenta\Http\Router\Exception\RouteNotFoundException;
use Componenta\Http\HttpMethod;

/**
 * @internal Shared lookup algorithm for source and prepared definitions.
 * @phpstan-type StaticRoutes array<array-key, array<string, string>>
 * @phpstan-type DynamicIndex array<array-key, array<string, list<int>>>
 * @phpstan-type IndexData array{staticRoutes: StaticRoutes, dynamicIndex: DynamicIndex, methodAliases: array<array-key, string>}
 */
final readonly class RouteMatchIndex
{
    /** @var array<array-key, int> */
    private array $maxPrefixLengths;

    /**
     * @param StaticRoutes $static
     * @param DynamicIndex $dynamic
     * @param array<int, string> $names
     * @param array<int, string> $regexes
     * @param array<int, true> $protectMark
     */
    public function __construct(
        private array $static,
        private array $dynamic,
        private array $names,
        private array $regexes,
        private array $protectMark,
    ) {
        $this->maxPrefixLengths = array_map(RoutePrefix::maxPrefixLength(...), $dynamic);
    }

    /**
     * @param array<array-key, string|null>|null $matches
     * @param-out array<array-key, string|null> $matches
     */
    public function find(string $uri, string $method, ?array &$matches): string
    {
        HttpMethod::assertValid($method);
        $uri = str_starts_with($uri, '/') ? $uri : '/' . $uri;
        $matches = [];
        if (isset($this->static[$method][$uri])) {
            return $this->static[$method][$uri];
        }
        foreach (RoutePrefix::candidates($this->dynamic[$method] ?? [], $uri, $this->maxPrefixLengths[$method] ?? 0) as $index) {
            if (RouteRegex::match($this->regexes[$index], $uri, $matches, isset($this->protectMark[$index]))) {
                return $this->names[$index];
            }
        }
        $allowed = [];
        foreach ($this->static as $other => $paths) {
            if (isset($paths[$uri])) { $allowed[(string) $other] = true; }
        }
        foreach ($this->dynamic as $other => $buckets) {
            // A static hit already establishes this method's availability.
            // Do not evaluate a lower-priority dynamic expression for it.
            if ((string) $other === $method || isset($allowed[$other])) { continue; }
            foreach (RoutePrefix::candidates($buckets, $uri, $this->maxPrefixLengths[$other]) as $index) {
                if (RouteRegex::match($this->regexes[$index], $uri)) {
                    $allowed[(string) $other] = true;
                    break;
                }
            }
        }
        if ($allowed !== []) {
            $methods = array_map('strval', array_keys($allowed));
            sort($methods, SORT_STRING);
            throw new MethodNotAllowedException($uri, $method, $methods);
        }
        throw new RouteNotFoundException($uri, $method);
    }

    /** @return IndexData */
    public function export(): array
    {
        $aliases = RouteMethodGroups::aliases($this->dynamic);
        return [
            'staticRoutes' => $this->static,
            'dynamicIndex' => array_diff_key($this->dynamic, $aliases),
            'methodAliases' => $aliases,
        ];
    }
}
