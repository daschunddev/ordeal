<?php

declare(strict_types=1);

namespace Ordeal\Sequential;

use Ordeal\Contracts\Environment;
use Ordeal\Results\Result;
use Ordeal\Sequential\Internal\ListedFlows;
use Ordeal\Support\Environments;
use Ordeal\Support\Rules;
use Ordeal\Support\Scenario;

/** Runs only the flows it is given, in that order, against a real app. */
final class FlowChecker
{
    /**
     * Runs each flow on a fresh fixture from $prepare. An action that returns false
     * was refused, which fails the check. $rules are checked after every action on
     * what $observe returns, so it must cover everything they depend on.
     *
     * @param list<list<string>> $flows action names, in the order to run them
     * @param callable(): mixed $prepare
     * @param array<string, callable(mixed): mixed> $actions
     * @param callable(mixed): array<string, mixed> $observe
     * @param array<string, callable(array<string, mixed>): bool> $rules
     * @param list<Environment> $using what the actions run on, set up in this order
     */
    public function check(
        array $flows,
        callable $prepare,
        array $actions,
        callable $observe,
        array $rules,
        array $using = [],
    ): Result {
        $scenario = new Scenario(
            $prepare(...),
            $actions,
            new Rules($rules),
            $observe(...),
            new Environments($using),
        );
        $listedFlows = new ListedFlows($scenario, $flows);

        return $scenario->check($listedFlows->run(...));
    }
}
