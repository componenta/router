<?php

declare(strict_types=1);

use Componenta\Config\ConfigFactory;
use Componenta\Config\Environment;
use Componenta\DI\Attribute\CurrentRequest;
use Componenta\DI\CallableExecutorInterface;
use Componenta\DI\ContainerFactory;
use Componenta\DI\Exception\ResolutionException;
use Componenta\Http\Router\Resolver\RouteHandlerMiddleware;
use Componenta\Http\Router\Resolver\RouteHandlerResolver;
use Componenta\Http\Router\RouteHandler;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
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

function routeHandlerMiddlewareExecutor(): CallableExecutorInterface
{
    $config = (new ConfigFactory())->create(new Environment([]));
    $container = (new ContainerFactory())->create($config->config, $config->dependencies);

    return $container->service(CallableExecutorInterface::class);
}

describe('RouteHandlerMiddleware', function () {
    it('passes PSR-15 arguments by position through DI regardless of parameter names', function (): void {
        $resolver = new RouteHandlerResolver(routeHandlerMiddlewareExecutor());
        $endpoint = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $incoming): ResponseInterface
            {
                return $incoming->getAttribute('response');
            }
        };
        $middleware = new class implements MiddlewareInterface {
            public function process(ServerRequestInterface $incoming, RequestHandlerInterface $delegate): ResponseInterface
            {
                return $delegate->handle($incoming);
            }
        };
        $response = new Response(202);
        $request = (new ServerRequest('GET', '/'))->withAttribute('response', $response);

        $handlerRoute = $resolver->resolve(new RouteHandler($endpoint));
        $middlewareRoute = $resolver->resolve(new RouteHandler($middleware));

        expect($handlerRoute->process($request, routeHandlerMiddlewareTerminal()))->toBe($response)
            ->and($middlewareRoute->process($request, $endpoint))->toBe($response);
    });

    it('preserves the HTTP context and only adds positions for the selected PSR-15 method', function (): void {
        $target = new class implements MiddlewareInterface, RequestHandlerInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                return $handler->handle($request);
            }

            public function handle(ServerRequestInterface $request): ResponseInterface { return new Response(); }

            public function show(): ResponseInterface { return new Response(); }
        };
        $executor = new RouteHandlerMiddlewareCountingExecutor(new Response());
        $request = new ServerRequest('GET', '/');
        $next = routeHandlerMiddlewareTerminal();
        $context = [ServerRequestInterface::class => $request, RequestHandlerInterface::class => $next];

        foreach (['PrOcEsS' => [$request, $next], 'HaNdLe' => [$request], 'show' => []] as $method => $positions) {
            (new RouteHandlerMiddleware([$target, $method], $executor))->process($request, $next);
            expect($executor->params)->toBe($positions + $context);
        }
        expect($executor->calls)->toBe(3);
    });

    it('keeps ordinary controller methods named handle and process under the usual DI rules', function (): void {
        $executor = routeHandlerMiddlewareExecutor();
        $controller = new class {
            public function handle(
                RequestHandlerInterface $delegate,
                #[CurrentRequest] ServerRequestInterface $incoming,
            ): ResponseInterface {
                return $delegate->handle($incoming);
            }

            public function process(ServerRequestInterface $incoming): ResponseInterface { return new Response(); }
        };
        $request = new ServerRequest('GET', '/');
        $next = routeHandlerMiddlewareTerminal();
        $withAttribute = new RouteHandlerMiddleware([$controller, 'handle'], $executor);
        $withoutAttribute = new RouteHandlerMiddleware([$controller, 'process'], $executor);

        expect($withAttribute->process($request, $next)->getStatusCode())->toBe(404)
            ->and(fn () => $withoutAttribute->process($request, $next))->toThrow(ResolutionException::class);
    });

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


final class RouteHandlerAutoloadOriginal
{
    public static function show(): ResponseInterface { return new Response(201); }
    public static function other(): ResponseInterface { return new Response(410); }
}

final class RouteHandlerAutoloadReplacement
{
    public static function show(): ResponseInterface { return new Response(202); }
    public static function other(): ResponseInterface { return new Response(403); }
}

it('captures the route before native array validation can run application autoloaders', function (bool $reversed): void {
    $alias = 'RouteHandlerPending_' . bin2hex(random_bytes(6));
    $owner = $alias;
    $method = 'show';
    $loads = 0;
    $route = $reversed ? [1 => &$method, 0 => &$owner] : [&$owner, &$method];
    $loader = static function (string $class) use ($alias, &$owner, &$method, &$loads): void {
        if ($class === $alias) {
            ++$loads;
            class_alias(RouteHandlerAutoloadOriginal::class, $alias);
            $owner = RouteHandlerAutoloadReplacement::class;
            $method = 'other';
        }
    };
    spl_autoload_register($loader);
    try {
        $middleware = new RouteHandlerMiddleware($route, new RouteHandlerMiddlewareCountingExecutor());
        expect($loads)->toBe(1)
            ->and($owner)->toBe(RouteHandlerAutoloadReplacement::class)
            ->and($method)->toBe('other')
            ->and($middleware->process(new ServerRequest('GET', '/'), routeHandlerMiddlewareTerminal())->getStatusCode())->toBe(201);
    } finally {
        spl_autoload_unregister($loader);
    }
})->with([false, true]);

it('rejects malformed and inaccessible array handlers without invoking the executor', function (): void {
    $executor = new RouteHandlerMiddlewareCountingExecutor();
    $owner = new class {
        private function hidden(): ResponseInterface { return new Response(201); }
    };
    foreach ([[], [$owner, 'hidden'], [RouteHandlerAutoloadOriginal::class, 'missing'], [0 => RouteHandlerAutoloadOriginal::class, 2 => 'show']] as $route) {
        expect(fn () => new RouteHandlerMiddleware($route, $executor))->toThrow(TypeError::class);
    }
    expect($executor->calls)->toBe(0);
});

it('does not normalize an application autoload exception into an invalid route', function (): void {
    $alias = 'RouteHandlerFailure_' . bin2hex(random_bytes(6));
    $error = new RuntimeException('autoload failed');
    $loader = static function (string $class) use ($alias, $error): void {
        if ($class === $alias) { throw $error; }
    };
    spl_autoload_register($loader);
    try {
        try {
            new RouteHandlerMiddleware([$alias, 'show'], new RouteHandlerMiddlewareCountingExecutor());
            throw new LogicException('Expected autoload failure.');
        } catch (RuntimeException $caught) {
            expect($caught)->toBe($error);
        }
    } finally {
        spl_autoload_unregister($loader);
    }
});
