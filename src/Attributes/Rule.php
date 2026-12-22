<?php

declare(strict_types=1);

namespace Ordeal\Attributes;

use Attribute;

/** Marks a rule that must return true in every state. */
#[Attribute(Attribute::TARGET_METHOD)]
final class Rule
{
}
