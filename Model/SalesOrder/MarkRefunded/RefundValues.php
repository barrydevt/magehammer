<?php
declare(strict_types=1);

namespace Barrydevt\MageHammer\Model\SalesOrder\MarkRefunded;

/**
 * The refund figures to write onto an order, its items and its payment, keyed by database column.
 */
class RefundValues
{
    public const SOURCE_CREDITMEMO = 'creditmemo';
    public const SOURCE_FULL = 'full';

    /**
     * @param string $source One of the SOURCE_* constants
     * @param float[] $orderFields
     * @param array[] $itemFields Keyed by order item id
     * @param float[] $paymentFields
     * @param string[] $creditmemoIncrementIds Credit memos the figures came from
     * @param bool $coversFullAmount Whether the refund equals the amount paid
     * @param float|null $mismatch Paid amount minus the sum of its parts, when they differ by more than 0.01
     */
    public function __construct(
        public readonly string $source,
        public readonly array $orderFields,
        public readonly array $itemFields,
        public readonly array $paymentFields,
        public readonly array $creditmemoIncrementIds,
        public readonly bool $coversFullAmount,
        public readonly ?float $mismatch = null
    ) {
    }
}
