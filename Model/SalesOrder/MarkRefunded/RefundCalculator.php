<?php
declare(strict_types=1);

namespace Barrydevt\MageHammer\Model\SalesOrder\MarkRefunded;

use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;

/**
 * Works out the refund values an order should carry, mirroring Magento's own RefundOperation.
 *
 * Values are copied with Magento's sign conventions (discounts are negative on the order).
 */
class RefundCalculator
{
    /** Order column => credit memo column, summed over refunded credit memos (base_ pairs included) */
    private const ORDER_FROM_CREDITMEMO = [
        'total_refunded' => 'grand_total',
        'subtotal_refunded' => 'subtotal',
        'tax_refunded' => 'tax_amount',
        'shipping_refunded' => 'shipping_amount',
        'shipping_tax_refunded' => 'shipping_tax_amount',
        'discount_refunded' => 'discount_amount',
        'discount_tax_compensation_refunded' => 'discount_tax_compensation_amount',
        'adjustment_positive' => 'adjustment_positive',
        'adjustment_negative' => 'adjustment_negative',
    ];

    /** Order column => order column, used when there is no credit memo (base_ pairs included) */
    private const ORDER_FROM_ORDER = [
        'total_refunded' => 'total_paid',
        'total_offline_refunded' => 'total_paid',
        'subtotal_refunded' => 'subtotal_invoiced',
        'tax_refunded' => 'tax_invoiced',
        'shipping_refunded' => 'shipping_invoiced',
        'discount_refunded' => 'discount_invoiced',
        'discount_tax_compensation_refunded' => 'discount_tax_compensation_invoiced',
    ];

    /** Order columns whose sum should equal total_paid */
    private const INVOICED_PARTS = [
        'subtotal_invoiced',
        'tax_invoiced',
        'shipping_invoiced',
        'discount_invoiced',
        'discount_tax_compensation_invoiced',
    ];

    /** Order item column => order item column, used when there is no credit memo (base_ pairs included) */
    private const ITEM_FROM_ITEM = [
        'qty_refunded' => 'qty_invoiced',
        'amount_refunded' => 'row_invoiced',
        'tax_refunded' => 'tax_invoiced',
        'discount_refunded' => 'discount_invoiced',
        'discount_tax_compensation_refunded' => 'discount_tax_compensation_invoiced',
    ];

    /** Online/offline refund totals, filled by channel (base_ pairs included) */
    private const CHANNEL_FIELDS = [
        'total_online_refunded' => 'grand_total',
        'total_offline_refunded' => 'grand_total',
    ];

    /** Order item column => credit memo item column (base_ pairs included) */
    private const ITEM_FROM_CREDITMEMO_ITEM = [
        'qty_refunded' => 'qty',
        'amount_refunded' => 'row_total',
        'tax_refunded' => 'tax_amount',
        'discount_refunded' => 'discount_amount',
        'discount_tax_compensation_refunded' => 'discount_tax_compensation_amount',
    ];

    /**
     * Build the refund values from the order's refunded credit memos, or from the order itself when it has none.
     *
     * @param Order $order
     * @param Creditmemo[] $creditmemos All of the order's credit memos, in any state
     * @return RefundValues
     */
    public function calculate(Order $order, array $creditmemos): RefundValues
    {
        $refunded = array_filter(
            $creditmemos,
            fn (Creditmemo $creditmemo) => $creditmemo->getState() == Creditmemo::STATE_REFUNDED
        );

        if (!$refunded) {
            return $this->fromOrder($order);
        }

        return $this->fromCreditmemos($order, array_values($refunded));
    }

    /**
     * Sum the refunded credit memos onto order, item and channel columns.
     *
     * @param Order $order
     * @param Creditmemo[] $creditmemos
     * @return RefundValues
     */
    private function fromCreditmemos(Order $order, array $creditmemos): RefundValues
    {
        $orderFields = array_fill_keys(array_keys($this->withBase(self::ORDER_FROM_CREDITMEMO)), 0.0)
            + array_fill_keys(array_keys($this->withBase(self::CHANNEL_FIELDS)), 0.0);
        $itemFields = [];

        foreach ($creditmemos as $creditmemo) {
            foreach ($this->withBase(self::ORDER_FROM_CREDITMEMO) as $target => $source) {
                $orderFields[$target] += (float) $creditmemo->getData($source);
            }

            $channel = $creditmemo->getTransactionId() ? 'online' : 'offline';
            $orderFields["total_{$channel}_refunded"] += (float) $creditmemo->getGrandTotal();
            $orderFields["base_total_{$channel}_refunded"] += (float) $creditmemo->getBaseGrandTotal();

            foreach ($creditmemo->getAllItems() as $item) {
                $orderItemId = (int) $item->getOrderItemId();
                foreach ($this->withBase(self::ITEM_FROM_CREDITMEMO_ITEM) as $target => $source) {
                    $itemFields[$orderItemId][$target] = ($itemFields[$orderItemId][$target] ?? 0.0)
                        + (float) $item->getData($source);
                }
            }
        }

        $incrementIds = array_map(fn (Creditmemo $creditmemo) => $creditmemo->getIncrementId(), $creditmemos);

        return $this->build(RefundValues::SOURCE_CREDITMEMO, $order, $orderFields, $itemFields, $incrementIds);
    }

    /**
     * Treat everything invoiced and paid as refunded offline.
     *
     * @param Order $order
     * @return RefundValues
     */
    private function fromOrder(Order $order): RefundValues
    {
        $orderFields = ['total_online_refunded' => 0.0, 'base_total_online_refunded' => 0.0];
        foreach ($this->withBase(self::ORDER_FROM_ORDER) as $target => $source) {
            $orderFields[$target] = (float) $order->getData($source);
        }

        $itemFields = [];
        foreach ($order->getAllItems() as $item) {
            foreach ($this->withBase(self::ITEM_FROM_ITEM) as $target => $source) {
                $itemFields[(int) $item->getItemId()][$target] = (float) $item->getData($source);
            }
        }

        $parts = 0.0;
        foreach (self::INVOICED_PARTS as $column) {
            $parts += (float) $order->getData($column);
        }
        $difference = round((float) $order->getTotalPaid() - $parts, 4);
        $mismatch = abs($difference) > 0.01 ? $difference : null;

        return $this->build(RefundValues::SOURCE_FULL, $order, $orderFields, $itemFields, [], $mismatch);
    }

    /**
     * Round every figure and derives the payment fields and full-amount flag.
     *
     * @param string $source
     * @param Order $order
     * @param float[] $orderFields
     * @param array[] $itemFields
     * @param string[] $incrementIds
     * @param float|null $mismatch
     * @return RefundValues
     */
    private function build(
        string $source,
        Order $order,
        array $orderFields,
        array $itemFields,
        array $incrementIds,
        ?float $mismatch = null
    ): RefundValues {
        $orderFields = $this->round($orderFields);
        $itemFields = array_map([$this, 'round'], $itemFields);

        return new RefundValues(
            $source,
            $orderFields,
            $itemFields,
            [
                'amount_refunded' => $orderFields['total_refunded'],
                'base_amount_refunded' => $orderFields['base_total_refunded'],
                'base_amount_refunded_online' => $orderFields['base_total_online_refunded'],
                'shipping_refunded' => $orderFields['shipping_refunded'],
                'base_shipping_refunded' => $orderFields['base_shipping_refunded'],
            ],
            $incrementIds,
            $orderFields['base_total_refunded'] >= (float) $order->getBaseTotalPaid() - 0.0001,
            $mismatch
        );
    }

    /**
     * Expand a column map with its base_ counterparts.
     *
     * @param string[] $map
     * @return string[]
     */
    private function withBase(array $map): array
    {
        $expanded = [];
        foreach ($map as $target => $source) {
            $expanded[$target] = $source;
            $expanded['base_' . $target] = 'base_' . $source;
        }

        return $expanded;
    }

    /**
     * Round values to Magento's 4-decimal storage precision.
     *
     * @param float[] $values
     * @return float[]
     */
    private function round(array $values): array
    {
        return array_map(fn (float $value) => round($value, 4), $values);
    }
}
