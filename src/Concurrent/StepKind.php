<?php

declare(strict_types=1);

namespace Ordeal\Concurrent;

/**
 * Tells why an action handed control back.
 *
 * @internal
 */
enum StepKind
{
    case Ran;
    case BlockedOnLock;
    case WaitingForChange;
}
