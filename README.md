# Ordeal

**Find the order of events that breaks your PHP code.**

Tests check the orders you thought of. Ordeal tries all of them, up to limits you
set: every sequence of actions, or every way concurrent actions can interleave.
When a rule breaks, it prints the exact steps that broke it.

Use it to find double spends, lost updates, deadlocks, and states that should be
impossible, such as a cancelled order that kept the customer's money.

> **Status:** early development. The API may change before 1.0.

## Installation

```bash
composer require --dev daschunddev/ordeal
```

Requires PHP 8.1 or newer. The core has no dependencies. The optional Laravel
integration needs Laravel 10.43 or newer.

## Quick start

Two withdrawals of 80 hit a balance of 100 at the same time. Can both succeed?

```php
<?php

require 'vendor/autoload.php';

use Ordeal\Concurrent\Pause;
use Ordeal\Ordeal;

$withdraw = function (object $wallet): bool {
    $balance = $wallet->balance;
    Pause::here('read the balance'); // another action may run here

    if ($balance < 80) {
        return false;
    }
    $wallet->balance = $balance - 80;
    $wallet->paidOut += 80;

    return true;
};

$result = Ordeal::concurrent()->check(
    prepare: fn () => (object) ['balance' => 100, 'paidOut' => 0],
    actions: ['A' => $withdraw, 'B' => $withdraw],
    rulesWhenFinished: [
        'never pay out more than the balance' => fn (array $state) => $state['paidOut'] <= 100,
    ],
    observe: fn (object $wallet) => (array) $wallet,
);

echo $result->report();
```

```text
FAILED: rule 'never pay out more than the balance' broken after 2 interleavings.
  start
        balance=100  paidOut=0
  1.  A: read the balance
        balance=100  paidOut=0
  2.  B: read the balance
        balance=100  paidOut=0
  3.  A: finished, returned true
        balance=20  paidOut=80
  4.  B: finished, returned true
        balance=20  paidOut=160
```

Both read 100 before either one wrote. With a database you don't add the pauses
yourself: the [PDO and Laravel integrations](#database-integrations) pause at
every query.

## How it works

You describe four things, and Ordeal does the rest:

| You provide | What it is |
|---|---|
| `prepare` | Builds a fresh starting point for every run and returns it (the *fixture*) |
| `actions` | What can happen. Each receives the fixture; an exception fails the check |
| `observe` | Returns the current state as an array |
| `rules` | What must always be true of that state. A rule holds only if it returns `true` |

`using` is optional. It lists what the actions run on, such as a database
transaction, and Ordeal sets each one up and undoes it, even if the check throws.

### Choosing a checker

| Checker | Tries | Use it for |
|---|---|---|
| `Ordeal::sequential()` | Every sequence of actions | Endpoints and services called one after another |
| `Ordeal::flows()` | Only the sequences you list | A fast check of known flows |
| `Ordeal::concurrent()` | Every interleaving of actions | Race conditions and deadlocks |
| `Ordeal::inMemory()` | Every reachable state of an object | Entities and state machines, without a database |

## Usage

### Sequences of actions

This Laravel test calls the endpoints in every order, up to four calls. An action
that returns `false` was refused, and the search moves on.

```php
use Ordeal\Bridge\Laravel\Endpoint;
use Ordeal\Bridge\Laravel\RolledBackDatabase;
use Ordeal\Bridge\PHPUnit\OrdealAssertions;
use Ordeal\Ordeal;

class OrderTest extends TestCase
{
    use OrdealAssertions;

    public function test_no_order_of_calls_breaks_an_order(): void
    {
        $call = fn (string $action) => fn (int $id) =>
            Endpoint::happened($this->postJson("/orders/{$id}/{$action}"));

        $result = Ordeal::sequential(maxSteps: 4)->check(
            prepare: fn () => Order::factory()->create()->id,
            actions: [
                'pay' => $call('pay'),
                'ship' => $call('ship'),
                'cancel' => $call('cancel'),
            ],
            observe: fn (int $id) => Order::findOrFail($id)->only(['status', 'charged', 'refunded']),
            rules: [
                'cancelled orders keep no money' => fn (array $state) =>
                    $state['status'] !== 'cancelled' || $state['charged'] === $state['refunded'],
            ],
            using: [new RolledBackDatabase()], // the database is left as it was
        );

        $this->assertCheckPasses($result); // on failure, the message is the full trace
    }
}
```

`Endpoint::happened()` treats 2xx and 3xx as done, 4xx as refused and 5xx as a bug.

To run only certain flows instead of every order, use `Ordeal::flows()`. A refused
step then fails the check:

```php
$result = Ordeal::flows()->check(
    flows: [
        ['pay', 'ship'],
        ['pay', 'cancel'],
    ],
    // prepare, actions, observe, rules and using, as above
);
```

### Concurrent actions

`rules` are checked after every step, and `rulesWhenFinished` once all actions are
done. Both are optional: exceptions, deadlocks and endless waits fail without any
rule. Outside a database, mark where another action may run with `Pause`:

| Method | Effect |
|---|---|
| `Pause::here('label')` | Lets another action run here |
| `Pause::asOneStep(fn () => ...)` | Runs the callback without pausing inside it |
| `Pause::blockedByLock('label')` | Lets other actions run until a lock may be free; call it in a retry loop |
| `Pause::untilChanged('label')` | Replaces the sleep in a polling loop: waits until another action changes the state |

These do nothing outside a check (`asOneStep()` just runs the callback). The last two
throw inside `asOneStep()` or a transaction on a shared connection, where no other
action can run.

To check a loop like `while (!$this->isMyTurn()) { usleep(1000); }` without editing
it, define `usleep()` in the namespace of the class that calls it. PHP finds yours
first:

```php
namespace App\Jobs;

function usleep(int $microseconds): void
{
    \Ordeal\Concurrent\Pause::untilChanged('my turn');
}
```

`observe` must return whatever the loop looks at. A change it does not show cannot
wake the loop, and the check then reports `must not wait forever`.

### Limits

| Option | Default | When it is reached |
|---|---|---|
| `maxRuns` | 100,000 | Too many interleavings: use fewer actions or pause points |
| `maxStepsPerRun` | 10,000 | One interleaving did not end: usually a loop that polls with `Pause::here()` |

Both are arguments of `Ordeal::concurrent()`. The result is then `LIMIT REACHED`,
which `assertCheckPasses()` treats as a failure.

### Objects in memory

Wrap your class in a scenario. Public methods marked `#[Action]` are the steps and
`#[Rule]` methods are the rules:

```php
use Ordeal\Attributes\Action;
use Ordeal\Attributes\Rule;

final class TurnstileScenario
{
    public bool $locked = true;
    public int $coins = 0;

    #[Action]
    public function insertCoin(): bool
    {
        if ($this->coins === 3) {
            return false; // refused: keeps the number of states finite
        }
        $this->coins++;
        $this->locked = false;

        return true;
    }

    #[Rule]
    public function opensOnlyWhenPaid(): bool
    {
        return $this->locked || $this->coins > 0;
    }
}
```

```bash
vendor/bin/ordeal TurnstileScenario.php TurnstileScenario
```

The command exits with 0 if every rule held, 1 if one broke, 2 if the limit was
reached and 64 for wrong usage. From PHP, use
`Ordeal::inMemory()->check(TurnstileScenario::class)`. The scenario must be
serializable.

## Database integrations

| Integration | Setup | Transactions |
|---|---|---|
| PDO | Use `new PausingPdo($dsn, ...)` in place of `PDO` | Run as one step |
| Laravel, shared connection | `using: [new SharedConnection()]` | Run as one step |
| Laravel with MySQL, separate connections | `using: [new SeparateConnections(writableTables: [...])]` | Real, with row locks and deadlocks |

The classes are in `Ordeal\Bridge\Pdo` and `Ordeal\Bridge\Laravel`.

`new RolledBackDatabase()` in `using:` runs every run in a transaction and rolls it
back. Do not combine it with `SeparateConnections`: the actions would not see the
uncommitted rows `prepare` wrote.

With a shared connection, a pass does not cover races *inside* transactions. Use
separate connections for those.

### Choosing the pause points

A request that runs many queries has too many interleavings. `pauseOnlyAfter()` keeps
only the pauses you need. It receives the SQL and its bindings, or `COMMIT` or
`ROLLBACK`:

```php
$sharedConnection = (new SharedConnection())->pauseOnlyAfter(
    fn (string $sql, array $bindings) =>
        str_starts_with($sql, 'select') && str_contains($sql, '`wallets`'),
);

// then: using: [$sharedConnection]
```

`(new SharedConnection())->pauseInsideTransactions()` also pauses inside
transactions, so you can look for those races on a database that is rolled back. It is
less exact than separate connections: the actions see each other's uncommitted writes,
row locks do not block, and a rollback can undo another action's writes. Confirm what
it finds, and leave `for update` queries out of `pauseOnlyAfter()`, as in production the
other action would wait.

### Laravel cache and locks

`InMemoryCache` swaps a cache store for one in memory, empty at the start of every
run. Every operation is a pause point, and `Cache::lock()` makes the other actions
wait:

```php
use Ordeal\Bridge\Laravel\InMemoryCache;

$result = Ordeal::concurrent()->check(
    using: [new InMemoryCache()], // or new InMemoryCache('redis') for a named store
    // prepare, actions, observe, rulesWhenFinished
);
```

Classes that already hold the cache use the store in memory too. After the check the
original store is back, with its values.

`pauseOnlyAfter()` works here too. It receives the operation as the trace shows it. When all
the code under test uses the same lock, pausing only when it is released is enough,
and leaves far fewer interleavings:

```php
$cache = (new InMemoryCache())->pauseOnlyAfter(
    fn (string $operation) => str_starts_with($operation, 'cache unlock'),
);
```

Locks do not time out: one that is never released is reported as a deadlock.

### Separate connections

> [!WARNING]
> `SeparateConnections` **commits real data**. It limits writes to rows the check
> created and deletes them afterwards, but it is not yet covered by automated tests
> against a MySQL server. Only use it on a database you can afford to lose.

```php
use Ordeal\Bridge\Laravel\SeparateConnections;

$result = Ordeal::concurrent()->check(
    using: [new SeparateConnections(writableTables: ['orders', 'refunds'])],
    prepare: fn () => Order::factory()->create()->id,
    actions: ['A' => $refund, 'B' => $refund],
    // observe, rules, rulesWhenFinished
);
```

It needs MySQL 8.0 or MariaDB 10.2.4 or newer, and an auto-increment id and no
triggers on every writable table. Avoid inserting several rows at once with ids you
chose yourself.

### Your own environment

Anything else that must be reset between runs can be an environment. This one
empties a folder before every run:

```php
use Ordeal\Contracts\Environment;

final class EmptyFolder implements Environment
{
    public function __construct(private readonly string $folder)
    {
    }

    public function beforeCheck(array $actions): void
    {
    }

    public function beforeRun(): void
    {
        foreach (glob("{$this->folder}/*") as $file) {
            unlink($file);
        }
    }

    public function afterRun(): void
    {
    }

    public function afterCheck(): void
    {
    }
}
```

| Method | Called |
|---|---|
| `beforeCheck()` | Once, before the first run, with the action names |
| `beforeRun()` | Before every `prepare` |
| `afterRun()` | After every run, even one that stopped early |
| `afterCheck()` | Once, when the check ends, even if it threw |

Environments are set up in the order you list them and undone in reverse. An after
method is only called if its before method returned. If each concurrent action needs
its own resource, implement `PerActionResources`, which adds `useFor()`. If undoing
fails, the check throws, and the message includes its result.

## Limitations

- A pass covers only your rules, within your limits. It is not a proof.
- The number of runs grows fast. Start with 2 or 3 concurrent actions, or 3 to 5 steps.
- The code must behave the same on every run, so fake clocks, randomness and external calls.
- `observe` must return everything the rules depend on.
- Concurrent actions switch only at pause points and queries.
- Caches, queues and files are not reset between runs unless `prepare` or an
  environment does it. For the Laravel cache, use `InMemoryCache`.

## Examples

The [`examples`](examples) folder goes from a single scenario file to a Laravel app.
From a clone of this repository, after `composer install`:

```bash
php bin/ordeal examples/1-scenario-only/WalletScenario.php WalletScenario
php bin/ordeal examples/3-wrap-real-class/OrderScenario.php OrderScenario
php examples/2-real-code/check/wallet_race_check.php
php examples/4-pdo-orders/check.php # needs pdo_sqlite
```

Most of them contain a bug on purpose, so expect failures with a trace.

## Contributing

Issues and pull requests are welcome. Before opening one, please run:

```bash
composer test
composer analyse
```

Classes marked `@internal` can change in any release.

## License

Ordeal is open source under the [MIT license](LICENSE).
