<?php

declare(strict_types=1);

namespace Buckaroo\Shopware6\Tests\Unit\Storefront\Controller;

use Buckaroo\Shopware6\Entity\IdealQrOrder\IdealQrOrderRepository;
use Buckaroo\Shopware6\Helpers\CheckoutHelper;
use Buckaroo\Shopware6\Service\CaptureService;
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
 * A capture made in Buckaroo Plaza reaches the shop as a push that carries no order or
 * transaction id of the shop (the order is found by its order number) and no primary service.
 * The shop records it like a capture made from the admin, so capture on shipment does not send
 * a second capture, and keeps it with the order so it can be refunded from the admin.
 */
class PushControllerCaptureFromPlazaTest extends TestCase
{
    private const ORDER_ID = 'order-id';

    private const TRANSACTION_ID = 'order-transaction-id';

    private const SALES_CHANNEL_ID = 'sales-channel-id';

    /**
     * @dataProvider paymentMethods
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('paymentMethods')]
    public function testCaptureOfAnAuthorizedPaymentIsRecordedAsCaptured(string $transactionMethod): void
    {
        $transactionService = $this->transactionService();
        $transactionService->expects($this->atLeastOnce())
            ->method('saveTransactionData')
            ->with(
                self::TRANSACTION_ID,
                $this->isInstanceOf(Context::class),
                $this->callback(static fn (array $data): bool => ($data['captured'] ?? null) === 1
                    && ($data[CaptureService::CAPTURE_INITIATED] ?? null) === 0)
            );

        $response = $this->handlePush(
            $this->pushData(['brq_transaction_method' => $transactionMethod]),
            $transactionService,
            $this->paymentState(true)
        );

        $this->assertSame(
            ['status' => true, 'message' => 'buckaroo.messages.paymentUpdated'],
            $this->decode($response)
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function paymentMethods(): array
    {
        return [
            'Riverty' => ['afterpay'],
            'Klarna (MoR)' => ['klarna'],
            'Wero' => ['wero'],
        ];
    }

    /**
     * The payment state transition runs flows and other subscribers, which can write the
     * order delivery again and so start capture on shipment. The capture must already be
     * recorded by then, otherwise a second capture is sent for the same payment.
     *
     * @dataProvider paymentMethods
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('paymentMethods')]
    public function testCaptureIsRecordedBeforeThePaymentStateChanges(string $transactionMethod): void
    {
        $calls = [];

        $transactionService = $this->transactionService();
        $transactionService->method('saveTransactionData')->willReturnCallback(
            static function (string $id, Context $context, array $data) use (&$calls): void {
                $calls[] = ['save', $data];
            }
        );

        $stateTransitionService = $this->paymentState(true);
        $stateTransitionService->method('transitionPaymentState')->willReturnCallback(
            static function () use (&$calls): void {
                $calls[] = ['transition', []];
            }
        );

        $this->handlePush(
            $this->pushData(['brq_transaction_method' => $transactionMethod]),
            $transactionService,
            $stateTransitionService
        );

        $this->assertNotEmpty($calls);
        $this->assertSame('save', $calls[0][0]);
        $this->assertSame(
            ['captured' => 1, CaptureService::CAPTURE_INITIATED => 0],
            $calls[0][1]
        );
        $transition = array_search(['transition', []], $calls, true);
        $this->assertIsInt($transition);

        // The rest of the payment data, alreadyPaid included, is saved only after the
        // transition, so a push retried after a failed transition does not count twice.
        foreach ($calls as $index => [$kind, $data]) {
            if ($kind === 'save' && array_key_exists('alreadyPaid', $data)) {
                $this->assertGreaterThan($transition, $index);
            }
        }
        $this->assertNotEmpty(array_filter(
            array_slice($calls, $transition + 1),
            static fn (array $call): bool => $call[0] === 'save' && array_key_exists('alreadyPaid', $call[1])
        ));
    }

    public function testPaymentThatWasNotAuthorizedIsNotRecordedAsCaptured(): void
    {
        $transactionService = $this->transactionService();
        $transactionService->expects($this->once())
            ->method('saveTransactionData')
            ->with(
                self::TRANSACTION_ID,
                $this->isInstanceOf(Context::class),
                $this->callback(static fn (array $data): bool => !array_key_exists('captured', $data))
            );

        $this->handlePush($this->pushData(), $transactionService, $this->paymentState(false));
    }

    public function testAuthorizationPushIsNotRecordedAsCaptured(): void
    {
        $transactionService = $this->transactionService();
        $transactionService->expects($this->once())
            ->method('saveTransactionData')
            ->with(
                self::TRANSACTION_ID,
                $this->isInstanceOf(Context::class),
                $this->callback(static fn (array $data): bool => !array_key_exists('captured', $data))
            );

        $this->handlePush(
            $this->pushData(['brq_transaction_type' => 'I872']),
            $transactionService,
            $this->paymentState(true)
        );
    }

    public function testPushIsStoredWithTheOrderItWasMatchedTo(): void
    {
        $checkoutHelper = $this->checkoutHelper();
        $checkoutHelper->expects($this->once())
            ->method('saveBuckarooTransaction')
            ->with(
                $this->isInstanceOf(Request::class),
                $this->isInstanceOf(Context::class),
                self::ORDER_ID,
                self::TRANSACTION_ID
            );

        $this->handlePush(
            $this->pushData(),
            $this->transactionService(),
            $this->paymentState(true),
            $checkoutHelper
        );
    }

    /**
     * @return TransactionService&MockObject
     */
    private function transactionService()
    {
        $transactionService = $this->createMock(TransactionService::class);
        $transactionService->method('getLastTransactionId')->willReturn(self::TRANSACTION_ID);
        $transactionService->method('getCustomFields')->willReturn([]);

        return $transactionService;
    }

    /**
     * @return StateTransitionService&MockObject
     */
    private function paymentState(bool $authorized)
    {
        $stateTransitionService = $this->createMock(StateTransitionService::class);
        $stateTransitionService->method('isOrderState')->willReturn(false);
        $stateTransitionService->method('isTransitionPaymentState')->willReturnCallback(
            static fn (array $statuses): bool => $authorized && $statuses === ['authorize']
        );
        $stateTransitionService->method('canTransitionStatus')->willReturn(false);

        return $stateTransitionService;
    }

    /**
     * @return CheckoutHelper&MockObject
     */
    private function checkoutHelper()
    {
        $order = $this->order();
        $checkoutHelper = $this->createMock(CheckoutHelper::class);
        $checkoutHelper->method('getOrderByOrderNumber')->willReturn($order);
        $checkoutHelper->method('getOrderById')->willReturn($order);
        $checkoutHelper->method('isTestEnvironment')->willReturn(true);

        return $checkoutHelper;
    }

    private function order(): OrderEntity
    {
        $orderTransaction = new OrderTransactionEntity();
        $orderTransaction->setId(self::TRANSACTION_ID);

        $order = new OrderEntity();
        $order->setId(self::ORDER_ID);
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
     * A push for a capture made in Plaza: no ADD_ parameters and no primary service.
     *
     * @param array<string, string> $overrides
     *
     * @return array<string, string>
     */
    private function pushData(array $overrides = []): array
    {
        return $overrides + [
            'brq_statuscode' => '190',
            'brq_amount' => '10.00',
            'brq_invoicenumber' => '10001',
            'brq_transactions' => 'KEY-CAPTURE',
            'brq_transaction_method' => 'afterpay',
            'brq_transaction_type' => 'C501',
            'brq_mutationtype' => 'Processing',
        ];
    }

    /**
     * @param array<string, string> $postData
     */
    private function handlePush(
        array $postData,
        TransactionService $transactionService,
        StateTransitionService $stateTransitionService,
        ?CheckoutHelper $checkoutHelper = null
    ): JsonResponse {
        $signatureValidationService = $this->createMock(SignatureValidationService::class);
        $signatureValidationService->method('validateSignature')->willReturn(true);
        $signatureValidationService->method('getSignedPushData')->willReturn($postData);

        $processedPushService = $this->createMock(ProcessedPushService::class);
        $processedPushService->method('claim')->willReturn(true);

        $controller = new PushController(
            $signatureValidationService,
            $transactionService,
            $stateTransitionService,
            $this->createMock(InvoiceService::class),
            $checkoutHelper ?? $this->checkoutHelper(),
            $this->createMock(LoggerInterface::class),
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
