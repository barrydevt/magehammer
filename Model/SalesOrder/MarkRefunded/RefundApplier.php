<?php
declare(strict_types=1);

namespace Barrydevt\MageHammer\Model\SalesOrder\MarkRefunded;

use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Config as OrderConfig;

/**
 * Writes refund values onto an order, optionally closes it, and saves it with a history comment.
 *
 * The order resource saves items, payment and history in the same transaction as the order.
 */
class RefundApplier
{
    /**
     * @param OrderRepositoryInterface $orderRepository
     * @param OrderConfig $orderConfig
     */
    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly OrderConfig $orderConfig
    ) {
    }

    /**
     * Apply the values and save the order.
     *
     * @param Order $order
     * @param RefundValues $values
     * @param bool $close
     * @return void
     */
    public function apply(Order $order, RefundValues $values, bool $close): void
    {
        $order->addData($values->orderFields);

        foreach ($order->getAllItems() as $item) {
            if (isset($values->itemFields[$item->getItemId()])) {
                $item->addData($values->itemFields[$item->getItemId()]);
            }
        }

        $order->getPayment()->addData($values->paymentFields);

        $close = $close && $order->getState() !== Order::STATE_CLOSED;
        if ($close) {
            $order->setState(Order::STATE_CLOSED)
                ->setStatus($this->orderConfig->getStateDefaultStatus(Order::STATE_CLOSED));
        }

        $order->addCommentToStatusHistory($this->comment($values, $close), false, false)
            ->setIsCustomerNotified(false);

        $this->orderRepository->save($order);
    }

    /**
     * Build the order history comment.
     *
     * @param RefundValues $values
     * @param bool $closed
     * @return string
     */
    private function comment(RefundValues $values, bool $closed): string
    {
        $comment = $values->source === RefundValues::SOURCE_CREDITMEMO
            ? sprintf(
                'Marked refunded via MageHammer CLI using credit memo totals (#%s).',
                implode(', #', $values->creditmemoIncrementIds)
            )
            : 'Marked refunded via MageHammer CLI: full paid amount, no credit memo.';

        return $closed ? $comment . ' Order closed.' : $comment;
    }
}
