<?php

declare(strict_types=1);

namespace Buckaroo\Shopware6\Tests\Unit\Storefront\Controller;

use Buckaroo\Shopware6\Entity\IdealQrOrder\IdealQrOrderRepository;
use Buckaroo\Shopware6\Helpers\CheckoutHelper;
use Buckaroo\Shopware6\Service\CustomerService;
use Buckaroo\Shopware6\Service\InvoiceService;
use Buckaroo\Shopware6\Service\OrderService;
use Buckaroo\Shopware6\Service\ProcessedPushService;
use Buckaroo\Shopware6\Service\RefundPushService;
use Buckaroo\Shopware6\Service\SignatureValidationService;
use Buckaroo\Shopware6\Service\StateTransitionService;
use Buckaroo\Shopware6\Service\TransactionService;
use Buckaroo\Shopware6\Storefront\Controller\PushController;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Cancelling an uncaptured Klarna (MoR) order releases the reservation, and Buckaroo confirms
 * that with a push. The push leaves the cancelled order and the payment as they are.
 */
class PushControllerKlarnaCancelReservationTest extends TestCase
{
    private const TRANSACTION_ID = 'order-transaction-id';

    private const SALES_CHANNEL_ID = 'sales-channel-id';

    /**
     * @dataProvider actionFields
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('actionFields')]
    public function testCancelReservationPushKeepsTheOrderCancelled(string $field, string $action): void
    {
        $transactionService = $this->transactionService([]);
        $transactionService->expects($this->once())
            ->method('saveTransactionData')
            ->with(self::TRANSACTION_ID, $this->isInstanceOf(Context::class), ['reservationCancelled' => true]);

        $response = $this->handlePush(
            $this->pushData([$field => $action]),
            $transactionService,
            $this->untouchedStates()
        );

        $this->assertSame(
            ['status' => true, 'message' => 'buckaroo.messages.skippedPush'],
            $this->decode($response)
        );
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function actionFields(): array
    {
        return [
            'brq_action' => ['brq_action', 'CancelReservation'],
            'brq_actioncode' => ['brq_actioncode', 'CancelReservation'],
            'other case' => ['BRQ_ACTION', 'cancelreservation'],
        ];
    }

    /**
     * Without an action code the push is still recognised once the plugin released the reservation.
     */
    public function testPushAfterTheReservationWasReleasedKeepsTheOrderCancelled(): void
    {
        $transactionService = $this->transactionService(
            ['reservationCancelled' => true, 'dataRequestKey' => 'DR-1']
        );
        $transactionService->expects($this->once())
            ->method('saveTransactionData')
            ->with(self::TRANSACTION_ID, $this->isInstanceOf(Context::class), ['reservationCancelled' => true]);

        $response = $this->handlePush($this->pushData(), $transactionService, $this->untouchedStates());

        $this->assertSame(
            ['status' => true, 'message' => 'buckaroo.messages.skippedPush'],
            $this->decode($response)
        );
    }

    public function testFailedCancelReservationPushChangesNothing(): void
    {
        $transactionService = $this->transactionService([]);
        $transactionService->expects($this->never())->method('saveTransactionData');

        $response = $this->handlePush(
            $this->pushData(['brq_action' => 'CancelReservation', 'brq_statuscode' => '490']),
            $transactionService,
            $this->untouchedStates()
        );

        $this->assertSame(
            ['status' => true, 'message' => 'buckaroo.messages.skippedPush'],
            $this->decode($response)
        );
    }

    /**
     * The capture (Pay) push of an authorized reservation is still recorded as a capture.
     */
    public function testPayPushStillRecordsTheCapture(): void
    {
        $transactionService = $this->transactionService(['dataRequestKey' => 'DR-1']);
        $transactionService->expects($this->atLeastOnce())
            ->method('saveTransactionData')
            ->with(
                self::TRANSACTION_ID,
                $this->isInstanceOf(Context::class),
                $this->callback(static fn (array $data): bool => ($data['captured'] ?? null) === 1)
            );

        $stateTransitionService = $this->createMock(StateTransitionService::class);
        $stateTransitionService->method('isOrderState')->willReturn(false);
        $stateTransitionService->method('isTransitionPaymentState')->willReturn(false);
        $stateTransitionService->method('canTransitionStatus')->willReturnCallback(
            static fn (string $transition): bool => $transition !== 'authorize'
        );

        $response = $this->handlePush(
            $this->pushData(['brq_action' => 'Pay']),
            $transactionService,
            $stateTransitionService
        );

        $this->assertSame(
            ['status' => true, 'message' => 'buckaroo.messages.paymentUpdated'],
            $this->decode($response)
        );
    }

    /**
     * A Reserve, UpdateReservation, ExtendReservation or AddShippingInfo push for a
     * reservation that is already authorized is not its capture: the payment stays
     * authorized and is not recorded as captured.
     *
     * @dataProvider reservePushVariants
     *
     * @param array<string, string> $overrides
     * @param array<int, string>    $without
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('reservePushVariants')]
    public function testReservationPushForAnAuthorizedPaymentChangesNothing(array $overrides, array $without): void
    {
        $transactionService = $this->transactionService(['dataRequestKey' => 'DR-1', 'brqPaymentMethod' => 'klarna']);
        $transactionService->expects($this->never())->method('saveTransactionData');

        $response = $this->handlePush(
            $this->reservePushData($overrides, $without),
            $transactionService,
            $this->untouchedStates(true)
        );

        $this->assertSame(
            ['status' => true, 'message' => 'buckaroo.messages.skippedPush'],
            $this->decode($response)
        );
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: array<int, string>}>
     */
    public static function reservePushVariants(): array
    {
        return [
            'reserve push' => [[], []],
            'action in other case' => [['brq_actioncode' => 'reserve'], []],
            'without primary service' => [[], ['brq_primary_service']],
            'update reservation' => [['brq_actioncode' => 'UpdateReservation', 'brq_datarequest' => 'DR-UPDATE'], []],
            'extend reservation' => [['brq_actioncode' => 'ExtendReservation', 'brq_datarequest' => 'DR-EXTEND'], []],
            'add shipping info' => [['brq_actioncode' => 'AddShippingInfo', 'brq_datarequest' => 'DR-SHIPPING'], []],
            'action field brq_action' => [
                ['brq_action' => 'ExtendReservation', 'brq_datarequest' => 'DR-EXTEND'],
                ['brq_actioncode'],
            ],
        ];
    }

    /**
     * A Reserve push for a payment that failed or was cancelled before it could be
     * authorized leaves the payment as it is and stores the data request key, but not the
     * payment method, so capture on shipment does not send a Pay for it.
     */
    public function testReservePushForAPaymentThatCannotBeAuthorizedStoresTheKey(): void
    {
        $transactionService = $this->transactionService([]);
        $transactionService->expects($this->once())
            ->method('saveTransactionData')
            ->with(self::TRANSACTION_ID, $this->isInstanceOf(Context::class), ['dataRequestKey' => 'DR-RESERVE']);

        $response = $this->handlePush($this->reservePushData(), $transactionService, $this->untouchedStates());

        $this->assertSame(
            ['status' => true, 'message' => 'buckaroo.messages.skippedPush'],
            $this->decode($response)
        );
    }

    /**
     * A Reserve push for an authorized payment without a stored data request key (the
     * processing of the first Reserve push stopped after the payment was authorized)
     * stores the key and leaves the payment authorized.
     */
    public function testReservePushForAnAuthorizedPaymentWithoutKeyStoresTheKey(): void
    {
        $transactionService = $this->transactionService([]);
        $transactionService->expects($this->once())
            ->method('saveTransactionData')
            ->with(
                self::TRANSACTION_ID,
                $this->isInstanceOf(Context::class),
                ['dataRequestKey' => 'DR-RESERVE', 'brqPaymentMethod' => 'klarna']
            );

        $response = $this->handlePush($this->reservePushData(), $transactionService, $this->untouchedStates(true));

        $this->assertSame(
            ['status' => true, 'message' => 'buckaroo.messages.skippedPush'],
            $this->decode($response)
        );
    }

    /**
     * A stored data request key is kept, and only the Reserve push stores one.
     *
     * @dataProvider keptKeyVariants
     *
     * @param array<mixed>          $customFields
     * @param array<string, string> $overrides
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('keptKeyVariants')]
    public function testReservationPushForAPaymentThatCannotBeAuthorizedKeepsTheKey(
        array $customFields,
        array $overrides
    ): void {
        $transactionService = $this->transactionService($customFields);
        $transactionService->expects($this->never())->method('saveTransactionData');

        $response = $this->handlePush(
            $this->reservePushData($overrides),
            $transactionService,
            $this->untouchedStates()
        );

        $this->assertSame(
            ['status' => true, 'message' => 'buckaroo.messages.skippedPush'],
            $this->decode($response)
        );
    }

    /**
     * @return array<string, array{0: array<mixed>, 1: array<string, string>}>
     */
    public static function keptKeyVariants(): array
    {
        return [
            'key already stored' => [['dataRequestKey' => 'DR-1'], []],
            'extend reservation' => [[], ['brq_actioncode' => 'ExtendReservation', 'brq_datarequest' => 'DR-EXTEND']],
        ];
    }

    /**
     * The key is read from the transaction the push names. A key held by another
     * transaction of the order (an earlier attempt) does not stop it from being stored.
     */
    public function testReservePushStoresTheKeyWhenOnlyAnotherTransactionHoldsOne(): void
    {
        $transactionService = $this->transactionService([], ['dataRequestKey' => 'DR-OLD']);
        $transactionService->expects($this->once())
            ->method('saveTransactionData')
            ->with(
                self::TRANSACTION_ID,
                $this->isInstanceOf(Context::class),
                ['dataRequestKey' => 'DR-RESERVE', 'brqPaymentMethod' => 'klarna']
            );

        $response = $this->handlePush($this->reservePushData(), $transactionService, $this->untouchedStates(true));

        $this->assertSame(
            ['status' => true, 'message' => 'buckaroo.messages.skippedPush'],
            $this->decode($response)
        );
    }

    /**
     * A rejected follow-up action on an authorized reservation only concerns that action:
     * the payment stays authorized and the order is not cancelled.
     *
     * @dataProvider rejectedFollowUpVariants
     *
     * @param array<string, string> $overrides
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('rejectedFollowUpVariants')]
    public function testRejectedReservationFollowUpPushChangesNothing(array $overrides): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with($this->stringContains('reported a failure'));

        $transactionService = $this->transactionService(['dataRequestKey' => 'DR-1']);
        $transactionService->expects($this->never())->method('saveTransactionData');

        // An authorized payment can still move to failed, as in Shopware's state machine.
        $stateTransitionService = $this->createMock(StateTransitionService::class);
        $stateTransitionService->method('isOrderState')->willReturn(false);
        $stateTransitionService->method('isTransitionPaymentState')->willReturnCallback(
            static fn (array $states): bool => $states === ['authorize']
        );
        $stateTransitionService->method('canTransitionStatus')->willReturnCallback(
            static fn (string $transition): bool => $transition !== 'authorize'
        );
        $stateTransitionService->expects($this->never())->method('transitionPaymentState');
        $stateTransitionService->expects($this->never())->method('changeOrderStatus');

        $response = $this->handlePush(
            $this->reservePushData($overrides),
            $transactionService,
            $stateTransitionService,
            $logger
        );

        $this->assertSame(
            ['status' => true, 'message' => 'buckaroo.messages.skippedPush'],
            $this->decode($response)
        );
    }

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function rejectedFollowUpVariants(): array
    {
        return [
            'update reservation 490' => [
                ['brq_actioncode' => 'UpdateReservation', 'brq_datarequest' => 'DR-UPDATE', 'brq_statuscode' => '490'],
            ],
            'extend reservation 491' => [
                ['brq_actioncode' => 'ExtendReservation', 'brq_datarequest' => 'DR-EXTEND', 'brq_statuscode' => '491'],
            ],
            'add shipping info 492' => [
                ['brq_actioncode' => 'AddShippingInfo', 'brq_datarequest' => 'DR-SHIPPING', 'brq_statuscode' => '492'],
            ],
            'extend reservation 690' => [
                ['brq_actioncode' => 'ExtendReservation', 'brq_datarequest' => 'DR-EXTEND', 'brq_statuscode' => '690'],
            ],
            'update reservation 890' => [
                ['brq_actioncode' => 'UpdateReservation', 'brq_datarequest' => 'DR-UPDATE', 'brq_statuscode' => '890'],
            ],
            'add shipping info 891' => [
                ['brq_actioncode' => 'AddShippingInfo', 'brq_datarequest' => 'DR-SHIPPING', 'brq_statuscode' => '891'],
            ],
        ];
    }

    /**
     * An authorized transaction that already has its key but not its payment method gets
     * the payment method, and the key is kept.
     */
    public function testReservePushCompletesTheMissingPaymentMethodOfAnAuthorizedPayment(): void
    {
        $transactionService = $this->transactionService(['dataRequestKey' => 'DR-1']);
        $transactionService->expects($this->once())
            ->method('saveTransactionData')
            ->with(self::TRANSACTION_ID, $this->isInstanceOf(Context::class), ['brqPaymentMethod' => 'klarna']);

        $this->handlePush($this->reservePushData(), $transactionService, $this->untouchedStates(true));
    }

    /**
     * A pending follow-up push is not a rejection: no failure is logged and the payment
     * stays as it is.
     */
    public function testPendingReservationFollowUpPushIsNotLoggedAsAFailure(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        $transactionService = $this->transactionService(['dataRequestKey' => 'DR-1', 'brqPaymentMethod' => 'klarna']);
        $transactionService->expects($this->never())->method('saveTransactionData');

        $response = $this->handlePush(
            $this->reservePushData(
                ['brq_actioncode' => 'ExtendReservation', 'brq_datarequest' => 'DR-EXTEND', 'brq_statuscode' => '791']
            ),
            $transactionService,
            $this->untouchedStates(true),
            $logger
        );

        $this->assertSame(
            ['status' => true, 'message' => 'buckaroo.messages.skippedPush'],
            $this->decode($response)
        );
    }

    /**
     * A rejected Reserve is a failed payment and keeps the normal failure handling.
     */
    public function testRejectedReservePushIsNotSkipped(): void
    {
        // The payment is authorized already (authorize no longer available), so only the
        // Reserve exception keeps this push out of the reservation-push skip.
        $stateTransitionService = $this->createMock(StateTransitionService::class);
        $stateTransitionService->method('isOrderState')->willReturn(false);
        $stateTransitionService->method('isTransitionPaymentState')->willReturn(false);
        $stateTransitionService->method('canTransitionStatus')->willReturnCallback(
            static fn (string $transition): bool => $transition !== 'authorize'
        );
        $stateTransitionService->expects($this->once())
            ->method('transitionPaymentState')
            ->with('fail', self::TRANSACTION_ID, $this->isInstanceOf(Context::class));

        $response = $this->handlePush(
            $this->reservePushData(['brq_statuscode' => '490']),
            $this->transactionService([]),
            $stateTransitionService
        );

        $this->assertNotSame(
            ['status' => true, 'message' => 'buckaroo.messages.skippedPush'],
            $this->decode($response)
        );
    }

    /**
     * Klarna KP also reserves, but its pushes are handled as before.
     */
    public function testKlarnaKpReservePushIsNotSkipped(): void
    {
        $transactionService = $this->transactionService(['dataRequestKey' => 'DR-1']);
        $transactionService->expects($this->once())->method('saveTransactionData');

        $stateTransitionService = $this->createMock(StateTransitionService::class);
        $stateTransitionService->method('isOrderState')->willReturn(false);
        $stateTransitionService->method('isTransitionPaymentState')->willReturn(false);
        $stateTransitionService->method('canTransitionStatus')->willReturn(false);

        $response = $this->handlePush(
            $this->reservePushData(['brq_primary_service' => 'KlarnaKp']),
            $transactionService,
            $stateTransitionService
        );

        $this->assertSame(
            ['status' => true, 'message' => 'buckaroo.messages.paymentUpdated'],
            $this->decode($response)
        );
    }

    /**
     * The Reserve push of a new reservation still authorizes the payment and stores the
     * data request key, without recording a capture.
     */
    public function testReservePushForAnOpenPaymentAuthorizesIt(): void
    {
        $transactionService = $this->transactionService([]);
        $transactionService->expects($this->once())
            ->method('saveTransactionData')
            ->with(
                self::TRANSACTION_ID,
                $this->isInstanceOf(Context::class),
                $this->callback(static fn (array $data): bool => ($data['dataRequestKey'] ?? null) === 'DR-RESERVE'
                    && !array_key_exists('captured', $data))
            );

        $stateTransitionService = $this->createMock(StateTransitionService::class);
        $stateTransitionService->method('isOrderState')->willReturn(false);
        $stateTransitionService->method('isTransitionPaymentState')->willReturn(false);
        $stateTransitionService->method('canTransitionStatus')->willReturn(true);
        $stateTransitionService->expects($this->once())
            ->method('transitionPaymentState')
            ->with('authorize', self::TRANSACTION_ID, $this->isInstanceOf(Context::class));

        $response = $this->handlePush($this->reservePushData(), $transactionService, $stateTransitionService);

        $this->assertSame(
            ['status' => true, 'message' => 'buckaroo.messages.paymentUpdated'],
            $this->decode($response)
        );
    }

    /**
     * The fields of a Klarna (MoR) Reserve push: no mutation type and no transaction key.
     *
     * @param array<string, string> $overrides
     * @param array<int, string>    $without
     *
     * @return array<string, string>
     */
    private function reservePushData(array $overrides = [], array $without = []): array
    {
        $data = $overrides + [
            'ADD_orderId' => 'order-id',
            'ADD_orderTransactionId' => self::TRANSACTION_ID,
            'brq_actioncode' => 'Reserve',
            'brq_datarequest' => 'DR-RESERVE',
            'brq_invoicenumber' => 'INV-001',
            'brq_primary_service' => 'klarna',
            'brq_SERVICE_klarna_Country' => 'NL',
            'brq_SERVICE_klarna_PaymentMethod' => 'INVOICE',
            'brq_statuscode' => '190',
            'brq_statuscode_detail' => 'S990',
            'brq_statusmessage' => 'The request was successful.',
        ];

        return array_diff_key($data, array_flip($without));
    }

    /**
     * @param array<mixed> $customFields
     *
     * @return TransactionService&MockObject
     */
    private function transactionService(array $customFields, ?array $orderCustomFields = null)
    {
        $orderTransaction = new OrderTransactionEntity();
        $orderTransaction->setId(self::TRANSACTION_ID);
        $orderTransaction->setCustomFields($customFields);

        $transactionService = $this->createMock(TransactionService::class);
        $transactionService->method('getLastTransactionId')->willReturn(self::TRANSACTION_ID);
        $transactionService->method('getCustomFields')->willReturn($orderCustomFields ?? $customFields);
        $transactionService->method('getOrderTransactionById')->willReturn($orderTransaction);

        return $transactionService;
    }

    /**
     * Neither the order nor the payment may change state. The payment can no longer be
     * authorized: it is authorized already, or it failed or was cancelled.
     *
     * @return StateTransitionService&MockObject
     */
    private function untouchedStates(bool $authorized = false)
    {
        $stateTransitionService = $this->createMock(StateTransitionService::class);
        $stateTransitionService->method('isOrderState')->willReturn(true);
        $stateTransitionService->method('isTransitionPaymentState')->willReturnCallback(
            static fn (array $states): bool => $authorized && $states === ['authorize']
        );
        $stateTransitionService->method('canTransitionStatus')->willReturn(false);
        $stateTransitionService->expects($this->never())->method('changeOrderStatus');
        $stateTransitionService->expects($this->never())->method('changeDeliveryStatus');
        $stateTransitionService->expects($this->never())->method('transitionPaymentState');

        return $stateTransitionService;
    }

    private function order(): OrderEntity
    {
        $orderTransaction = new OrderTransactionEntity();
        $orderTransaction->setId(self::TRANSACTION_ID);

        $order = new OrderEntity();
        $order->setId('order-id');
        $order->setSalesChannelId(self::SALES_CHANNEL_ID);
        $order->setTransactions(new OrderTransactionCollection([$orderTransaction]));
        $order->setPrice(new CartPrice(
            10.0,
            10.0,
            10.0,
            new CalculatedTaxCollection(),
            new TaxRuleCollection(),
            CartPrice::TAX_STATE_GROSS
        ));

        return $order;
    }

    /**
     * @param array<string, string> $overrides
     *
     * @return array<string, string>
     */
    private function pushData(array $overrides = []): array
    {
        return $overrides + [
            'brq_statuscode' => '190',
            'brq_amount' => '10.00',
            'brq_invoicenumber' => 'INV-001',
            'brq_primary_service' => 'klarna',
            'brq_transaction_method' => 'klarna',
            'brq_mutationtype' => 'Processing',
            'brq_datarequest' => 'DR-2',
            'ADD_orderId' => 'order-id',
            'ADD_orderTransactionId' => self::TRANSACTION_ID,
        ];
    }

    /**
     * @param array<string, string> $postData
     */
    private function handlePush(
        array $postData,
        TransactionService $transactionService,
        StateTransitionService $stateTransitionService,
        ?LoggerInterface $logger = null
    ): JsonResponse {
        $signatureValidationService = $this->createMock(SignatureValidationService::class);
        $signatureValidationService->method('validateSignature')->willReturn(true);
        $signatureValidationService->method('getSignedPushData')->willReturn($postData);

        $processedPushService = $this->createMock(ProcessedPushService::class);
        $processedPushService->method('claim')->willReturn(true);

        $order = $this->order();
        $checkoutHelper = $this->createMock(CheckoutHelper::class);
        $checkoutHelper->method('getOrderById')->willReturn($order);
        $checkoutHelper->method('isTestEnvironment')->willReturn(true);

        $controller = new PushController(
            $signatureValidationService,
            $transactionService,
            $stateTransitionService,
            $this->createMock(InvoiceService::class),
            $checkoutHelper,
            $logger ?? $this->createMock(LoggerInterface::class),
            $this->createMock(EventDispatcherInterface::class),
            $this->createMock(IdealQrOrderRepository::class),
            $this->createMock(OrderService::class),
            $this->createMock(CustomerService::class),
            $processedPushService,
            $this->createMock(SalesChannelContextServiceInterface::class),
            $this->createMock(RefundPushService::class)
        );

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $container = new Container();
        $container->set('translator', $translator);
        $controller->setContainer($container);

        $salesChannelContext = $this->createMock(SalesChannelContext::class);
        $salesChannelContext->method('getSalesChannelId')->willReturn(self::SALES_CHANNEL_ID);
        $salesChannelContext->method('getContext')->willReturn(Context::createDefaultContext());

        return $controller->pushBuckaroo(new Request([], $postData), $salesChannelContext);
    }

    /**
     * @return array<mixed>
     */
    private function decode(JsonResponse $response): array
    {
        /** @var array<mixed> $decoded */
        $decoded = json_decode((string) $response->getContent(), true);

        return $decoded;
    }
}
