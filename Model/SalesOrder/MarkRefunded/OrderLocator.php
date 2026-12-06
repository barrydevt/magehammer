<?php
declare(strict_types=1);

namespace Barrydevt\MageHammer\Model\SalesOrder\MarkRefunded;

use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;

/**
 * Loads orders by increment ID, plus their credit memos.
 */
class OrderLocator
{
    /**
     * @param OrderRepositoryInterface $orderRepository
     * @param SearchCriteriaBuilder $searchCriteriaBuilder
     */
    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder
    ) {
    }

    /**
     * Find every order with this increment ID; there can be one per store.
     *
     * @param string $incrementId
     * @return Order[]
     */
    public function findByIncrementId(string $incrementId): array
    {
        $criteria = $this->searchCriteriaBuilder->addFilter('increment_id', $incrementId)->create();

        return array_values($this->orderRepository->getList($criteria)->getItems());
    }

    /**
     * Get all of the order's credit memos, in any state.
     *
     * @param Order $order
     * @return Creditmemo[]
     */
    public function getCreditmemos(Order $order): array
    {
        return array_values($order->getCreditmemosCollection()->getItems());
    }
}
