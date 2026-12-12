<?php

declare(strict_types=1);

namespace Componenta\Http\Router\Factory;

use Componenta\Config\ContainerValue;
use Componenta\DI\CallableExecutorInterface;
use Componenta\Http\Responder;
use Componenta\Http\Router\Resolver\RouteHandlerResolver;

final readonly class RouteHandlerResolverFactory
{
    public function __invoke(ContainerValue $container): RouteHandlerResolver
    {
        $responder = $container->findLazyService(Responder::class);

        return new RouteHandlerResolver(
            executor: $container->service(CallableExecutorInterface::class),
            responder: $responder,
        );
    }
}
