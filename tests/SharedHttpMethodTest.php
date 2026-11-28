<?php

declare(strict_types=1);

use Componenta\Http\HttpMethod;
use Componenta\Http\Router\Cache\RouteCacheGenerator;
use Componenta\Http\Router\CompiledRoutes;
use Componenta\Http\Router\Exception\MethodNotAllowedException;
use Componenta\Http\Router\RouteRecord;
use Componenta\Http\Router\Routes;

it('matches shared HTTP method tokens without a router-local implementation', function (): void {
    expect(class_exists('Componenta\\Http\\Router\\HttpMethod'))->toBeFalse();
    $source = new Routes();
    $source->addRoute(new RouteRecord('upper', '/item', 'Handler', [HttpMethod::GET]));
    $source->addRoute(new RouteRecord('lower', '/item', 'Handler', ['get']));
    $source->addRoute(new RouteRecord('custom', '/item', 'Handler', ['m-Search']));
    $source->addRoute(new RouteRecord('numeric', '/item', 'Handler', ['0']));

    foreach ([$source, CompiledRoutes::fromArray((new RouteCacheGenerator())->compile($source))] as $routes) {
        foreach ([HttpMethod::GET => 'upper', 'get' => 'lower', 'm-Search' => 'custom', '0' => 'numeric'] as $method => $name) {
            expect($routes->match($routes, '/item', (string) $method)->name)->toBe($name);
        }
        expect(fn () => $routes->match($routes, '/item', ' GET'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $routes->match($routes, '/item', 'M-SEARCH'))->toThrow(MethodNotAllowedException::class);
    }
});
