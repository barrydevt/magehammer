<?php
declare(strict_types=1);

namespace Barrydevt\MageHammer\Test\Unit;

use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Payment;

/**
 * Builds Magento sales models for unit tests without running their constructors.
 *
 * Data getters and setters work through DataObject; only collection-backed methods are mocked.
 */
trait ModelMockTrait
{
    private function makeOrder(array $data, array $items = [], ?Payment $payment = null): Order
    {
        $order = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAllItems', 'getPayment', 'addCommentToStatusHistory'])
            ->getMock();
        $order->setData($data);
        $order->method('getAllItems')->willReturn($items);
        $order->method('getPayment')->willReturn($payment);

        return $order;
    }

    private function makeOrderItem(array $data): Order\Item
    {
        $item = $this->getMockBuilder(Order\Item::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
        $item->setData($data);

        return $item;
    }

    private function makeCreditmemo(array $data, array $items = []): Creditmemo
    {
        $creditmemo = $this->getMockBuilder(Creditmemo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAllItems'])
            ->getMock();
        $creditmemo->setData($data);
        $creditmemo->method('getAllItems')->willReturn($items);

        return $creditmemo;
    }

    private function makeCreditmemoItem(array $data): Creditmemo\Item
    {
        $item = $this->getMockBuilder(Creditmemo\Item::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
        $item->setData($data);

        return $item;
    }

    private function makePayment(array $data): Payment
    {
        $payment = $this->getMockBuilder(Payment::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
        $payment->setData($data);

        return $payment;
    }
}
