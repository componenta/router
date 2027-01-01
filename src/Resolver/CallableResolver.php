<?php

declare(strict_types=1);

namespace Componenta\Http\Router\Resolver;

use Componenta\DI\CallableResolverInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Maps known PSR-15 interfaces to their entry-point methods before resolving.
 *
 * If the handler implements {@see MiddlewareInterface} or {@see RequestHandlerInterface},
 * it is resolved as `[$handler, 'process']` or `[$handler, 'handle']` respectively.
 */
final class CallableResolver
{
    private const array METHODS_MAP = [
        MiddlewareInterface::class => 'process',
        RequestHandlerInterface::class => 'handle',
    ];

    public function __construct(
        private(set) readonly CallableResolverInterface $resolver,
    ) {}

    public function resolve(mixed $callable): callable
    {
        if (is_object($callable) || is_string($callable)) {
            foreach (self::METHODS_MAP as $interface => $method) {
                if (is_subclass_of($callable, $interface)) {
                    return $this->resolver->resolve([$callable, $method]);
                }
            }
        }

        return $this->resolver->resolve($callable);
    }

    /**
     * DI uses the request type key for HTTP attributes. PSR-15 entry points
     * also need explicit arguments, regardless of the parameter names.
     *
     * @return array<int|string, ServerRequestInterface|RequestHandlerInterface>
     */
    public static function arguments(
        callable $callable,
        ServerRequestInterface $request,
        RequestHandlerInterface $next,
    ): array {
        $arguments = [
            ServerRequestInterface::class => $request,
            RequestHandlerInterface::class => $next,
        ];

        if (!is_array($callable)) {
            return $arguments;
        }

        [$target, $method] = $callable;
        if ($target instanceof MiddlewareInterface && strcasecmp($method, 'process') === 0) {
            return [$request, $next] + $arguments;
        }

        if ($target instanceof RequestHandlerInterface && strcasecmp($method, 'handle') === 0) {
            return [$request] + $arguments;
        }

        return $arguments;
    }
}
