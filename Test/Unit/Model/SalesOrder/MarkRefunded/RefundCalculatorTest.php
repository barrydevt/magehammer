<?php
declare(strict_types=1);

namespace Barrydevt\MageHammer\Test\Unit\Model\SalesOrder\MarkRefunded;

use Barrydevt\MageHammer\Model\SalesOrder\MarkRefunded\RefundCalculator;
use Barrydevt\MageHammer\Model\SalesOrder\MarkRefunded\RefundValues;
use Barrydevt\MageHammer\Test\Unit\ModelMockTrait;
use Magento\Sales\Model\Order\Creditmemo;
use PHPUnit\Framework\TestCase;

class RefundCalculatorTest extends TestCase
{
    use ModelMockTrait;

    private RefundCalculator $calculator;

    protected function setUp(): void
    {
        $this->calculator = new RefundCalculator();
    }

    private function memo(string $incrementId, array $data, array $items = []): Creditmemo
    {
        return $this->makeCreditmemo(
            $data + ['increment_id' => $incrementId, 'state' => Creditmemo::STATE_REFUNDED],
            $items
        );
    }

    public function testSumsOnlyRefundedCreditmemos(): void
    {
        $memos = [
            $this->memo('000000001', ['grand_total' => 30]),
            $this->memo('000000002', ['grand_total' => 20]),
            $this->memo('000000003', ['grand_total' => 99, 'state' => Creditmemo::STATE_CANCELED]),
            $this->memo('000000004', ['grand_total' => 5, 'state' => Creditmemo::STATE_OPEN]),
        ];

        $values = $this->calculator->calculate($this->makeOrder(['base_total_paid' => 50]), $memos);

        $this->assertSame(RefundValues::SOURCE_CREDITMEMO, $values->source);
        $this->assertSame(50.0, $values->orderFields['total_refunded']);
        $this->assertSame(['000000001', '000000002'], $values->creditmemoIncrementIds);
    }

    public function testBaseValuesComeFromBaseSources(): void
    {
        $memo = $this->memo('000000001', [
            'grand_total' => 100,
            'base_grand_total' => 80,
            'subtotal' => 90,
            'base_subtotal' => 72,
        ]);

        $values = $this->calculator->calculate($this->makeOrder([]), [$memo]);

        $this->assertSame(100.0, $values->orderFields['total_refunded']);
        $this->assertSame(80.0, $values->orderFields['base_total_refunded']);
        $this->assertSame(90.0, $values->orderFields['subtotal_refunded']);
        $this->assertSame(72.0, $values->orderFields['base_subtotal_refunded']);
    }

    public function testOnlineAndOfflineSplitByTransactionId(): void
    {
        $memos = [
            $this->memo('000000001', ['grand_total' => 30, 'base_grand_total' => 30, 'transaction_id' => 'txn_1']),
            $this->memo('000000002', ['grand_total' => 20, 'base_grand_total' => 20, 'transaction_id' => null]),
        ];

        $values = $this->calculator->calculate($this->makeOrder([]), $memos);

        $this->assertSame(30.0, $values->orderFields['total_online_refunded']);
        $this->assertSame(20.0, $values->orderFields['total_offline_refunded']);
        $this->assertSame(30.0, $values->orderFields['base_total_online_refunded']);
        $this->assertSame(20.0, $values->orderFields['base_total_offline_refunded']);
        $this->assertSame(
            $values->orderFields['base_total_online_refunded'],
            $values->paymentFields['base_amount_refunded_online']
        );
    }

    public function testItemsAreSummedPerOrderItem(): void
    {
        $memos = [
            $this->memo('000000001', [], [
                $this->makeCreditmemoItem(['order_item_id' => 10, 'qty' => 1, 'row_total' => 50]),
                $this->makeCreditmemoItem(['order_item_id' => 11, 'qty' => 1, 'row_total' => 0]),
            ]),
            $this->memo('000000002', [], [
                $this->makeCreditmemoItem(['order_item_id' => 10, 'qty' => 1, 'row_total' => 50]),
            ]),
        ];

        $values = $this->calculator->calculate($this->makeOrder([]), $memos);

        $this->assertSame(2.0, $values->itemFields[10]['qty_refunded']);
        $this->assertSame(100.0, $values->itemFields[10]['amount_refunded']);
        $this->assertSame(1.0, $values->itemFields[11]['qty_refunded']);
    }

    public function testSumsAreRoundedToFourDecimals(): void
    {
        $memos = [
            $this->memo('000000001', ['grand_total' => 0.1]),
            $this->memo('000000002', ['grand_total' => 0.2]),
        ];

        $values = $this->calculator->calculate($this->makeOrder([]), $memos);

        $this->assertSame(0.3, $values->orderFields['total_refunded']);
    }

    public function testPaymentFieldsMirrorOrderTotals(): void
    {
        $memo = $this->memo('000000001', [
            'grand_total' => 60,
            'base_grand_total' => 50,
            'shipping_amount' => 12,
            'base_shipping_amount' => 10,
        ]);

        $values = $this->calculator->calculate($this->makeOrder([]), [$memo]);

        $this->assertSame($values->orderFields['total_refunded'], $values->paymentFields['amount_refunded']);
        $this->assertSame($values->orderFields['base_total_refunded'], $values->paymentFields['base_amount_refunded']);
        $this->assertSame(12.0, $values->paymentFields['shipping_refunded']);
        $this->assertSame(10.0, $values->paymentFields['base_shipping_refunded']);
    }

    public function testCoversFullAmountComparesBaseTotals(): void
    {
        $order = $this->makeOrder(['base_total_paid' => 100]);

        $full = $this->calculator->calculate($order, [$this->memo('000000001', ['base_grand_total' => 100])]);
        $partial = $this->calculator->calculate($order, [$this->memo('000000001', ['base_grand_total' => 40])]);

        $this->assertTrue($full->coversFullAmount);
        $this->assertFalse($partial->coversFullAmount);
    }

    public function testNoCreditmemoUsesPaidAndInvoicedAmounts(): void
    {
        $order = $this->makeOrder([
            'total_paid' => 120,
            'base_total_paid' => 100,
            'subtotal_invoiced' => 100,
            'shipping_invoiced' => 20,
        ]);

        $values = $this->calculator->calculate($order, []);

        $this->assertSame(RefundValues::SOURCE_FULL, $values->source);
        $this->assertSame(120.0, $values->orderFields['total_refunded']);
        $this->assertSame(100.0, $values->orderFields['base_total_refunded']);
        $this->assertSame(120.0, $values->orderFields['total_offline_refunded']);
        $this->assertSame(0.0, $values->orderFields['total_online_refunded']);
        $this->assertSame([], $values->creditmemoIncrementIds);
        $this->assertNull($values->mismatch);
        $this->assertTrue($values->coversFullAmount);
    }

    public function testAllCancelledCreditmemosAreTreatedAsNone(): void
    {
        $memo = $this->memo('000000001', ['grand_total' => 50, 'state' => Creditmemo::STATE_CANCELED]);

        $values = $this->calculator->calculate($this->makeOrder(['total_paid' => 50]), [$memo]);

        $this->assertSame(RefundValues::SOURCE_FULL, $values->source);
    }

    public function testNoCreditmemoItemsUseInvoicedValues(): void
    {
        $item = $this->makeOrderItem([
            'item_id' => 10,
            'qty_invoiced' => 2,
            'row_invoiced' => 100,
            'base_row_invoiced' => 80,
        ]);

        $values = $this->calculator->calculate($this->makeOrder(['total_paid' => 100], [$item]), []);

        $this->assertSame(2.0, $values->itemFields[10]['qty_refunded']);
        $this->assertSame(100.0, $values->itemFields[10]['amount_refunded']);
        $this->assertSame(80.0, $values->itemFields[10]['base_amount_refunded']);
    }

    public function testMismatchIsReportedWhenPartsDoNotAddUp(): void
    {
        $order = $this->makeOrder(['total_paid' => 120, 'subtotal_invoiced' => 100, 'shipping_invoiced' => 10]);

        $values = $this->calculator->calculate($order, []);

        $this->assertSame(10.0, $values->mismatch);
    }

    public function testNullInvoicedFieldsCountAsZero(): void
    {
        $order = $this->makeOrder(['total_paid' => 50, 'subtotal_invoiced' => 50]);

        $values = $this->calculator->calculate($order, []);

        $this->assertSame(0.0, $values->orderFields['discount_refunded']);
        $this->assertSame(0.0, $values->orderFields['tax_refunded']);
        $this->assertNull($values->mismatch);
    }
}
