<?php

declare(strict_types=1);

namespace Buckaroo\Shopware6\Tests\Unit\Service;

use Buckaroo\Shopware6\Helpers\CheckoutHelper;
use Buckaroo\Shopware6\Service\RefundPushService;
use Buckaroo\Shopware6\Service\StateTransitionService;
use Buckaroo\Shopware6\Service\TransactionService;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Framework\Context;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * A group payment (gift card + iDEAL) is refunded in parts, and Buckaroo sends one refund
 * push per part, often within milliseconds of each other. Every part must be added to the
 * refunded total of the order transaction, and the order is refunded once the parts add
 * up to the order total.
 */
class RefundPushServiceTest extends TestCase
{
    private const TRANSACTION_ID = 'order-transaction-id';

    /** @var array<string, mixed> */
    private array $customFields = [];

    /** @var array<int, string> */
    private array $transitions = [];

    private LockFactory $lockFactory;

    protected function setUp(): void
    {
        $this->customFields = [];
        $this->transitions = [];
        $this->lockFactory = new LockFactory(new InMemoryStore());
    }

    public function testAllRefundedPartsMakeTheOrderRefunded(): void
    {
        $service = $this->service();

        $giftcardPart = $service->registerRefund(self::TRANSACTION_ID, 10.00, 19.99, $this->context());
        $idealPart = $service->registerRefund(self::TRANSACTION_ID, 9.99, 19.99, $this->context());

        $this->assertSame('partial_refunded', $giftcardPart);
        $this->assertSame('refunded', $idealPart);

        $this->assertEqualsWithDelta(19.99, $this->customFields['alreadyRefunded'], 0.00001);
        $this->assertSame(1, $this->customFields['refunded']);
        $this->assertSame(['partial_refunded', 'refunded'], $this->transitions);
    }

    public function testPartOfTheOrderTotalMakesTheOrderPartiallyRefunded(): void
    {
        $this->customFields = ['alreadyPaid' => 19.99];

        $status = $this->service()->registerRefund(self::TRANSACTION_ID, 10.00, 19.99, $this->context());

        $this->assertSame('partial_refunded', $status);
        $this->assertEqualsWithDelta(10.00, $this->customFields['alreadyRefunded'], 0.00001);
        $this->assertSame(19.99, $this->customFields['alreadyPaid'], 'other custom fields are kept');
        $this->assertSame(['partial_refunded'], $this->transitions);
    }

    /**
     * The refunded total is read, added to and written back while the order transaction is
     * locked, so a refund push for another part of the same payment waits instead of
     * reading the total before this one is written.
     */
    public function testRefundedTotalIsUpdatedWhileTheOrderTransactionIsLocked(): void
    {
        $lockedDuringRead = null;
        $lockedDuringWrite = null;
        $lockedDuringTransition = null;

        $service = $this->service(
            onRead: function () use (&$lockedDuringRead): void {
                $lockedDuringRead = $this->isLocked();
            },
            onWrite: function () use (&$lockedDuringWrite): void {
                $lockedDuringWrite = $this->isLocked();
            },
            onTransition: function () use (&$lockedDuringTransition): void {
                $lockedDuringTransition = $this->isLocked();
            }
        );

        $service->registerRefund(self::TRANSACTION_ID, 10.00, 19.99, $this->context());

        $this->assertTrue($lockedDuringRead, 'the refunded total is read under the lock');
        $this->assertTrue($lockedDuringWrite, 'the refunded total is written under the lock');
        $this->assertTrue($lockedDuringTransition, 'the payment state is changed under the lock');
        $this->assertFalse($this->isLocked(), 'the lock is released afterwards');
    }

    public function testLockIsReleasedWhenSavingFails(): void
    {
        $service = $this->service(onWrite: static function (): void {
            throw new \RuntimeException('database gone');
        });

        try {
            $service->registerRefund(self::TRANSACTION_ID, 10.00, 19.99, $this->context());
            $this->fail('the failure must reach the push controller, so Buckaroo resends the push');
        } catch (\RuntimeException $exception) {
            $this->assertSame('database gone', $exception->getMessage());
        }

        $this->assertFalse($this->isLocked());
    }

    public function testMissingOrderTransactionIsReported(): void
    {
        $transactionService = $this->createMock(TransactionService::class);
        $transactionService->method('getOrderTransactionById')->willReturn(null);
        $transactionService->expects($this->never())->method('saveTransactionData');

        $service = new RefundPushService(
            $transactionService,
            $this->createMock(StateTransitionService::class),
            $this->checkoutHelper(),
            $this->lockFactory
        );

        $this->expectException(\InvalidArgumentException::class);

        $service->registerRefund(self::TRANSACTION_ID, 10.00, 19.99, $this->context());
    }

    /**
     * The admin refund saves the refund status on the order transaction while the refund
     * pushes of the same payment come in. It writes the custom fields under the same lock,
     * so it cannot write back a refunded total read before a push updated it.
     */
    public function testCustomFieldsAreSavedWhileTheOrderTransactionIsLocked(): void
    {
        $this->customFields = ['alreadyRefunded' => 10.00];
        $lockedDuringWrite = null;

        $service = $this->service(onWrite: function () use (&$lockedDuringWrite): void {
            $lockedDuringWrite = $this->isLocked();
        });

        $service->saveTransactionData(self::TRANSACTION_ID, $this->context(), ['partial_refunded' => 1]);

        $this->assertTrue($lockedDuringWrite);
        $this->assertFalse($this->isLocked(), 'the lock is released afterwards');
        $this->assertSame(['alreadyRefunded' => 10.00, 'partial_refunded' => 1], $this->customFields);
    }

    private function isLocked(): bool
    {
        $lock = $this->lockFactory->createLock(RefundPushService::LOCK_PREFIX . self::TRANSACTION_ID);
        if (!$lock->acquire(false)) {
            return true;
        }
        $lock->release();

        return false;
    }

    private function service(
        ?\Closure $onRead = null,
        ?\Closure $onWrite = null,
        ?\Closure $onTransition = null
    ): RefundPushService {
        $transactionService = $this->createMock(TransactionService::class);
        $transactionService->method('getOrderTransactionById')
            ->with($this->isInstanceOf(Context::class), self::TRANSACTION_ID)
            ->willReturnCallback(function () use ($onRead): OrderTransactionEntity {
                if ($onRead !== null) {
                    $onRead();
                }
                $orderTransaction = new OrderTransactionEntity();
                $orderTransaction->setId(self::TRANSACTION_ID);
                $orderTransaction->setCustomFields($this->customFields);

                return $orderTransaction;
            });
        $transactionService->method('saveTransactionData')
            ->willReturnCallback(function (string $id, Context $context, array $data) use ($onWrite): void {
                $this->assertSame(self::TRANSACTION_ID, $id);
                if ($onWrite !== null) {
                    $onWrite();
                }
                $this->customFields = array_merge($this->customFields, $data);
            });

        $stateTransitionService = $this->createMock(StateTransitionService::class);
        $stateTransitionService->method('transitionPaymentState')
            ->willReturnCallback(function (string $status, string $id) use ($onTransition): void {
                $this->assertSame(self::TRANSACTION_ID, $id);
                if ($onTransition !== null) {
                    $onTransition();
                }
                $this->transitions[] = $status;
            });

        return new RefundPushService(
            $transactionService,
            $stateTransitionService,
            $this->checkoutHelper(),
            $this->lockFactory
        );
    }

    private function checkoutHelper(): CheckoutHelper
    {
        $checkoutHelper = $this->createMock(CheckoutHelper::class);
        $checkoutHelper->method('areEqualAmounts')->willReturnCallback(
            static fn ($a, $b): bool => abs((float) $a - (float) $b) < 0.00001
        );

        return $checkoutHelper;
    }

    private function context(): Context
    {
        return Context::createDefaultContext();
    }
}
