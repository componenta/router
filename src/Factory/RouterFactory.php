<?php

declare(strict_types=1);

namespace Componenta\Http\Router\Factory;

use Componenta\Config\ContainerValue;
use Componenta\Http\Router\Contract\GeneratorInterface;
use Componenta\Http\Router\Contract\MatcherInterface;
use Componenta\Http\Router\Contract\RouteLocatorInterface;
use Componenta\Http\Router\Router;

final readonly class RouterFactory
{
    public function __invoke(ContainerValue $container): Router
    {
        return new Router(
            routes: $container->service(RouteLocatorInterface::class)->getRoutes(),
            matcher: $container->service(MatcherInterface::class),
            generator: $container->service(GeneratorInterface::class),
        );
    }
}
