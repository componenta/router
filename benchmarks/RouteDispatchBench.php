<?php

declare(strict_types=1);

namespace Componenta\Http\Router\Benchmarks;

use ArrayObject;
use Closure;
use Componenta\DI\CallableExecutorInterface;
use Componenta\Http\Middleware\MiddlewareFactory;
use Componenta\Http\Middleware\MiddlewareGroup;
use Componenta\Http\Middleware\Resolver\CompositeResolver;
use Componenta\Http\Router\MatchResult;
use Componenta\Http\Router\Middleware\DispatchRouteMiddleware;
use Componenta\Http\Router\Middleware\MatchRouteMiddleware;
use Componenta\Http\Router\Resolver\RouteHandlerResolver;
use Componenta\Http\Router\RouteRecord;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Groups;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\Revs;
use PhpBench\Attributes\Warmup;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

#[BeforeMethods('setUp')]
#[Iterations(5)]
#[Warmup(2)]
final class RouteDispatchBench
{
    private DispatchRouteMiddleware $middleware;
    private RequestHandlerInterface $terminal;
    private ServerRequestInterface $requestWithoutMatch;
    private ServerRequestInterface $requestWithHandler;
    private ServerRequestInterface $requestWithMiddlewareGroup;

    public function setUp(): void
    {
        $executor = new BenchmarkCallableExecutor();
        $resolver = new CompositeResolver(
            new RouteHandlerResolver($executor),
        );

        $middlewareFactory = new MiddlewareFactory($resolver);
        $this->middleware = new DispatchRouteMiddleware($middlewareFactory);
        $this->requestWithoutMatch = new ServerRequest('GET', '/bench');
        $trace = new ArrayObject();
        $this->configureFixtures(
            new BenchmarkTerminalHandler($trace),
            static function (ServerRequestInterface $request, RequestHandlerInterface $handler) use ($trace): ResponseInterface {
                $trace->append('route');

                return BenchmarkRouteHandler::handle($request, $handler);
            },
            new MiddlewareGroup(new BenchmarkRouteMiddleware($trace, 'first'), new BenchmarkRouteMiddleware($trace, 'second')),
        );
        foreach ([
            [$this->benchDispatchWithoutMatch(...), 404, ['terminal']],
            [$this->benchDispatchRouteHandler(...), 200, ['route']],
            [$this->benchDispatchRouteWithMiddlewareGroup(...), 200, ['first', 'second', 'route']],
        ] as [$dispatch, $status, $expected]) {
            $trace->exchangeArray([]);
            if ($dispatch()->getStatusCode() !== $status || $trace->getArrayCopy() !== $expected) {
                throw new RuntimeException('Unexpected dispatch result or middleware order.');
            }
        }

        $this->configureFixtures(
            new BenchmarkTerminalHandler(),
            BenchmarkRouteHandler::handle(...),
            new MiddlewareGroup(new BenchmarkRouteMiddleware(), new BenchmarkRouteMiddleware()),
        );
    }

    private function configureFixtures(BenchmarkTerminalHandler $terminal, Closure $routeHandler, MiddlewareGroup $group): void
    {
        $this->terminal = $terminal;
        $this->requestWithHandler = $this->requestWithMatch(new RouteRecord(
            'bench.handler',
            '/bench',
            $routeHandler,
        ));
        $this->requestWithMiddlewareGroup = $this->requestWithMatch(new RouteRecord(
            'bench.group',
            '/bench',
            $routeHandler,
            middlewares: $group,
        ));
    }

    #[Revs(10000)]
    #[Groups(['http', 'route-dispatch', 'miss'])]
    public function benchDispatchWithoutMatch(): ResponseInterface
    {
        return $this->middleware->process($this->requestWithoutMatch, $this->terminal);
    }

    #[Revs(5000)]
    #[Groups(['http', 'route-dispatch', 'handler'])]
    public function benchDispatchRouteHandler(): ResponseInterface
    {
        return $this->middleware->process($this->requestWithHandler, $this->terminal);
    }

    #[Revs(5000)]
    #[Groups(['http', 'route-dispatch', 'middleware-group'])]
    public function benchDispatchRouteWithMiddlewareGroup(): ResponseInterface
    {
        return $this->middleware->process($this->requestWithMiddlewareGroup, $this->terminal);
    }

    private function requestWithMatch(RouteRecord $route): ServerRequestInterface
    {
        return $this->requestWithoutMatch->withAttribute(
            MatchRouteMiddleware::ATTRIBUTE_MATCH_RESULT,
            new MatchResult($route->name, $route->handler, $route->middlewares, [], $route),
        );
    }
}

final readonly class BenchmarkRouteHandler
{
    public static function handle(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return new Response(200);
    }
}

final readonly class BenchmarkRouteMiddleware implements MiddlewareInterface
{
    public function __construct(private ?ArrayObject $trace = null, private string $name = '') {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $this->trace?->append($this->name);

        return $handler->handle($request);
    }
}

final readonly class BenchmarkTerminalHandler implements RequestHandlerInterface
{
    public function __construct(private ?ArrayObject $trace = null) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->trace?->append('terminal');

        return new Response(404);
    }
}

final class BenchmarkCallableExecutor implements CallableExecutorInterface
{
    public function resolve(mixed $callable): callable
    {
        if (\is_callable($callable)) {
            return $callable;
        }

        throw new \InvalidArgumentException(sprintf('Unsupported callable: %s', get_debug_type($callable)));
    }

    public function call(mixed $callable, array $params = []): mixed
    {
        return $this->resolve($callable)(
            $params[ServerRequestInterface::class],
            $params[RequestHandlerInterface::class],
        );
    }
}
