<?php

declare(strict_types=1);

namespace Componenta\Http\Router\Resolver;

use Componenta\DI\CallableExecutorInterface;
use Componenta\Http\Responder;
use Componenta\Reflection\CallableInspector;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Dispatches a route handler directly via DI-aware callable executor.
 *
 * Does not use the interceptor pipeline - suitable for lightweight routes
 * that don't need attribute-based interceptors.
 */
final readonly class RouteHandlerMiddleware implements MiddlewareInterface
{
    use ResolvesHandlerResult;

    /** @var callable */
    private mixed $handler;

    /** @param callable|array{0: object|class-string, 1: non-empty-string} $handler */
    public function __construct(
        callable|array $handler,
        private CallableExecutorInterface $executor,
        private ?Responder $responder = null,
    ) {
        // Accept arrays separately so PHP cannot autoload and rebind their
        // reference cells before the selected route is captured.
        $this->handler = is_array($handler)
            ? (CallableInspector::tryInspect($handler, deferAbstractDispatch: false)
                ?? throw new \TypeError('Route handler must be a valid PHP callable.'))
            : $handler;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $result = $this->executor->call($this->handler, [
            ServerRequestInterface::class => $request,
            RequestHandlerInterface::class => $handler,
        ]);

        return $this->resolveResult($result, $request, $handler);
    }
}
