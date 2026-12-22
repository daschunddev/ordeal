<?php

declare(strict_types=1);

namespace Ordeal\Results;

/** Names what Result::$explored counts. */
enum ExploredIn: string
{
    case States = 'states';
    case Runs = 'runs';
    case ListedFlows = 'listed flows';
    case Interleavings = 'interleavings';
}
