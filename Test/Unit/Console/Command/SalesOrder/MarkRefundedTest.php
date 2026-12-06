<?php
declare(strict_types=1);

namespace Barrydevt\MageHammer\Test\Unit\Console\Command\SalesOrder;

use Barrydevt\MageHammer\Console\Command\SalesOrder\MarkRefunded;
use Barrydevt\MageHammer\Model\SalesOrder\MarkRefunded\OrderLocator;
use Barrydevt\MageHammer\Model\SalesOrder\MarkRefunded\RefundApplier;
use Barrydevt\MageHammer\Model\SalesOrder\MarkRefunded\RefundCalculator;
use Barrydevt\MageHammer\Model\SalesOrder\MarkRefunded\RefundGuard;
use Barrydevt\MageHammer\Model\SalesOrder\MarkRefunded\RefundValues;
use Barrydevt\MageHammer\Test\Unit\ModelMockTrait;
use Magento\Framework\App\State;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class MarkRefundedTest extends TestCase
{
    use ModelMockTrait;

    /** @var OrderLocator&MockObject */
    private OrderLocator $locator;

    /** @var RefundGuard&MockObject */
    private RefundGuard $guard;

    /** @var RefundCalculator&MockObject */
    private RefundCalculator $calculator;

    /** @var RefundApplier&MockObject */
    private RefundApplier $applier;

    private CommandTester $tester;

    private Order $order;

    protected function setUp(): void
    {
        $state = $this->createMock(State::class);
        $state->method('emulateAreaCode')->willReturnCallback(fn ($area, $callback, $args = []) => $callback(...$args));

        $this->locator = $this->createMock(OrderLocator::class);
        $this->guard = $this->createMock(RefundGuard::class);
        $this->calculator = $this->createMock(RefundCalculator::class);
        $this->applier = $this->createMock(RefundApplier::class);

        $this->order = $this->makeOrder(['entity_id' => 5, 'increment_id' => '100', 'state' => 'complete']);
        $this->locator->method('getCreditmemos')->willReturn([]);

        $this->tester = new CommandTester(
            new MarkRefunded($state, $this->locator, $this->guard, $this->calculator, $this->applier)
        );
    }

    private function givenOrders(Order ...$orders): void
    {
        $this->locator->method('findByIncrementId')->with('100')->willReturn($orders);
    }

    private function givenValues(bool $coversFullAmount = true, string $source = RefundValues::SOURCE_CREDITMEMO): RefundValues
    {
        $values = new RefundValues(
            $source,
            ['total_refunded' => 50.0],
            [],
            ['amount_refunded' => 50.0],
            $source === RefundValues::SOURCE_CREDITMEMO ? ['000000001'] : [],
            $coversFullAmount
        );
        $this->calculator->method('calculate')->willReturn($values);

        return $values;
    }

    public function testRefusesWhenOrderNotFound(): void
    {
        $this->givenOrders();
        $this->applier->expects($this->never())->method('apply');

        $status = $this->tester->execute(['--order' => '100']);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('No order found with increment ID 100.', $this->tester->getDisplay());
    }

    public function testAsksWhichOrderWhenIncrementIdMatchesSeveral(): void
    {
        $other = $this->makeOrder(['entity_id' => 6, 'increment_id' => '100', 'state' => 'complete']);
        $this->givenOrders($this->order, $other);
        $this->givenValues();
        $this->guard->expects($this->once())->method('check')->with($other)->willReturn(null);
        $this->tester->setInputs(['1', '', 'yes']);

        $this->tester->execute(['--order' => '100']);
    }

    public function testGuardRefusalChangesNothing(): void
    {
        $this->givenOrders($this->order);
        $this->guard->method('check')->willReturn('Order #100 is cancelled.');
        $this->applier->expects($this->never())->method('apply');

        $status = $this->tester->execute(['--order' => '100']);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('Order #100 is cancelled.', $this->tester->getDisplay());
    }

    public function testNonInteractiveWithoutYesChangesNothing(): void
    {
        $this->givenOrders($this->order);
        $this->givenValues();
        $this->applier->expects($this->never())->method('apply');

        $status = $this->tester->execute(['--order' => '100', '--no-close' => true], ['interactive' => false]);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('Pass --yes', $this->tester->getDisplay());
    }

    public function testYesAppliesWithoutConfirmation(): void
    {
        $this->givenOrders($this->order);
        $values = $this->givenValues();
        $this->applier->expects($this->once())->method('apply')->with($this->order, $values, true);

        $status = $this->tester->execute(
            ['--order' => '100', '--close' => true, '--yes' => true],
            ['interactive' => false]
        );

        $this->assertSame(0, $status);
        $this->assertStringContainsString('Order #100 updated.', $this->tester->getDisplay());
    }

    /**
     * @dataProvider closeDefaults
     */
    public function testCloseDefaultsToCoversFullAmount(bool $coversFullAmount): void
    {
        $this->givenOrders($this->order);
        $values = $this->givenValues($coversFullAmount);
        $this->applier->expects($this->once())->method('apply')->with($this->order, $values, $coversFullAmount);
        $this->tester->setInputs(['', 'yes']);

        $this->tester->execute(['--order' => '100']);
    }

    public function closeDefaults(): array
    {
        return ['full refund closes' => [true], 'partial refund stays open' => [false]];
    }

    public function testDeclinedConfirmationChangesNothing(): void
    {
        $this->givenOrders($this->order);
        $this->givenValues();
        $this->applier->expects($this->never())->method('apply');
        $this->tester->setInputs(['no', 'no']);

        $status = $this->tester->execute(['--order' => '100']);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('Aborted, nothing changed.', $this->tester->getDisplay());
    }

    public function testAlreadyClosedOrderSkipsClosePrompt(): void
    {
        $this->order->setState(Order::STATE_CLOSED);
        $this->givenOrders($this->order);
        $values = $this->givenValues();
        $this->applier->expects($this->once())->method('apply')->with($this->order, $values, false);
        $this->tester->setInputs(['yes']);

        $this->tester->execute(['--order' => '100']);

        $this->assertStringContainsString('Order is already closed.', $this->tester->getDisplay());
    }

    public function testCloseAndNoCloseTogetherIsAnError(): void
    {
        $status = $this->tester->execute(['--order' => '100', '--close' => true, '--no-close' => true]);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('Use either --close or --no-close, not both.', $this->tester->getDisplay());
    }

    public function testApplyFailureReportsErrorAndFails(): void
    {
        $this->givenOrders($this->order);
        $this->givenValues();
        $this->applier->method('apply')->willThrowException(new \RuntimeException('DB down'));

        $status = $this->tester->execute(['--order' => '100', '--close' => true, '--yes' => true]);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('Nothing changed: DB down', $this->tester->getDisplay());
    }

    public function testFullSourceSaysNoCreditMemoWillBeCreated(): void
    {
        $this->givenOrders($this->order);
        $this->givenValues(true, RefundValues::SOURCE_FULL);

        $this->tester->execute(['--order' => '100', '--close' => true, '--yes' => true]);

        $this->assertStringContainsString('No credit memo will be created.', $this->tester->getDisplay());
    }
}
