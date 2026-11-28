<?php

declare(strict_types=1);

use Componenta\Http\HttpMethod;
use Componenta\Http\Router\HttpMethod as LegacyMethod;

it('uses the shared method value object under the former router class name', function (): void {
    expect(LegacyMethod::get())->toBe(HttpMethod::get())
        ->and(new LegacyMethod('m-Search'))->toBeInstanceOf(HttpMethod::class)
        ->and(HttpMethod::get()->equals('get'))->toBeFalse();

    expect(fn () => LegacyMethod::normalize(' GET'))->toThrow(InvalidArgumentException::class);
});
