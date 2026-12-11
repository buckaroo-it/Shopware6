<?php

declare(strict_types=1);

namespace Buckaroo\Shopware6\Service;

use Buckaroo\Shopware6\Helpers\CheckoutHelper;
use Shopware\Core\Framework\Context;
use Symfony\Component\Lock\LockFactory;

/**
 * Books a successful refund push on the order transaction: adds the refunded amount to the
 * refunded total and moves the payment to refunded or partially refunded.
 *
 * A payment that consists of several parts (a gift card and iDEAL) is refunded per part,
 * and Buckaroo sends the refund pushes of the parts within milliseconds of each other. The
 * total is therefore read, added to and written back while the order transaction is
 * locked, so every part is counted.
 */
class RefundPushService
{
    public const LOCK_PREFIX = 'buckaroo-refund-push-';

    private const LOCK_TTL = 30;

    public function __construct(
        private readonly TransactionService $transactionService,
        private readonly StateTransitionService $stateTransitionService,
        private readonly CheckoutHelper $checkoutHelper,
        private readonly LockFactory $lockFactory
    ) {
    }

    /**
     * @return string the payment status set: 'refunded' or 'partial_refunded'
     */
    public function registerRefund(
        string $orderTransactionId,
        float $amountCredit,
        float $orderTotal,
        Context $context
    ): string {
        return $this->whileLocked($orderTransactionId, function () use (
            $orderTransactionId,
            $amountCredit,
            $orderTotal,
            $context
        ): string {
            $orderTransaction = $this->transactionService->getOrderTransactionById($context, $orderTransactionId);
            if ($orderTransaction === null) {
                throw new \InvalidArgumentException('Order transaction not found.');
            }

            $customFields = $orderTransaction->getCustomFields() ?? [];
            $alreadyRefunded = 0.0;
            if (!empty($customFields['alreadyRefunded']) && is_numeric($customFields['alreadyRefunded'])) {
                $alreadyRefunded = (float) $customFields['alreadyRefunded'];
            }

            $refundedTotal = $amountCredit + $alreadyRefunded;
            $status = $this->checkoutHelper->areEqualAmounts($refundedTotal, $orderTotal)
                ? 'refunded'
                : 'partial_refunded';

            $this->transactionService->saveTransactionData(
                $orderTransactionId,
                $context,
                [$status => 1, 'alreadyRefunded' => $refundedTotal]
            );

            $this->stateTransitionService->transitionPaymentState($status, $orderTransactionId, $context);

            return $status;
        });
    }

    /**
     * Merge data into the custom fields of the order transaction while no refund push is
     * being booked on it. Used by the admin refund, whose pushes arrive while it runs: an
     * unlocked save could write back a refunded total read before a push updated it.
     *
     * @param array<mixed> $data
     */
    public function saveTransactionData(string $orderTransactionId, Context $context, array $data): void
    {
        $this->whileLocked($orderTransactionId, function () use ($orderTransactionId, $context, $data): void {
            $this->transactionService->saveTransactionData($orderTransactionId, $context, $data);
        });
    }

    /**
     * @template T
     *
     * @param \Closure(): T $callback
     *
     * @return T
     */
    private function whileLocked(string $orderTransactionId, \Closure $callback): mixed
    {
        $lock = $this->lockFactory->createLock(self::LOCK_PREFIX . $orderTransactionId, self::LOCK_TTL);
        $lock->acquire(true);

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }
}
