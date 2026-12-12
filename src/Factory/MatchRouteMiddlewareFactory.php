<?php

declare(strict_types=1);

namespace Componenta\Http\Router\Factory;

use Componenta\Config\ContainerValue;
use Componenta\Http\Router\Middleware\MatchRouteMiddleware;

final readonly class MatchRouteMiddlewareFactory
{
    public function __invoke(ContainerValue $container): MatchRouteMiddleware
    {
        return MatchRouteMiddleware::createFromContainer($container);
    }
}
