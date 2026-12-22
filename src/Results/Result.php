<?php

declare(strict_types=1);

namespace Ordeal\Results;

final class Result
{
    private const STEP_INDENT = '  ';
    private const STEP_NUMBER_WIDTH = 4;
    private const STATE_INDENT = '        ';

    private function __construct(
        public readonly Status $status,
        public readonly ?string $brokenRule,
        public readonly Trace $trace,
        public readonly array $initial,
        public readonly int $explored,
        public readonly ExploredIn $exploredIn,
    ) {
    }

    public static function passed(int $explored, ExploredIn $exploredIn): self
    {
        return new self(Status::Passed, null, Trace::empty(), [], $explored, $exploredIn);
    }

    public static function limitReached(int $explored, ExploredIn $exploredIn): self
    {
        return new self(Status::LimitReached, null, Trace::empty(), [], $explored, $exploredIn);
    }

    /** @param array<string, mixed> $initial */
    public static function failedAtStart(string $rule, array $initial, ExploredIn $exploredIn): self
    {
        return new self(Status::Failed, $rule, Trace::empty(), $initial, 1, $exploredIn);
    }

    public static function failed(
        string $rule,
        Trace $trace,
        array $initial,
        int $explored,
        ExploredIn $exploredIn,
    ): self {
        return new self(Status::Failed, $rule, $trace, $initial, $explored, $exploredIn);
    }

    public function ok(): bool
    {
        return $this->status === Status::Passed;
    }

    public function report(string $title = ''): string
    {
        $heading = $title !== '' ? "== {$title} ==\n" : '';

        return $heading . match ($this->status) {
            Status::Passed => "PASSED: every rule held across all {$this->explored()}{$this->notTried()}.\n",
            Status::LimitReached => "LIMIT REACHED: stopped after {$this->explored()}. "
                . "Shrink the scenario or raise the limit.\n",
            Status::Failed => $this->failureReport(),
        };
    }

    private function failureReport(): string
    {
        $report = "FAILED: rule '{$this->brokenRule}' broken after {$this->explored()}.\n";
        $report .= self::STEP_INDENT . "start\n";
        $report .= self::STATE_INDENT . self::formatState($this->initial) . "\n";
        foreach ($this->trace as $i => $step) {
            $stepNumber = str_pad(($i + 1) . '.', self::STEP_NUMBER_WIDTH);
            $report .= self::STEP_INDENT . $stepNumber . $step->label . "\n";
            $report .= self::STATE_INDENT . self::formatState($step->state) . "\n";
        }
        return $report;
    }

    private function explored(): string
    {
        return "{$this->explored} {$this->exploredIn->value}";
    }

    private function notTried(): string
    {
        return $this->exploredIn === ExploredIn::ListedFlows ? ' (other orders not tried)' : '';
    }

    private static function formatState(array $state): string
    {
        $fields = [];
        foreach ($state as $name => $value) {
            $isPlain = is_scalar($value) || $value === null;
            $fields[] = $name . '=' . ($isPlain ? var_export($value, true) : json_encode($value));
        }
        return implode('  ', $fields);
    }
}
