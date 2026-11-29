<?php

declare(strict_types=1);

namespace Componenta\Http\Router;

use Componenta\Reflection\CallableInspector;

final readonly class RouteHandler
{
    public mixed $value;

    public function __construct(mixed $value)
    {
        if (is_array($value)) {
            $value = CallableInspector::snapshot($value);
        }
        $this->value = $value;
    }
}
