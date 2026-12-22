<?php

declare(strict_types=1);

namespace Ordeal\Results\Internal;

use Ordeal\Results\ExploredIn;
use Ordeal\Results\Result;
use Ordeal\Results\Status;
use Ordeal\Results\TraceStep;

/**
 * Writes a result as text.
 *
 * @internal
 */
final class ResultReport
{
    private const STEP_INDENT = '  ';
    private const STEP_NUMBER_WIDTH = 4;
    private const STATE_INDENT = '        ';
    private const STEPS_SHOWN_AT_STEP_LIMIT = 10;

    public function __construct(private readonly Result $result)
    {
    }

    public function text(): string
    {
        return match ($this->result->status) {
            Status::Passed => $this->passed(),
            Status::LimitReached => $this->limitReached(),
            Status::Failed => $this->failed(),
        };
    }

    private function passed(): string
    {
        $notTried = $this->result->exploredIn === ExploredIn::ListedFlows
            ? ' (other orders not tried)'
            : '';

        return "PASSED: every rule held across all {$this->explored()}{$notTried}.\n";
    }

    private function limitReached(): string
    {
        $stepCount = count($this->result->trace);

        if ($stepCount === 0) {
            return "LIMIT REACHED: stopped after {$this->explored()}. "
                . "Shrink the scenario or raise the limit.\n";
        }

        $lastSteps = array_slice(
            $this->result->trace->steps,
            -self::STEPS_SHOWN_AT_STEP_LIMIT,
            preserve_keys: true,
        );

        return "LIMIT REACHED: one run did not end after {$stepCount} steps. Its last steps:\n"
            . self::steps($lastSteps);
    }

    private function failed(): string
    {
        return "FAILED: rule '{$this->result->brokenRule}' broken after {$this->explored()}.\n"
            . self::STEP_INDENT . "start\n"
            . self::state($this->result->initial)
            . self::steps($this->result->trace->steps);
    }

    private function explored(): string
    {
        return "{$this->result->explored} {$this->result->exploredIn->value}";
    }

    /** @param array<int, TraceStep> $steps position in the trace => step */
    private static function steps(array $steps): string
    {
        $lines = '';

        foreach ($steps as $position => $step) {
            $stepNumber = str_pad(($position + 1) . '.', self::STEP_NUMBER_WIDTH);
            $lines .= self::STEP_INDENT . $stepNumber . $step->label . "\n";
            $lines .= self::state($step->state);
        }

        return $lines;
    }

    /** @param array<string, mixed> $state */
    private static function state(array $state): string
    {
        $fields = [];

        foreach ($state as $name => $value) {
            $isPlain = is_scalar($value) || $value === null;
            $fields[] = $name . '=' . ($isPlain ? var_export($value, true) : json_encode($value));
        }

        return self::STATE_INDENT . implode('  ', $fields) . "\n";
    }
}
