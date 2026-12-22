<?php

declare(strict_types=1);

namespace Ordeal\Concurrent\Internal;

use RuntimeException;

/**
 * Ends an action that starts to wait after its run is over, as nothing will wake it.
 *
 * @internal
 */
final class AbandonedAction extends RuntimeException
{
}
