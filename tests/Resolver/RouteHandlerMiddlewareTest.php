<?php

declare(strict_types=1);

use Componenta\DI\CallableExecutorInterface;
use Componenta\Http\Router\Resolver\RouteHandlerMiddleware;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class RouteHandlerMiddlewareCountingExecutor implements CallableExecutorInterface
{
    public int $calls = 0;

    /** @var array<string|int, mixed> */
    public array $params = [];

    public function __construct(
        private readonly mixed $result = null,
    ) {}

    public function resolve(mixed $callable): callable
    {
        if (is_callable($callable)) {
            return $callable;
        }

        throw new InvalidArgumentException(sprintf('Unsupported callable: %s', get_debug_type($callable)));
    }

    public function call(mixed $callable, array $params = []): mixed
    {
        $this->calls++;
        $this->params = $params;

        if ($this->result !== null) {
            return $this->result;
        }

        return $this->resolve($callable)(...array_values($params));
    }
}

function routeHandlerMiddlewareTerminal(): RequestHandlerInterface
{
    return new readonly class implements RequestHandlerInterface {
        public function handle(ServerRequestInterface $request): ResponseInterface
        {
            return new Response(404);
        }
    };
}

describe('RouteHandlerMiddleware', function () {
    it('delegates route handler invocation to the executor', function () {
        $executor = new RouteHandlerMiddlewareCountingExecutor();
        $middleware = new RouteHandlerMiddleware(
            static fn (ServerRequestInterface $incoming, RequestHandlerInterface $next): ResponseInterface => new Response(201),
            $executor,
        );

        $request = new ServerRequest('GET', '/');
        $terminal = routeHandlerMiddlewareTerminal();
        $response = $middleware->process($request, $terminal);

        expect($response->getStatusCode())->toBe(201)
            ->and($executor->calls)->toBe(1)
            ->and($executor->params)->toBe([
                ServerRequestInterface::class => $request,
                RequestHandlerInterface::class => $terminal,
            ]);
    });

    it('allows a custom executor to own invocation behavior', function () {
        $executor = new RouteHandlerMiddlewareCountingExecutor(new Response(202));
        $middleware = new RouteHandlerMiddleware(
            static fn (): ResponseInterface => throw new RuntimeException('Should not be invoked directly.'),
            $executor,
        );

        $response = $middleware->process(new ServerRequest('GET', '/'), routeHandlerMiddlewareTerminal());

        expect($response->getStatusCode())->toBe(202)
            ->and($executor->calls)->toBe(1);
    });
});


it('keeps the selected callable when caller references to its receiver and method change', function (): void {
    $controller = new class {
        public function show(): ResponseInterface { return new Response(201); }
        public function delete(): ResponseInterface { return new Response(410); }
    };
    $method = 'show';
    $executor = new RouteHandlerMiddlewareCountingExecutor();
    $middleware = new RouteHandlerMiddleware([&$controller, &$method], $executor);
    $request = new ServerRequest('GET', '/');
    $next = routeHandlerMiddlewareTerminal();

    expect($middleware->process($request, $next)->getStatusCode())->toBe(201);
    $method = 'delete';
    expect($middleware->process($request, $next)->getStatusCode())->toBe(201);
    $method = 'show';
    $controller = new class {
        public function show(): ResponseInterface { return new Response(202); }
    };
    expect($middleware->process($request, $next)->getStatusCode())->toBe(201);
    $method = 'missing';
    expect($middleware->process($request, $next)->getStatusCode())->toBe(201)
        ->and($executor->calls)->toBe(4);
});


it('preserves reversed callable keys and receiver identity through shared snapshots', function (): void {
    $controller = new class {
        public function show(): ResponseInterface { return new Response(201); }
        public function other(): ResponseInterface { return new Response(410); }
    };
    $method = 'show';
    $middleware = new RouteHandlerMiddleware([1 => &$method, 0 => &$controller], new RouteHandlerMiddlewareCountingExecutor());
    $method = 'other';
    $controller = new stdClass();

    expect($middleware->process(new ServerRequest('GET', '/'), routeHandlerMiddlewareTerminal())->getStatusCode())->toBe(201);
});
