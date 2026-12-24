<?php

declare(strict_types=1);

namespace Componenta\Http\Router;

use Componenta\Http\Middleware\MiddlewareGroup;
use Componenta\Http\Router\Contract\RouteCollectorInterface;
use Componenta\Http\Router\Internal\RouteDefinition;

/**
 * Result of successful route matching
 *
 * Contains essential data for dispatching.
 * Full RouteRecord available via lazy property hook.
 */
final class MatchResult
{
    private ?RouteRecord $_route = null;

    public RouteRecord $route {
        get => $this->_route ??= $this->rr instanceof RouteRecord
            ? $this->rr
            : $this->rr->getRoute($this->name);
    }

    /** @var array<string, mixed> */
    public readonly array $parameters;

    /** @param array<string, mixed> $parameters */
    public function __construct(
        public readonly string $name,
        public readonly RouteHandler $handler,
        public readonly ?MiddlewareGroup $middlewares,
        array $parameters,
        private readonly RouteCollectorInterface|RouteRecord $rr,
    ) {
        $this->parameters = RouteDefinition::snapshot($parameters);
    }
}
