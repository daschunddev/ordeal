<?php

declare(strict_types=1);

namespace Ordeal\Results;

use Ordeal\Results\Internal\ResultReport;

final class Result
{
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

    /**
     * One run did not end. The trace holds its steps so far.
     *
     * @param array<string, mixed> $initial
     */
    public static function stepLimitReached(
        Trace $trace,
        array $initial,
        int $explored,
        ExploredIn $exploredIn,
    ): self {
        return new self(Status::LimitReached, null, $trace, $initial, $explored, $exploredIn);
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

        return $heading . (new ResultReport($this))->text();
    }
}
