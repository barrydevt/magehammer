<?php
declare(strict_types=1);

namespace Barrydevt\MageHammer\Model\SalesOrder\MarkRefunded;

use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;

/**
 * Decides whether an order is safe to mark as refunded, and explains why not when it isn't.
 */
class RefundGuard
{
    private const BLOCKED_STATES = [
        Order::STATE_CANCELED => 'Order #%s is cancelled.',
        Order::STATE_HOLDED => 'Order #%s is on hold, unhold the order first.',
        Order::STATE_PAYMENT_REVIEW => 'Order #%s is in payment review, resolve the review first.',
        Order::STATE_PENDING_PAYMENT => 'Order #%s is pending payment, nothing has been paid yet.',
    ];

    /**
     * Return the reason to refuse, or null when the order may proceed.
     *
     * @param Order $order
     * @param Creditmemo[] $creditmemos All of the order's credit memos, in any state
     * @return string|null
     */
    public function check(Order $order, array $creditmemos): ?string
    {
        $incrementId = $order->getIncrementId();

        if ($order->getTotalRefunded() > 0) {
            return sprintf(
                'Order #%s already shows %s refunded, nothing to fix.',
                $incrementId,
                number_format((float) $order->getTotalRefunded(), 2)
            );
        }

        if (isset(self::BLOCKED_STATES[$order->getState()])) {
            return sprintf(self::BLOCKED_STATES[$order->getState()], $incrementId);
        }

        $hasRefunded = false;
        $open = [];
        foreach ($creditmemos as $creditmemo) {
            $hasRefunded = $hasRefunded || $creditmemo->getState() == Creditmemo::STATE_REFUNDED;
            if ($creditmemo->getState() == Creditmemo::STATE_OPEN) {
                $open[] = $creditmemo->getIncrementId();
            }
        }

        if (!$hasRefunded && $open) {
            return sprintf(
                'Credit memo #%s is still Open, check whether it was actually refunded.',
                implode(', #', $open)
            );
        }

        if (!$hasRefunded && $order->getTotalPaid() <= 0) {
            return sprintf('Nothing has been paid on order #%s, nothing to refund.', $incrementId);
        }

        return null;
    }
}
