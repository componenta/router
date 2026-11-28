<?php

declare(strict_types=1);

namespace Componenta\Http\Router;

// Compatibility for the former public router class. No independent implementation.
class_alias(\Componenta\Http\HttpMethod::class, __NAMESPACE__ . '\\HttpMethod');
