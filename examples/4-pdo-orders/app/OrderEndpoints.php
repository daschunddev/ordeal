<?php

declare(strict_types=1);

namespace Shop;

use PDO;

/**
 * Stands in for controllers: each method is one endpoint and returns an HTTP
 * status (200 ok, 409 not allowed now). In Laravel these would be routes.
 */
class OrderEndpoints
{
    public function __construct(protected PDO $db, protected Refunds $refunds)
    {
    }

    public function pay(int $id): int        // POST /orders/{id}/pay
    {
        if ($this->status($id) !== 'new') {
            return 409;
        }

        $this->db->prepare("UPDATE orders SET status = 'paid', charged = total WHERE id = ?")->execute([$id]);

        return 200;
    }

    public function ship(int $id): int       // POST /orders/{id}/ship
    {
        if ($this->status($id) !== 'paid') {
            return 409;
        }

        $this->db->prepare("UPDATE orders SET status = 'shipped' WHERE id = ?")->execute([$id]);

        return 200;
    }

    public function cancel(int $id): int     // POST /orders/{id}/cancel
    {
        if (!in_array($this->status($id), ['new', 'paid'], true)) {
            return 409;
        }

        $this->db->prepare("UPDATE orders SET status = 'cancelled' WHERE id = ?")->execute([$id]);

        return 200;   // BUG: a paid order is cancelled but the money is kept
    }

    public function refund(int $id): int     // POST /orders/{id}/refund
    {
        return $this->refunds->refund($id) ? 200 : 409;
    }

    protected function status(int $id): string
    {
        $st = $this->db->prepare('SELECT status FROM orders WHERE id = ?');
        $st->execute([$id]);

        return (string) $st->fetchColumn();
    }
}
