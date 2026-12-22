<?php

declare(strict_types=1);

namespace Ordeal\InMemory\Internal;

use LogicException;
use Ordeal\Attributes\Action;
use Ordeal\Attributes\Rule;
use Ordeal\Support\Rules;
use ReflectionMethod;
use ReflectionObject;

/**
 * @internal
 */
final class ScenarioDefinition
{
    /** @param list<ScenarioStep> $steps */
    private function __construct(
        public readonly array $steps,
        public readonly Rules $rules,
        private readonly bool $hasObserveMethod,
    ) {
    }

    public static function of(object $scenario): self
    {
        $methods = (new ReflectionObject($scenario))->getMethods(ReflectionMethod::IS_PUBLIC);
        $steps = self::steps($methods);
        $rules = self::rules($methods);

        $class = get_class($scenario);
        if ($steps === []) {
            throw new LogicException("{$class} has no #[Action] methods.");
        }

        if ($rules === []) {
            throw new LogicException("{$class} has no #[Rule] methods.");
        }

        $hasObserveMethod = method_exists($scenario, 'observe');
        if ($hasObserveMethod && !(new ReflectionMethod($scenario, 'observe'))->isPublic()) {
            throw new LogicException("{$class}::observe() must be public.");
        }

        return new self($steps, new Rules($rules), $hasObserveMethod);
    }

    /**
     * Returns the observed state. A scenario's own observe() can show private fields
     * of a wrapped object.
     */
    public function observe(object $scenario): array
    {
        return $this->hasObserveMethod ? $scenario->observe() : get_object_vars($scenario);
    }

    /** @param list<ReflectionMethod> $methods */
    private static function steps(array $methods): array
    {
        $steps = [];

        foreach ($methods as $method) {
            foreach ($method->getAttributes(Action::class) as $attribute) {
                $arguments = $attribute->newInstance()->args;
                if ($arguments === []) {
                    $steps[] = ScenarioStep::withoutArgument($method->getName());
                }

                foreach ($arguments as $argument) {
                    $steps[] = ScenarioStep::withArgument($method->getName(), $argument);
                }
            }
        }

        return $steps;
    }

    /** @param list<ReflectionMethod> $methods */
    private static function rules(array $methods): array
    {
        $rules = [];

        foreach ($methods as $method) {
            if ($method->getAttributes(Rule::class) !== []) {
                $name = $method->getName();
                $rules[$name] = static fn (object $scenario): mixed => $scenario->$name();
            }
        }

        return $rules;
    }
}
