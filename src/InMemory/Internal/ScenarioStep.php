<?php

declare(strict_types=1);

namespace Ordeal\InMemory\Internal;

/**
 * @internal
 */
final class ScenarioStep
{
    private function __construct(
        private readonly string $method,
        private readonly array $arguments,
        public readonly string $label,
    ) {
    }

    public static function withoutArgument(string $method): self
    {
        return new self($method, [], "{$method}()");
    }

    public static function withArgument(string $method, mixed $argument): self
    {
        return new self($method, [$argument], $method . '(' . var_export($argument, true) . ')');
    }

    public function applyTo(object $scenario): mixed
    {
        return $scenario->{$this->method}(...$this->arguments);
    }
}
