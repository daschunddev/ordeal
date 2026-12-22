<?php

declare(strict_types=1);

namespace Shop;

/** The fix: cancelling a paid order refunds it. */
final class SafeOrderEndpoints extends OrderEndpoints
{
    public function cancel(int $id): int
    {
        $status = $this->status($id);
        if (!in_array($status, ['new', 'paid'], true)) {
            return 409;
        }

        if ($status === 'paid') {
            $this->db->prepare('INSERT INTO refunds (order_id, amount) SELECT id, charged FROM orders WHERE id = ?')
                ->execute([$id]);
            $this->db->prepare('UPDATE orders SET refunded = charged WHERE id = ?')->execute([$id]);
        }

        $this->db->prepare("UPDATE orders SET status = 'cancelled' WHERE id = ?")->execute([$id]);

        return 200;
    }
}
