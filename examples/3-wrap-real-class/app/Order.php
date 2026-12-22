<?php

declare(strict_types=1);

namespace App;

use DomainException;

/**
 * Ordinary production entity, the kind most apps have.
 * Each method refuses (throws) when it isn't allowed.
 */
final class Order
{
    private string $status = 'new';
    private int $charged = 0;

    public function __construct(private int $total)
    {
    }

    public function pay(): void
    {
        if ($this->status !== 'new') {
            throw new DomainException('Only new orders can be paid');
        }

        $this->charged = $this->total;
        $this->status = 'paid';
    }

    public function ship(): void
    {
        if ($this->status !== 'paid') {
            throw new DomainException('Only paid orders can be shipped');
        }

        $this->status = 'shipped';
    }

    public function cancel(): void
    {
        if ($this->status === 'shipped' || $this->status === 'cancelled') {
            throw new DomainException('Too late to cancel');
        }

        $this->status = 'cancelled';
        // BUG: if the order was already paid, the customer is never refunded.
    }

    public function status(): string
    {
        return $this->status;
    }

    public function charged(): int
    {
        return $this->charged;
    }
}
