<?php

declare(strict_types=1);

namespace Ordeal\Bridge\Pdo;

use Ordeal\Concurrent\Internal\ActionPauseState;
use Ordeal\Concurrent\Pause;
use Ordeal\Support\SqlPause;
use PDO;
use PDOStatement;
use WeakMap;

/**
 * Replaces PDO, adding a pause point at every query. Outside a check it behaves as
 * plain PDO. Actions share this one connection, so a transaction runs as one step:
 * no other action runs between beginTransaction() and commit() or rollBack().
 */
final class PausingPdo extends PDO
{
    /** @var WeakMap<ActionPauseState, true> actions whose one step this connection started */
    private WeakMap $oneStepStarted;

    public function __construct(
        string $dsn,
        ?string $username = null,
        ?string $password = null,
        ?array $options = null,
    ) {
        parent::__construct($dsn, $username, $password, $options);
        $this->oneStepStarted = new WeakMap();
        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PausingStatement::class, []]);
    }

    public function beginTransaction(): bool
    {
        SqlPause::beforeQuery(); // a deferred INSERT pause still happens before BEGIN
        $result = parent::beginTransaction();
        $action = ActionPauseState::current();
        if ($action !== null && !$action->isAtomic()) { // not already inside Pause::asOneStep()
            $action->beginAtomic();
            $this->oneStepStarted[$action] = true;
        }

        return $result;
    }

    public function commit(): bool
    {
        $wasOneStep = $this->leaveOneStep();
        $result = parent::commit();
        if ($wasOneStep) {
            Pause::here('COMMIT');
        }

        return $result;
    }

    public function rollBack(): bool
    {
        $wasOneStep = $this->leaveOneStep();
        $result = parent::rollBack();
        if ($wasOneStep) {
            Pause::here('ROLLBACK');
        }

        return $result;
    }

    public function exec(string $statement): int|false
    {
        SqlPause::beforeQuery();
        $result = parent::exec($statement);
        SqlPause::afterQuery($statement);

        return $result;
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        SqlPause::beforeQuery();
        $result = $fetchMode === null
            ? parent::query($query)
            : parent::query($query, $fetchMode, ...$fetchModeArgs);
        SqlPause::afterQuery($query);

        return $result;
    }

    /**
     * Leaves the one step before COMMIT runs, so a failing commit() cannot keep the
     * action in it.
     */
    private function leaveOneStep(): bool
    {
        $action = ActionPauseState::current();
        if ($action === null || !isset($this->oneStepStarted[$action])) {
            return false;
        }

        unset($this->oneStepStarted[$action]);
        $action->endAtomic();

        return true;
    }
}
