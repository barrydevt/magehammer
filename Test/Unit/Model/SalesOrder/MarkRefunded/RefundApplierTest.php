<?php
declare(strict_types=1);

namespace Barrydevt\MageHammer\Test\Unit\Model\SalesOrder\MarkRefunded;

use Barrydevt\MageHammer\Model\SalesOrder\MarkRefunded\RefundApplier;
use Barrydevt\MageHammer\Model\SalesOrder\MarkRefunded\RefundValues;
use Barrydevt\MageHammer\Test\Unit\ModelMockTrait;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Config as OrderConfig;
use Magento\Sales\Model\Order\Status\History;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class RefundApplierTest extends TestCase
{
    use ModelMockTrait;

    /** @var OrderRepositoryInterface&MockObject */
    private OrderRepositoryInterface $orderRepository;

    /** @var OrderConfig&MockObject */
    private OrderConfig $orderConfig;

    /** @var History&MockObject */
    private History $history;

    private RefundApplier $applier;

    protected function setUp(): void
    {
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->orderConfig = $this->createMock(OrderConfig::class);
        $this->history = $this->createMock(History::class);
        $this->applier = new RefundApplier($this->orderRepository, $this->orderConfig);
    }

    private function order(array $data = []): Order
    {
        $order = $this->makeOrder(
            $data + ['increment_id' => '100', 'state' => 'complete', 'status' => 'complete'],
            [$this->makeOrderItem(['item_id' => 10]), $this->makeOrderItem(['item_id' => 11])],
            $this->makePayment([])
        );
        $order->method('addCommentToStatusHistory')->willReturn($this->history);

        return $order;
    }

    private function values(string $source = RefundValues::SOURCE_CREDITMEMO): RefundValues
    {
        return new RefundValues(
            $source,
            ['total_refunded' => 50.0],
            [10 => ['qty_refunded' => 1.0]],
            ['amount_refunded' => 50.0],
            $source === RefundValues::SOURCE_CREDITMEMO ? ['000000001', '000000002'] : [],
            true
        );
    }

    public function testWritesOrderItemAndPaymentFields(): void
    {
        $order = $this->order();
        $this->orderRepository->expects($this->once())->method('save')->with($order);

        $this->applier->apply($order, $this->values(), false);

        $this->assertSame(50.0, $order->getData('total_refunded'));
        $this->assertSame(1.0, $order->getAllItems()[0]->getData('qty_refunded'));
        $this->assertNull($order->getAllItems()[1]->getData('qty_refunded'));
        $this->assertSame(50.0, $order->getPayment()->getData('amount_refunded'));
    }

    public function testClosesOrderWithDefaultClosedStatus(): void
    {
        $order = $this->order();
        $this->orderConfig->method('getStateDefaultStatus')->with(Order::STATE_CLOSED)->willReturn('closed_custom');

        $this->applier->apply($order, $this->values(), true);

        $this->assertSame(Order::STATE_CLOSED, $order->getState());
        $this->assertSame('closed_custom', $order->getStatus());
    }

    public function testLeavesStateWhenNotClosing(): void
    {
        $order = $this->order();
        $this->orderConfig->expects($this->never())->method('getStateDefaultStatus');

        $this->applier->apply($order, $this->values(), false);

        $this->assertSame('complete', $order->getState());
        $this->assertSame('complete', $order->getStatus());
    }

    public function testAddsHiddenHistoryCommentNamingSource(): void
    {
        $order = $this->order();
        $order->expects($this->once())
            ->method('addCommentToStatusHistory')
            ->with(
                'Marked refunded via MageHammer CLI using credit memo totals (#000000001, #000000002). Order closed.',
                false,
                false
            );
        $this->history->expects($this->once())->method('setIsCustomerNotified')->with(false);

        $this->applier->apply($order, $this->values(), true);
    }

    public function testFullSourceCommentSaysNoCreditMemo(): void
    {
        $order = $this->order();
        $order->expects($this->once())
            ->method('addCommentToStatusHistory')
            ->with('Marked refunded via MageHammer CLI: full paid amount, no credit memo.', false, false);

        $this->applier->apply($order, $this->values(RefundValues::SOURCE_FULL), false);
    }

    public function testSaveFailurePropagates(): void
    {
        $this->orderRepository->method('save')->willThrowException(new \RuntimeException('DB down'));

        $this->expectExceptionObject(new \RuntimeException('DB down'));

        $this->applier->apply($this->order(), $this->values(), false);
    }
}
