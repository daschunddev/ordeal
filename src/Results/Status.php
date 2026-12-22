<?php

declare(strict_types=1);

namespace Ordeal\Results;

enum Status: string
{
    case Passed = 'passed';
    case Failed = 'failed';
    case LimitReached = 'limit_reached';
}
