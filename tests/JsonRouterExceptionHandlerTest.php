<?php

declare(strict_types=1);

use Componenta\Http\Router\Exception\MethodNotAllowedException;
use Componenta\Http\Router\Exception\RouteNotFoundException;
use Componenta\Http\Router\Exception\RouterException;
use Componenta\Http\Router\Middleware\JsonRouterExceptionHandler;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamInterface;

it('completes the JSON error response on a stream accepting short writes', function (
    RouterException $error,
    int $status,
    string $allow,
    string $expected,
): void {
    $body = '';
    $stream = $this->createStub(StreamInterface::class);
    $stream->method('isWritable')->willReturn(true);
    $stream->method('write')->willReturnCallback(static function (string $bytes) use (&$body): int {
        $chunk = substr($bytes, 0, 6);
        $body .= $chunk;

        return strlen($chunk);
    });
    $factory = $this->createStub(ResponseFactoryInterface::class);
    $factory->method('createResponse')->willReturnCallback(
        static fn (int $code) => (new Psr17Factory())->createResponse($code)->withBody($stream),
    );

    $response = (new JsonRouterExceptionHandler($factory))->handle($error, new ServerRequest('POST', '/items'));

    expect($response->getStatusCode())->toBe($status)
        ->and($response->getHeaderLine('Content-Type'))->toBe('application/json')
        ->and($response->getHeaderLine('Allow'))->toBe($allow)
        ->and($body)->toBe($expected);
})->with([
    'missing route' => [
        new RouteNotFoundException('/items', 'POST'), 404, '',
        '{"error":"Not Found","path":"/items"}',
    ],
    'wrong method' => [
        new MethodNotAllowedException('/items', 'POST', ['GET', 'PUT']), 405, 'GET, PUT',
        '{"error":"Method Not Allowed","method":"POST","allowed":["GET","PUT"]}',
    ],
]);

it('does not return a partial routing error when the stream stops accepting bytes', function (): void {
    $stream = $this->createStub(StreamInterface::class);
    $stream->method('isWritable')->willReturn(true);
    $stream->method('write')->willReturn(3, 0);
    $factory = $this->createStub(ResponseFactoryInterface::class);
    $factory->method('createResponse')->willReturn((new Psr17Factory())->createResponse(404)->withBody($stream));

    (new JsonRouterExceptionHandler($factory))->handle(
        new RouteNotFoundException('/items', 'GET'),
        new ServerRequest('GET', '/items'),
    );
})->throws(RuntimeException::class);
