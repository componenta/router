<?php

declare(strict_types=1);

namespace Componenta\Http\Router;

use Componenta\Http\Router\Internal\RouteDefinition;

/**
 * Result of route pattern compilation. Owns the top-level metadata slots.
 * Nested default values retain their original PHP value semantics.
 */
final readonly class RouteCompileResult
{
    /** @var array<string, string|null> */
    public array $parameters;
    /** @var array<string, string|null> */
    public array $optionalParameters;
    /** @var array<string, string> */
    public array $tokens;
    /** @var array<string, mixed> */
    public array $defaults;

    /**
     * @param string $regex Compiled regex pattern
     * @param array<string, string|null> $parameters Required parameters: name => pattern|null
     * @param array<string, string|null> $optionalParameters Optional parameters: name => pattern|null
     * @param array<string, string> $tokens Inline tokens from pattern
     * @param array<string, mixed> $defaults Inline defaults from pattern
     */
    public function __construct(
        public string $regex,
        array $parameters = [],
        array $optionalParameters = [],
        array $tokens = [],
        array $defaults = [],
    ) {
        $this->parameters = RouteDefinition::snapshot($parameters);
        $this->optionalParameters = RouteDefinition::snapshot($optionalParameters);
        $this->tokens = RouteDefinition::snapshot($tokens);
        $this->defaults = RouteDefinition::snapshot($defaults);
    }

    public function hasParameters(): bool
    {
        return $this->parameters !== [] || $this->optionalParameters !== [];
    }

    /** @return list<string> */
    public function parameterNames(): array
    {
        $keys = array_keys($this->parameters + $this->optionalParameters);
        // Filter only string keys (valid parameter names)
        return array_values(array_filter($keys, 'is_string'));
    }
}
