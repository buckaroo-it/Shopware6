<?php

declare(strict_types=1);

namespace Buckaroo\Shopware6\Tests\Unit\Storefront\Controller;

use Buckaroo\Shopware6\Entity\IdealQrOrder\IdealQrOrderRepository;
use Buckaroo\Shopware6\Helpers\CheckoutHelper;
use Buckaroo\Shopware6\Service\CustomerService;
use Buckaroo\Shopware6\Service\InvoiceService;
use Buckaroo\Shopware6\Service\OrderService;
use Buckaroo\Shopware6\Service\ProcessedPushService;
use Buckaroo\Shopware6\Service\PushStatusConfirmationService;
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
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A push that reports a paid payment is applied only after Buckaroo confirms it, and a cancelled
 * order is only reopened by a push for the payment stored on its transaction.
 */
class PushControllerPaymentConfirmationTest extends TestCase
{
    private const ORDER_ID = 'order-id';

    private const TRANSACTION_ID = 'order-transaction-id';

    private const SALES_CHANNEL_ID = 'sales-channel-id';

    public function testPaidPushIsLookedUpWithItsOwnValues(): void
    {
        $confirmation = $this->createMock(PushStatusConfirmationService::class);
        $confirmation->expects($this->once())
            ->method('check')
            ->with('KEY-PAY', '10001', '10.00', 'EUR', false, self::SALES_CHANNEL_ID)
            ->willReturn(PushStatusConfirmationService::CONFIRMED);

        $response = $this->handlePush($this->pushData(), $confirmation, $this->orderState(false));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotSame('buckaroo.messages.paymentError', $this->decode($response)['message']);
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function refusals(): array
    {
        return [
            'not paid at Buckaroo' => [PushStatusConfirmationService::NOT_CONFIRMED, 400],
            'lookup failed' => [PushStatusConfirmationService::LOOKUP_FAILED, 503],
        ];
    }

    /**
     * Buckaroo sends a push again when the answer is not a 2xx.
     *
     * @dataProvider refusals
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function testUnconfirmedPaidPushIsRetriedAndChangesNothing(string $result, int $httpStatus): void
    {
        $confirmation = $this->createMock(PushStatusConfirmationService::class);
        $confirmation->method('check')->willReturn($result);

        $processedPushService = $this->createMock(ProcessedPushService::class);
        $processedPushService->expects($this->never())->method('claim');

        $transactionService = $this->transactionService();
        $transactionService->expects($this->never())->method('saveTransactionData');
        $transactionService->expects($this->never())->method('updateTransactionCustomFields');

        $transitions = [];
        $response = $this->handlePush(
            $this->pushData(),
            $confirmation,
            $this->orderState(true, $transitions),
            $transactionService,
            $processedPushService
        );

        $this->assertSame($httpStatus, $response->getStatusCode());
        $this->assertSame(
            ['status' => false, 'message' => 'buckaroo.messages.paymentError'],
            $this->decode($response)
        );
        $this->assertSame([], $transitions);
    }

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function notLookedUp(): array
    {
        return [
            'cancelled payment' => [['brq_statuscode' => '890']],
            'refund' => [['brq_amount_credit' => '10.00']],
            'informational' => [['brq_mutationtype' => 'Informational']],
            'data request' => [['brq_transactions' => '', 'brq_datarequest' => 'DATA-REQUEST-KEY']],
        ];
    }

    /**
     * @dataProvider notLookedUp
     *
     * @param array<string, string> $overrides
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('notLookedUp')]
    public function testOtherPushesAreNotLookedUp(array $overrides): void
    {
        $confirmation = $this->createMock(PushStatusConfirmationService::class);
        $confirmation->expects($this->never())->method('check');

        $this->handlePush($this->pushData($overrides), $confirmation, $this->orderState(false));
    }

    /**
     * The group transaction push of a giftcard paid with several cards is informational, but it
     * marks the order paid.
     */
    public function testGroupTransactionPushIsLookedUp(): void
    {
        $confirmation = $this->createMock(PushStatusConfirmationService::class);
        $confirmation->expects($this->once())
            ->method('check')
            ->with('KEY-PAY', '10001', '10.00', 'EUR', false, self::SALES_CHANNEL_ID)
            ->willReturn(PushStatusConfirmationService::NOT_CONFIRMED);

        $response = $this->handlePush(
            $this->pushData(['brq_mutationtype' => 'Informational', 'brq_transaction_type' => 'I150']),
            $confirmation,
            $this->orderState(false)
        );

        $this->assertSame(400, $response->getStatusCode());
    }

    public function testCancelledOrderIsNotReopenedForAnotherPayment(): void
    {
        $transitions = [];
        $response = $this->handlePush(
            $this->pushData(['brq_transactions' => 'KEY-OTHER']),
            $this->confirmed(),
            $this->orderState(true, $transitions)
        );

        $this->assertSame(
            ['status' => false, 'message' => 'buckaroo.messages.paymentError'],
            $this->decode($response)
        );
        $this->assertSame([], $transitions);
    }

    public function testCancelledOrderIsReopenedForItsOwnPayment(): void
    {
        $transitions = [];
        $this->handlePush($this->pushData(), $this->confirmed(), $this->orderState(true, $transitions));

        $this->assertContains('reopen', $transitions);
    }

    /**
     * @return PushStatusConfirmationService&MockObject
     */
    private function confirmed()
    {
        $confirmation = $this->createMock(PushStatusConfirmationService::class);
        $confirmation->method('check')->willReturn(PushStatusConfirmationService::CONFIRMED);

        return $confirmation;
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
     * @param array<int, string> $transitions Receives the order transitions that were made
     *
     * @return StateTransitionService&MockObject
     */
    private function orderState(bool $cancelled, array &$transitions = [])
    {
        $stateTransitionService = $this->createMock(StateTransitionService::class);
        $stateTransitionService->method('isOrderState')->willReturnCallback(
            static fn (OrderEntity $order, array $states): bool => $cancelled && $states === ['cancel']
        );
        $stateTransitionService->method('isTransitionPaymentState')->willReturn(false);
        $stateTransitionService->method('canTransitionStatus')->willReturn(false);
        $stateTransitionService->method('changeOrderStatus')->willReturnCallback(
            static function (OrderEntity $order, Context $context, string $transition) use (&$transitions): void {
                $transitions[] = $transition;
            }
        );

        return $stateTransitionService;
    }

    private function order(): OrderEntity
    {
        $orderTransaction = new OrderTransactionEntity();
        $orderTransaction->setId(self::TRANSACTION_ID);
        $orderTransaction->setCustomFields(['originalTransactionKey' => 'KEY-PAY']);

        $order = new OrderEntity();
        $order->setId(self::ORDER_ID);
        $order->setSalesChannelId(self::SALES_CHANNEL_ID);
        $order->setTransactions(new OrderTransactionCollection([$orderTransaction]));
        $currency = new CurrencyEntity();
        $currency->setIsoCode('EUR');
        $order->setCurrency($currency);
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
            'ADD_orderId' => self::ORDER_ID,
            'ADD_orderTransactionId' => self::TRANSACTION_ID,
            'brq_statuscode' => '190',
            'brq_amount' => '10.00',
            'brq_currency' => 'EUR',
            'brq_invoicenumber' => '10001',
            'brq_test' => 'false',
            'brq_transactions' => 'KEY-PAY',
            'brq_transaction_method' => 'ideal',
            'brq_transaction_type' => 'C021',
            'brq_mutationtype' => 'Processing',
        ];
    }

    /**
     * @param array<string, string> $postData
     */
    private function handlePush(
        array $postData,
        PushStatusConfirmationService $confirmation,
        StateTransitionService $stateTransitionService,
        ?TransactionService $transactionService = null,
        ?ProcessedPushService $processedPushService = null
    ): JsonResponse {
        $signatureValidationService = $this->createMock(SignatureValidationService::class);
        $signatureValidationService->method('validateSignature')->willReturn(true);
        $signatureValidationService->method('getSignedPushData')->willReturn($postData);

        if ($processedPushService === null) {
            $processedPushService = $this->createMock(ProcessedPushService::class);
            $processedPushService->method('claim')->willReturn(true);
        }

        $order = $this->order();
        $checkoutHelper = $this->createMock(CheckoutHelper::class);
        $checkoutHelper->method('getOrderById')->willReturn($order);
        $checkoutHelper->method('isTestEnvironment')->willReturn(true);

        $controller = new PushController(
            $signatureValidationService,
            $transactionService ?? $this->transactionService(),
            $stateTransitionService,
            $this->createMock(InvoiceService::class),
            $checkoutHelper,
            $this->createMock(LoggerInterface::class),
            $this->createMock(EventDispatcherInterface::class),
            $this->createMock(IdealQrOrderRepository::class),
            $this->createMock(OrderService::class),
            $this->createMock(CustomerService::class),
            $processedPushService,
            $this->createMock(SalesChannelContextServiceInterface::class),
            $this->createMock(RefundPushService::class),
            $confirmation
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
