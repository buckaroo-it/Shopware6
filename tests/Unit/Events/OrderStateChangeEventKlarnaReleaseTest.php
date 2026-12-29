<?php

declare(strict_types=1);

namespace Buckaroo\Shopware6\Tests\Unit\Events;

use Buckaroo\Shopware6\Events\OrderStateChangeEvent;
use Buckaroo\Shopware6\Service\CaptureService;
use Buckaroo\Shopware6\Service\InvoiceService;
use Buckaroo\Shopware6\Service\KlarnaMorService;
use Buckaroo\Shopware6\Service\NotificationServiceFactory;
use Buckaroo\Shopware6\Service\OrderService;
use Buckaroo\Shopware6\Service\SettingsService;
use Buckaroo\Shopware6\Service\StateTransitionService;
use Buckaroo\Shopware6\Service\TransactionService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;

/**
 * The automatic release of a Klarna (MoR) reservation when the order is cancelled.
 */
class OrderStateChangeEventKlarnaReleaseTest extends TestCase
{
    private const ORDER_ID = 'order-id';

    /**
     * A Reserve push that arrived after the payment was cancelled stores only the
     * reservation key. The payment method of the transaction still identifies the
     * payment as Klarna (MoR), so the reservation is released.
     *
     * @dataProvider releasedVariants
     *
     * @param array<string, mixed> $customFields
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('releasedVariants')]
    public function testReservationIsReleased(array $customFields, string $transactionState): void
    {
        $klarnaMorService = $this->createMock(KlarnaMorService::class);
        $klarnaMorService->expects($this->once())
            ->method('execute')
            ->with(
                $this->anything(),
                $this->isInstanceOf(OrderEntity::class),
                $this->isInstanceOf(Context::class),
                KlarnaMorService::ACTION_CANCEL_RESERVATION
            )
            ->willReturn(['status' => false, 'message' => 'not sent in test']);

        $this->subject($customFields, $transactionState, $klarnaMorService)
            ->cancelKlarnaMorReservation(self::ORDER_ID, Context::createDefaultContext());
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function releasedVariants(): array
    {
        return [
            'method stored by the push' => [
                ['brqPaymentMethod' => 'klarna', 'serviceName' => 'klarna', 'dataRequestKey' => 'DR-1'],
                'authorized',
            ],
            'only the key stored, payment cancelled' => [
                ['serviceName' => 'klarna', 'dataRequestKey' => 'DR-1'],
                'cancelled',
            ],
        ];
    }

    /**
     * @dataProvider notReleasedVariants
     *
     * @param array<string, mixed> $customFields
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('notReleasedVariants')]
    public function testReservationIsNotReleased(array $customFields): void
    {
        $klarnaMorService = $this->createMock(KlarnaMorService::class);
        $klarnaMorService->expects($this->never())->method('execute');

        $this->subject($customFields, 'cancelled', $klarnaMorService)
            ->cancelKlarnaMorReservation(self::ORDER_ID, Context::createDefaultContext());
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function notReleasedVariants(): array
    {
        return [
            'another payment method' => [['serviceName' => 'ideal', 'dataRequestKey' => 'DR-1']],
            'Klarna KP' => [['serviceName' => 'klarnakp', 'dataRequestKey' => 'DR-1']],
            'push stored another method' => [
                ['brqPaymentMethod' => 'ideal', 'serviceName' => 'klarna', 'dataRequestKey' => 'DR-1'],
            ],
            'no key' => [['serviceName' => 'klarna']],
        ];
    }

    /**
     * @param array<string, mixed> $customFields
     */
    private function subject(
        array $customFields,
        string $transactionState,
        KlarnaMorService $klarnaMorService
    ): OrderStateChangeEvent {
        $state = new StateMachineStateEntity();
        $state->setId('state-id');
        $state->setTechnicalName($transactionState);

        $transaction = new OrderTransactionEntity();
        $transaction->setId('transaction-id');
        $transaction->setStateMachineState($state);

        $order = new OrderEntity();
        $order->setId(self::ORDER_ID);
        $order->setTransactions(new OrderTransactionCollection([$transaction]));

        $orderService = $this->createMock(OrderService::class);
        $orderService->method('getOrderById')->willReturn($order);

        $transactionService = $this->createMock(TransactionService::class);
        $transactionService->method('getCustomFields')->willReturn($customFields);

        $notificationServiceFactory = $this->createMock(NotificationServiceFactory::class);
        $notificationServiceFactory->method('getNotificationService')->willReturn(new \stdClass());

        return new OrderStateChangeEvent(
            $transactionService,
            $this->createMock(InvoiceService::class),
            $this->createMock(SettingsService::class),
            $orderService,
            $this->createMock(LoggerInterface::class),
            $this->createMock(CaptureService::class),
            $notificationServiceFactory,
            $klarnaMorService,
            $this->createMock(StateTransitionService::class)
        );
    }
}
