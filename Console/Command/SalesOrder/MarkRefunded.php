<?php
declare(strict_types=1);

namespace Barrydevt\MageHammer\Console\Command\SalesOrder;

use Barrydevt\MageHammer\Model\SalesOrder\MarkRefunded\OrderLocator;
use Barrydevt\MageHammer\Model\SalesOrder\MarkRefunded\RefundApplier;
use Barrydevt\MageHammer\Model\SalesOrder\MarkRefunded\RefundCalculator;
use Barrydevt\MageHammer\Model\SalesOrder\MarkRefunded\RefundGuard;
use Barrydevt\MageHammer\Model\SalesOrder\MarkRefunded\RefundValues;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Sales\Model\Order;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Writes missing refund values onto a sales order whose refund never reached it.
 *
 * Only the order, its items and its payment record change: no credit memo is created and no money moves.
 */
class MarkRefunded extends Command
{
    private const OPTION_ORDER = 'order';
    private const OPTION_CLOSE = 'close';
    private const OPTION_NO_CLOSE = 'no-close';
    private const OPTION_YES = 'yes';

    /**
     * @param State $appState
     * @param OrderLocator $orderLocator
     * @param RefundGuard $guard
     * @param RefundCalculator $calculator
     * @param RefundApplier $applier
     */
    public function __construct(
        private readonly State $appState,
        private readonly OrderLocator $orderLocator,
        private readonly RefundGuard $guard,
        private readonly RefundCalculator $calculator,
        private readonly RefundApplier $applier
    ) {
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('hammer:sales-order:mark-refunded')
            ->setDescription('Write missing refund values onto a sales order (never creates a credit memo)')
            ->addOption(self::OPTION_ORDER, null, InputOption::VALUE_REQUIRED, 'Order increment ID')
            ->addOption(self::OPTION_CLOSE, null, InputOption::VALUE_NONE, 'Close the order')
            ->addOption(self::OPTION_NO_CLOSE, null, InputOption::VALUE_NONE, 'Leave the order state as it is')
            ->addOption(self::OPTION_YES, null, InputOption::VALUE_NONE, 'Apply without the final confirmation');
    }

    /**
     * @inheritdoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->appState->emulateAreaCode(
            Area::AREA_ADMINHTML,
            fn () => $this->process($input, new SymfonyStyle($input, $output))
        );
    }

    /**
     * Run the command's steps, returning the exit code.
     *
     * @param InputInterface $input
     * @param SymfonyStyle $io
     * @return int
     */
    private function process(InputInterface $input, SymfonyStyle $io): int
    {
        if ($input->getOption(self::OPTION_CLOSE) && $input->getOption(self::OPTION_NO_CLOSE)) {
            $io->error('Use either --close or --no-close, not both.');
            return Command::FAILURE;
        }

        $order = $this->resolveOrder($input, $io);
        if (!$order) {
            return Command::FAILURE;
        }

        $creditmemos = $this->orderLocator->getCreditmemos($order);
        $refusal = $this->guard->check($order, $creditmemos);
        if ($refusal) {
            $io->warning($refusal);
            return Command::FAILURE;
        }

        $values = $this->calculator->calculate($order, $creditmemos);
        $this->preview($io, $order, $values);
        $close = $this->resolveClose($input, $io, $order, $values);

        if (!$input->getOption(self::OPTION_YES)) {
            if (!$input->isInteractive()) {
                $io->error('Nothing changed. Pass --yes to apply changes non-interactively.');
                return Command::FAILURE;
            }
            if (!$io->confirm('Apply these changes?', false)) {
                $io->warning('Aborted, nothing changed.');
                return Command::FAILURE;
            }
        }

        try {
            $this->applier->apply($order, $values, $close);
        } catch (\Throwable $e) {
            $io->error('Nothing changed: ' . $e->getMessage());
            return Command::FAILURE;
        }

        $io->success(sprintf('Order #%s updated.', $order->getIncrementId()));
        return Command::SUCCESS;
    }

    /**
     * Find the order from the option or a prompt, asking which one when the increment ID is shared across stores.
     *
     * @param InputInterface $input
     * @param SymfonyStyle $io
     * @return Order|null
     */
    private function resolveOrder(InputInterface $input, SymfonyStyle $io): ?Order
    {
        $incrementId = $input->getOption(self::OPTION_ORDER);
        if (!$incrementId) {
            if (!$input->isInteractive()) {
                $io->error('Pass --order when running non-interactively.');
                return null;
            }
            $incrementId = $io->ask('Order increment ID', null, function ($answer) {
                if (!trim((string) $answer)) {
                    throw new \RuntimeException('Enter an order increment ID.');
                }
                return trim($answer);
            });
        }

        $orders = $this->orderLocator->findByIncrementId($incrementId);
        if (!$orders) {
            $io->error(sprintf('No order found with increment ID %s.', $incrementId));
            return null;
        }
        if (count($orders) === 1) {
            return $orders[0];
        }
        if (!$input->isInteractive()) {
            $io->error(sprintf(
                'Increment ID %s matches %d orders; run interactively to choose.',
                $incrementId,
                count($orders)
            ));
            return null;
        }

        $byLabel = [];
        foreach ($orders as $order) {
            $byLabel[sprintf('#%s (%s)', $order->getEntityId(), $order->getStoreName())] = $order;
        }
        $label = $io->choice(
            sprintf('Increment ID %s matches several orders. Which one?', $incrementId),
            array_keys($byLabel)
        );

        return $byLabel[$label];
    }

    /**
     * Show where the figures come from and how the order will change.
     *
     * @param SymfonyStyle $io
     * @param Order $order
     * @param RefundValues $values
     * @return void
     */
    private function preview(SymfonyStyle $io, Order $order, RefundValues $values): void
    {
        $io->text($values->source === RefundValues::SOURCE_CREDITMEMO
            ? sprintf(
                'Found %d refunded credit memo(s) (#%s): using their totals.',
                count($values->creditmemoIncrementIds),
                implode(', #', $values->creditmemoIncrementIds)
            )
            : 'No credit memo on this order: marking the full paid amount as refunded. '
                . 'No credit memo will be created.');

        $rows = [];
        foreach ($values->orderFields as $field => $value) {
            $rows[] = [$field, sprintf('%.2f', $order->getData($field)), sprintf('%.2f', $value)];
        }
        $io->table(['Field', 'Current', 'New'], $rows);

        $itemRows = [];
        foreach ($order->getAllItems() as $item) {
            $fields = $values->itemFields[$item->getItemId()] ?? null;
            if ($fields) {
                $itemRows[] = [
                    $item->getSku(),
                    $fields['qty_refunded'] ?? 0,
                    sprintf('%.2f', $fields['amount_refunded'] ?? 0),
                ];
            }
        }
        if ($itemRows) {
            $io->table(['Item', 'Qty refunded', 'Amount refunded'], $itemRows);
        }

        if ($values->mismatch !== null) {
            $io->warning(sprintf('Refund parts differ from the amount paid by %.2f.', $values->mismatch));
        }
    }

    /**
     * Decide whether to close the order, from the options or a prompt defaulting to whether the refund is full.
     *
     * @param InputInterface $input
     * @param SymfonyStyle $io
     * @param Order $order
     * @param RefundValues $values
     * @return bool
     */
    private function resolveClose(InputInterface $input, SymfonyStyle $io, Order $order, RefundValues $values): bool
    {
        if ($order->getState() === Order::STATE_CLOSED) {
            $io->note('Order is already closed.');
            return false;
        }
        if ($input->getOption(self::OPTION_CLOSE)) {
            return true;
        }
        if ($input->getOption(self::OPTION_NO_CLOSE)) {
            return false;
        }

        return $io->confirm('Close the order?', $values->coversFullAmount);
    }
}
