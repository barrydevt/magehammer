<?php
declare(strict_types=1);

namespace Barrydevt\MageHammer\Test\Unit\Model\SalesOrder\MarkRefunded;

use Barrydevt\MageHammer\Model\SalesOrder\MarkRefunded\RefundGuard;
use Barrydevt\MageHammer\Test\Unit\ModelMockTrait;
use Magento\Sales\Model\Order\Creditmemo;
use PHPUnit\Framework\TestCase;

class RefundGuardTest extends TestCase
{
    use ModelMockTrait;

    private RefundGuard $guard;

    protected function setUp(): void
    {
        $this->guard = new RefundGuard();
    }

    private function order(array $data): \Magento\Sales\Model\Order
    {
        return $this->makeOrder($data + ['increment_id' => '100', 'state' => 'complete', 'total_paid' => 50]);
    }

    public function testRefusesAlreadyRefundedOrder(): void
    {
        $this->assertSame(
            'Order #100 already shows 10.00 refunded, nothing to fix.',
            $this->guard->check($this->order(['total_refunded' => 10]), [])
        );
    }

    /**
     * @dataProvider blockedStates
     */
    public function testRefusesBlockedStates(string $state, string $message): void
    {
        $this->assertSame($message, $this->guard->check($this->order(['state' => $state]), []));
    }

    public function blockedStates(): array
    {
        return [
            ['canceled', 'Order #100 is cancelled.'],
            ['holded', 'Order #100 is on hold, unhold the order first.'],
            ['payment_review', 'Order #100 is in payment review, resolve the review first.'],
            ['pending_payment', 'Order #100 is pending payment, nothing has been paid yet.'],
        ];
    }

    public function testRefusesWhenOnlyOpenCreditmemos(): void
    {
        $memos = [
            $this->makeCreditmemo(['increment_id' => '000000001', 'state' => Creditmemo::STATE_OPEN]),
            $this->makeCreditmemo(['increment_id' => '000000002', 'state' => Creditmemo::STATE_OPEN]),
        ];

        $this->assertSame(
            'Credit memo #000000001, #000000002 is still Open, check whether it was actually refunded.',
            $this->guard->check($this->order([]), $memos)
        );
    }

    public function testAllowsOpenMemoWhenAnotherIsRefunded(): void
    {
        $memos = [
            $this->makeCreditmemo(['increment_id' => '000000001', 'state' => Creditmemo::STATE_OPEN]),
            $this->makeCreditmemo(['increment_id' => '000000002', 'state' => Creditmemo::STATE_REFUNDED]),
        ];

        $this->assertNull($this->guard->check($this->order([]), $memos));
    }

    public function testRefusesUnpaidOrderWithoutCreditmemo(): void
    {
        $this->assertSame(
            'Nothing has been paid on order #100, nothing to refund.',
            $this->guard->check($this->order(['total_paid' => 0]), [])
        );
    }

    public function testAllowsClosedOrder(): void
    {
        $this->assertNull($this->guard->check($this->order(['state' => 'closed', 'total_refunded' => 0]), []));
    }

    public function testAllowsPaidOrderWithoutCreditmemo(): void
    {
        $this->assertNull($this->guard->check($this->order([]), []));
    }
}
