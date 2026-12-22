<?php

declare(strict_types=1);

namespace Ordeal\Bridge\Laravel\MySql;

/**
 * @internal
 */
enum WriteKind: string
{
    case Insert = 'insert';
    case Update = 'update';
    case Delete = 'delete';
}
