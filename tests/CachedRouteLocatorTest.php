<?php

declare(strict_types=1);

use Componenta\Http\Router\Cache\RouteCacheGenerator;
use Componenta\Http\Router\Contract\RouteCollectorInterface;
use Componenta\Http\Router\Contract\RouteLocatorInterface;
use Componenta\Http\Router\Internal\PreparedMap;
use Componenta\Http\Router\Locator\CachedRouteLocator;
use Componenta\Http\Router\RouteRecord;
use Componenta\Http\Router\Routes;
use Componenta\Http\Router\CompiledRoutes;

it('rejects a static method and path conflict in both matching and compilation', function (): void {
    $source = new Routes();
    $source->addRoute(new RouteRecord('original', '/items', 'OriginalHandler', ['GET', 'POST']));
    $source->addRoute(RouteRecord::get('replacement', '/items', 'ReplacementHandler'));

    expect(fn () => $source->match($source, '/items', 'GET'))
        ->toThrow(\Componenta\Http\Router\Exception\RouteConflictException::class)
        ->and(fn () => (new RouteCacheGenerator())->compile($source))
        ->toThrow(\Componenta\Http\Router\Exception\RouteConflictException::class);
});

it('accepts a generated empty map without invoking the source', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'route_empty_');
    if ($file === false) { throw new RuntimeException('Cannot create route cache fixture.'); }
    try {
        (new RouteCacheGenerator())->generate(new Routes(), $file);
        $locator = new CachedRouteLocator($file, static fn () => throw new RuntimeException('Source must not be needed.'));
        expect($locator->getRoutes())->toBeInstanceOf(CompiledRoutes::class)->toHaveCount(0);
    } finally {
        unlink($file);
    }
});

it('falls back before exposing invalid derived route metadata', function (string $field, mixed $invalid, bool $global = false): void {
    $source = new Routes();
    $source->addRoute(RouteRecord::get('item', '/items/{id}', 'ItemsHandler'));
    $data = (new RouteCacheGenerator())->compile($source);
    if ($global) {
        $data[$field] = $invalid;
    } else {
        $data['routeData']['item'][$field] = $invalid;
    }
    // Exercise the metadata checks even when the file has a matching fingerprint.
    $data = PreparedMap::seal($data);
    expect(CompiledRoutes::tryFromArray($data))->toBeNull();
    $file = tempnam(sys_get_temp_dir(), 'route_metadata_');

    try {
        file_put_contents($file, '<?php return ' . var_export($data, true) . ';');
        $locator = new CachedRouteLocator($file, static fn () => new class($source) implements RouteLocatorInterface {
            public function __construct(private Routes $routes) {}
            public function getRoutes(array $context = []): RouteCollectorInterface { return $this->routes; }
        });
        foreach (range(1, 2) as $_) {
            $routes = $locator->getRoutes();
            expect($routes->match($routes, '/items/17', 'GET')->parameters)->toBe(['id' => 17])
                ->and($routes->generate($routes, 'item', ['id' => 23]))->toBe('/items/23')
                ->and(fn () => $routes->generate($routes, 'item'))->toThrow(InvalidArgumentException::class)
                ->and(fn () => $routes->generate($routes, 'item', ['id' => 'abc']))->toThrow(InvalidArgumentException::class);
        }
        expect($locator->getRoutes())->toBe($source);
    } finally {
        unlink($file);
    }
})->with([
    'missing compiler value' => ['compilerSyntax', null, true],
    'unsupported generator class' => ['generationSyntax', stdClass::class, true],
    'non-boolean generation switch' => ['explicitGenerationSyntax', 1, true],
    'null route data' => ['routeData', null, true],
    'null global constraints' => ['defaultTokens', null, true],
    'non-list middleware' => ['middlewares', ['named' => 'First']],
    'repeated method' => ['methods', ['GET', 'GET']],
    'null method list' => ['methods', null],
    'invalid group' => ['group', false],
    'null source record' => ['record', null],
    'capture is an array' => ['paramNames', [['id']]],
    'capture is an integer' => ['paramNames', [17]],
    'capture is empty' => ['paramNames', ['']],
    'capture list has named keys' => ['paramNames', ['id' => 'id']],
    'capture occurs twice' => ['paramNames', ['id', 'id']],
    'token is an array' => ['tokens', ['id' => []]],
    'token has an invalid expression' => ['tokens', ['id' => '[']],
    'token has a numeric name' => ['tokens', [0 => '\d+']],
    'default is an array' => ['defaults', ['extra' => []]],
    'default has a numeric name' => ['defaults', [0 => 17]],
    'optional constraint is an array' => ['optionalParams', ['id' => []]],
    'optional name is numeric' => ['optionalParams', [0 => null]],
    'optional constraint has an invalid expression' => ['optionalParams', ['id' => '[']],
    'global token is an array' => ['defaultTokens', ['id' => []], true],
    'global token has an invalid expression' => ['defaultTokens', ['id' => '['], true],
    'global token has a numeric name' => ['defaultTokens', [0 => '\d+'], true],
]);

it('falls back before exposing invalid nested route records', function (string $field, mixed $invalid): void {
    $source = new Routes();
    $source->addRoute(RouteRecord::get('item', '/items/{id}', 'ItemsHandler', tokens: ['id' => '\d+']));
    $data = (new RouteCacheGenerator())->compile($source);
    $data['routeData']['item']['record'][$field] = $invalid;
    $data = PreparedMap::seal($data);
    expect(CompiledRoutes::tryFromArray($data))->toBeNull();
    $file = tempnam(sys_get_temp_dir(), 'route_record_');
    if ($file === false) {
        throw new RuntimeException('Cannot create a route cache fixture.');
    }

    try {
        file_put_contents($file, '<?php return ' . var_export($data, true) . ';');
        $locator = new CachedRouteLocator($file, static fn () => new class($source) implements RouteLocatorInterface {
            public function __construct(private Routes $routes) {}
            public function getRoutes(array $context = []): RouteCollectorInterface { return $this->routes; }
        });

        foreach (range(1, 2) as $_) {
            $routes = $locator->getRoutes();
            expect($routes->getRoute('item')->tokens)->toBe(['id' => '\d+'])
                ->and($routes->getRoute('item')->defaults)->toBe([])
                ->and($routes->match($routes, '/items/17', 'GET')->parameters)->toBe(['id' => 17])
                ->and($routes->generate($routes, 'item', ['id' => 23]))->toBe('/items/23');
        }
    } finally {
        unlink($file);
    }
})->with([
    'null source tokens' => ['tokens', null],
    'null source defaults' => ['defaults', null],
    'token has a non-string value' => ['tokens', ['id' => []]],
    'token has a numeric name' => ['tokens', [0 => '\d+']],
    'token has an invalid expression' => ['tokens', ['id' => '[']],
    'default has a non-scalar value' => ['defaults', ['id' => []]],
    'default has a numeric name' => ['defaults', [0 => 17]],
]);

it('preserves source exceptions after rejecting invalid cached records', function (): void {
    $source = new Routes();
    $source->addRoute(RouteRecord::get('item', '/items/{id}', 'ItemsHandler'));
    $data = (new RouteCacheGenerator())->compile($source);
    $data['routeData']['item']['record']['tokens'] = ['id' => []];
    $data = PreparedMap::seal($data);
    expect(CompiledRoutes::tryFromArray($data))->toBeNull();
    $file = tempnam(sys_get_temp_dir(), 'route_record_');
    if ($file === false) {
        throw new RuntimeException('Cannot create a route cache fixture.');
    }
    $error = new RuntimeException('The route source is unavailable.');

    try {
        file_put_contents($file, '<?php return ' . var_export($data, true) . ';');
        $locator = new CachedRouteLocator($file, static fn () => throw $error);
        try {
            $locator->getRoutes();
            test()->fail('An invalid cache must not hide a source failure.');
        } catch (RuntimeException $caught) {
            expect($caught)->toBe($error);
        }
    } finally {
        unlink($file);
    }
});
