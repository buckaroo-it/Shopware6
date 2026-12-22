<?php

declare(strict_types=1);

namespace Buckaroo\Shopware6\Storefront\Controller;

use Buckaroo\Shopware6\Entity\IdealQrOrder\IdealQrOrderEntity;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Symfony\Component\HttpFoundation\Request;
use Buckaroo\Shopware6\Helpers\CheckoutHelper;
use Buckaroo\Shopware6\Helpers\GatewayHelper;
use Buckaroo\Shopware6\Service\InvoiceService;
use Symfony\Component\Routing\Annotation\Route;
use Buckaroo\Shopware6\Events\PushProcessingEvent;
use Buckaroo\Shopware6\Service\TransactionService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Buckaroo\Shopware6\Handlers\IdealQrPaymentHandler;
use Buckaroo\Shopware6\Service\StateTransitionService;
use Buckaroo\Shopware6\Helpers\Constants\ResponseStatus;
use Shopware\Storefront\Controller\StorefrontController;
use Buckaroo\Shopware6\Service\SignatureValidationService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Buckaroo\Shopware6\Entity\IdealQrOrder\IdealQrOrderRepository;
use Buckaroo\Shopware6\Events\PushPaymentStateChangeEvent;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\System\StateMachine\Exception\IllegalTransitionException;
use Shopware\Core\System\StateMachine\Exception\StateMachineNotFoundException;
use Shopware\Core\System\StateMachine\Exception\StateMachineStateNotFoundException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\InconsistentCriteriaIdsException;
use Buckaroo\Shopware6\Service\OrderService;
use Buckaroo\Shopware6\Service\CustomerService;
use Buckaroo\Shopware6\Service\ProcessedPushService;
use Buckaroo\Shopware6\Service\PushStatusConfirmationService;

class PushController extends StorefrontController
{

    public const AUTHORIZE_REQUESTS = [
        'I872',
        'V054',
        'I872',
        'I876',
        'I880',
        'I038',
        'I072',
        'I069',
        'I108'
    ];

    /**
     * Mutation types of a Buckaroo push.
     */
    private const PUSH_MUTATION_TYPES = [
        'collecting',
        'processing',
        'informational',
        'notset',
    ];

    /**
     * The push fields that are logged.
     */
    private const LOGGED_PUSH_FIELDS = [
        'brq_transactions',
        'brq_statuscode',
        'brq_invoicenumber',
        'brq_ordernumber',
        'brq_transaction_method',
        'brq_primary_service',
        'brq_transaction_type',
        'brq_mutationtype',
        'brq_Type',
        'brq_InvoiceNumber',
        'brq_InvoiceStatusCode',
        'brq_Event',
        'brq_IsPaid',
    ];

    private LoggerInterface $logger;

    private CheckoutHelper $checkoutHelper;

    protected SignatureValidationService $signatureValidationService;

    protected TransactionService $transactionService;

    protected StateTransitionService $stateTransitionService;

    protected InvoiceService $invoiceService;

    protected EventDispatcherInterface $eventDispatcher;

    protected IdealQrOrderRepository $idealQrRepository;

    protected OrderService $orderService;
    protected CustomerService $customerService;

    protected ProcessedPushService $processedPushService;

    protected PushStatusConfirmationService $pushStatusConfirmation;

    public function __construct(
        SignatureValidationService $signatureValidationService,
        TransactionService $transactionService,
        StateTransitionService $stateTransitionService,
        InvoiceService $invoiceService,
        CheckoutHelper $checkoutHelper,
        LoggerInterface $logger,
        EventDispatcherInterface $eventDispatcher,
        IdealQrOrderRepository $idealQrRepository,
        OrderService $orderService,
        CustomerService $customerService,
        ProcessedPushService $processedPushService,
        PushStatusConfirmationService $pushStatusConfirmation,
    ) {
        $this->signatureValidationService = $signatureValidationService;
        $this->transactionService         = $transactionService;
        $this->stateTransitionService     = $stateTransitionService;
        $this->invoiceService        = $invoiceService;
        $this->checkoutHelper        = $checkoutHelper;
        $this->logger                = $logger;
        $this->eventDispatcher       = $eventDispatcher;
        $this->idealQrRepository     = $idealQrRepository;
        $this->orderService = $orderService;
        $this->customerService = $customerService;
        $this->processedPushService = $processedPushService;
        $this->pushStatusConfirmation = $pushStatusConfirmation;
    }

    /**
     * @param Request $request
     * @param SalesChannelContext $salesChannelContext
     *
     * @return JsonResponse
     */
    #[Route(path: "/buckaroo/push", defaults: ['_routeScope' => ['storefront']], options: ["seo" => false], name: "buckaroo.payment.push", methods: ["POST"])]
    public function pushBuckaroo(Request $request, SalesChannelContext $salesChannelContext): JsonResponse
    {
        $claimedPushKey = null;

        try {
            return $this->handlePush($request, $salesChannelContext, $claimedPushKey);
        } catch (\Throwable $exception) {
            // Processing did not complete, so Buckaroo's retry of this push must not be ignored.
            // @phpstan-ignore-next-line handlePush() sets the claimed key by reference
            if ($claimedPushKey !== null) {
                $this->releaseProcessedPush($claimedPushKey);
            }
            throw $exception;
        }
    }

    private function handlePush(
        Request $request,
        SalesChannelContext $salesChannelContext,
        ?string &$claimedPushKey
    ): JsonResponse {
        $this->logger->info(__METHOD__ . "|1|", $this->getPushLogContext($request));

        $salesChannelId = $salesChannelContext->getSalesChannelId();

        // The signature is validated before any field of the push is used.
        if (!$this->signatureValidationService->validateSignature($request, $salesChannelId)) {
            $this->logger->info(__METHOD__ . "|5|");
            return $this->response('buckaroo.messages.signatureIncorrect', false);
        }

        // The fields are read as they were signed, not as posted.
        $pushData = $this->signatureValidationService->getSignedPushData($request);

        $pushKey = $this->isPushMessage($pushData) ? $this->getProcessedPushKey($pushData) : null;
        if ($pushKey === null) {
            $this->logger->warning(__METHOD__ . "|Push rejected: required push fields are missing|");
            return $this->response('buckaroo.messages.paymentError', false);
        }

        $status             = $this->getPushValue($pushData, 'brq_statuscode');
        $context            = $salesChannelContext->getContext();

        $brqAmount          = (float)$this->getPushValue($pushData, 'brq_amount');
        $brqOrderId         = $this->getAdditionalParameter($pushData, 'orderId');
        $brqAmountCredit    = (float)$this->getPushValue($pushData, 'brq_amount_credit');
        $brqInvoicenumber   = $this->getPushValue($pushData, 'brq_invoicenumber');
        $orderTransactionId = $this->getAdditionalParameter($pushData, 'orderTransactionId');
        $brqTransactionType = $this->getPushValue($pushData, 'brq_transaction_type');
        $paymentMethod      = $this->getPushValue($pushData, 'brq_primary_service');
        $mutationType       = $this->getPushValue($pushData, 'brq_mutationtype');
        $brqPaymentMethod   = $this->getPushValue($pushData, 'brq_transaction_method');
        $originalTransactionKey = $this->getPushValue($pushData, 'brq_transactions');

        if ($this->isIdealQrRequest($brqInvoicenumber)) {
            $entity = $this->getIdealQrEntity($brqInvoicenumber, $salesChannelContext);
            if ($entity !== null) {
                $brqOrderId = $entity->getOrderId();
                $orderTransactionId = $entity->getOrderTransactionId();
            }
        }

        if (empty($brqOrderId) || empty($orderTransactionId)) {
            return $this->response('buckaroo.messages.paymentError', false);
        }

        $orderTransaction = $this->findPushOrderTransaction(
            $pushData,
            $brqOrderId,
            $orderTransactionId,
            $salesChannelId,
            $context
        );
        if ($orderTransaction === null) {
            return $this->response('buckaroo.messages.paymentError', false);
        }

        $refusal = $this->getConfirmationRefusal($pushData, $salesChannelId);
        if ($refusal !== null) {
            return $refusal;
        }

        // Before anything acts on the push: authorize, iDEAL Fast Checkout and payment updates.
        if (!$this->processedPushService->claim($pushKey, $orderTransactionId)) {
            $this->logger->info(__METHOD__ . "|push already processed|" . $pushKey);
            return $this->response('buckaroo.messages.pushAlreadySend', false);
        }
        $claimedPushKey = $pushKey;

        if ($this->isIdealFastCheckout($request)) {
            $this->updateIdealFastCheckout($request, $pushData, $salesChannelContext);
        }
        // Handle event
        $event = new PushProcessingEvent(
            $request,
            $salesChannelContext,
        );
        $this->eventDispatcher->dispatch($event);

        // An invoice push is handled by the listeners of the event, nothing below applies to it.
        if ($this->isInvoicePush($pushData)) {
            return $this->response('buckaroo.messages.pushInterrupted');
        }

        if (!$event->canContinue()) {
            $this->releaseProcessedPush($pushKey);
            return $this->response('buckaroo.messages.pushInterrupted');
        }
        // end handle event

        if (
            in_array($brqTransactionType, self::AUTHORIZE_REQUESTS)
        ) {
            $this->setStatusAuthorized($orderTransactionId, $salesChannelContext, $request, $status);
        }

        //skip mutationType Informational except for group transactions
        if (
            $mutationType == ResponseStatus::BUCKAROO_MUTATION_TYPE_INFORMATIONAL &&
            $brqTransactionType !== "I150"
        ) {
            $this->logger->info(__METHOD__ . "|5.1|");
            $data = [
                'originalTransactionKey' => $originalTransactionKey,
                'brqPaymentMethod'       => $brqPaymentMethod,
                'brqInvoicenumber'       => $brqInvoicenumber,
            ];
            $this->transactionService->saveTransactionData($orderTransactionId, $context, $data);

            return $this->response('buckaroo.messages.skipInformational');
        }
        if (
            !empty($request->request->get('brq_transaction_method'))
            && ($request->request->get('brq_transaction_method') === 'paypal')
            && ($status == ResponseStatus::BUCKAROO_STATUSCODE_PENDING_PROCESSING)
        ) {
            $status = ResponseStatus::BUCKAROO_STATUSCODE_CANCELLED_BY_USER;
        }

        $order = $this->checkoutHelper->getOrderById($brqOrderId, $context);

        if ($order === null) {
            return $this->response('buckaroo.messages.paymentError', false);
        }

        if ($brqTransactionType != ResponseStatus::BUCKAROO_AUTHORIZE_TYPE_GROUP_TRANSACTION) {
            $this->logger->info(__METHOD__ . "|10|");
            $this->checkoutHelper->saveBuckarooTransaction($request);
        }

        $totalPrice = $order->getPrice()->getTotalPrice();

        //Check if the push is a refund request or cancel authorize
        if ($brqAmountCredit > 0) {
            $this->logger->info(__METHOD__ . "|15|", [$brqAmountCredit]);
            if (
                $status != ResponseStatus::BUCKAROO_STATUSCODE_SUCCESS &&
                $brqTransactionType == ResponseStatus::BUCKAROO_AUTHORIZE_TYPE_CANCEL
            ) {
                $this->logger->info(__METHOD__ . "|20|");
                return $this->response('buckaroo.messages.paymentCancelled');
            }

            $alreadyRefunded = 0;
            if ($orderTransaction = $this->transactionService->getOrderTransactionById(
                $context,
                $orderTransactionId
            )) {
                $this->logger->info(__METHOD__ . "|21|");
                $customFields = $orderTransaction->getCustomFields() ?? [];
                if (!empty($customFields['alreadyRefunded'])) {
                    $this->logger->info(__METHOD__ . "|22|");
                    $alreadyRefunded = $customFields['alreadyRefunded'];
                }
            }

            $this->logger->info(
                __METHOD__ . "|23|",
                [
                    $brqAmountCredit,
                    $alreadyRefunded,
                    $brqAmountCredit + $alreadyRefunded,
                    $totalPrice
                ]
            );

            $status = $this->checkoutHelper->areEqualAmounts($brqAmountCredit + $alreadyRefunded, $totalPrice)
                ? 'refunded'
                : 'partial_refunded';

            $this->logger->info(__METHOD__ . "|25|", [$status]);
            $this->transactionService->saveTransactionData(
                $orderTransactionId,
                $context,
                [$status => 1, 'alreadyRefunded' => $brqAmountCredit + $alreadyRefunded]
            );

            $this->stateTransitionService
                ->transitionPaymentState(
                    $status,
                    $orderTransactionId,
                    $context
                );

            return $this->response('buckaroo.messages.refundSuccessful');
        }

        //skip any giftcard pushes
        if ($request->request->has('brq_relatedtransaction_partialpayment')) {
            return $this->response('buckaroo.messages.giftcards.skippedPush');
        }

        if ($status == ResponseStatus::BUCKAROO_STATUSCODE_SUCCESS) {
            $this->logger->info(__METHOD__ . "|30|");
            try {
                if ($this->stateTransitionService->isOrderState($order, ['cancel'])) {
                    if (!$this->isStoredTransactionKey($orderTransaction, $originalTransactionKey)) {
                        $this->logger->warning(
                            __METHOD__ . '|Push not applied: cancelled order, other transaction|orderId:' . $brqOrderId
                        );

                        return $this->response('buckaroo.messages.paymentError', false);
                    }
                    $this->logger->info(__METHOD__ . "|35|");
                    $this->stateTransitionService->changeOrderStatus($order, $context, 'reopen');
                }

                if ($this->stateTransitionService->isTransitionPaymentState(
                    ['refunded', 'partial_refunded'],
                    $orderTransactionId,
                    $context
                )) {
                    $this->logger->info(__METHOD__ . "|40|");
                    return $this->response('buckaroo.messages.paymentUpdatedEarlier');
                }

                $lastTransactionId = $this->transactionService->getLastTransactionId($order);

                if ($lastTransactionId) {
                    $this->transactionService->updateTransactionCustomFields($lastTransactionId, [
                        'originalTransactionKey'    => $originalTransactionKey
                    ]);
                }
                

                $customFields = $this->transactionService->getCustomFields($order, $context);
                $paymentSuccesStatus = $this->getPaymentSuccessStatus($salesChannelId);
                $alreadyPaid = round($brqAmount + ($customFields['alreadyPaid'] ?? 0), 2);
                $paymentState        = ($alreadyPaid >= round($totalPrice, 2)) ? $paymentSuccesStatus : "pay_partially";
                $data                = [];
                if ($paymentMethod && (strtolower($paymentMethod) == 'klarnakp')) {
                    $this->logger->info(__METHOD__ . "|42|");
                    $paymentState              = 'authorize';
                    $data['reservationNumber'] = $request->request->get('brq_SERVICE_klarnakp_ReservationNumber');
                    $originalTransactionKey = $request->request->get('brq_SERVICE_klarnakp_AutoPayTransactionKey');
                }
                $this->logger->info(__METHOD__ . "|45|", [$paymentState, $brqAmount, $totalPrice]);

                $this->setPaymentState(
                    $paymentState,
                    $orderTransactionId,
                    $salesChannelContext,
                    $request
                );

                $paymentMethodCode = $paymentMethod ? $paymentMethod : $request->request->get('brq_transaction_method');
                $data = array_merge($data, [
                    'originalTransactionKey' => $originalTransactionKey,
                    'brqPaymentMethod'       => $paymentMethodCode,
                    'alreadyPaid' => $alreadyPaid,
                ]);

                $this->transactionService->saveTransactionData(
                    $orderTransactionId,
                    $context,
                    $data
                );

                $orderStatus = $this->checkoutHelper->getSettingsValue('orderStatus', $salesChannelId);
                if (is_string($orderStatus)) {
                    if ($orderStatus == 'complete') {
                        $orderStatus = 'process';
                    }
                    $this->stateTransitionService->changeOrderStatus($order, $context, $orderStatus);
                }

                $this->logger->info(__METHOD__ . "|50.1|");
                if (
                    !$this->invoiceService->isInvoiced($brqOrderId, $context) &&
                    !$this->invoiceService->isCreateInvoiceAfterShipment(
                        $brqTransactionType,
                        false,
                        $salesChannelId
                    )
                ) {
                    $this->logger->info(__METHOD__ . "|50.2|");
                    if (round($brqAmount, 2) == round($totalPrice, 2)) {
                        $this->invoiceService->generateInvoice(
                            $order,
                            $context,
                            $salesChannelId
                        );
                    }
                }
            } catch (
                InconsistentCriteriaIdsException | IllegalTransitionException | StateMachineNotFoundException
                | StateMachineStateNotFoundException $exception
            ) {
                $this->logger->info(__METHOD__ . "|55|");
                throw PaymentException::asyncProcessInterrupted(
                    $orderTransactionId,
                    $exception->getMessage()
                );
            }
            $this->logger->info(__METHOD__ . "|60|");
            return $this->response('buckaroo.messages.paymentUpdated');
        }

        if (in_array(
            $status,
            [
                ResponseStatus::BUCKAROO_STATUSCODE_TECHNICAL_ERROR,
                ResponseStatus::BUCKAROO_STATUSCODE_VALIDATION_FAILURE,
                ResponseStatus::BUCKAROO_STATUSCODE_CANCELLED_BY_MERCHANT,
                ResponseStatus::BUCKAROO_STATUSCODE_FAILED,
                ResponseStatus::BUCKAROO_STATUSCODE_REJECTED,
                ResponseStatus::BUCKAROO_STATUSCODE_CANCELLED_BY_USER
            ]
        )) {
            if (
                $this->stateTransitionService->isTransitionPaymentState(
                    ['paid', 'pay_partially'],
                    $orderTransactionId,
                    $context
                ) ||
                $this->stateTransitionService->isOrderPaid($order)
            ) {
                $this->logger->info(__METHOD__ . '|Push ignored because order is already paid');
                return $this->response('buckaroo.messages.skippedPush');
            }

            $this->setPaymentState("fail", $orderTransactionId, $salesChannelContext, $request);

            $paymentSuccesStatus = $this->getCancelOpenOrderSetting($salesChannelId);
            
            if ($paymentSuccesStatus == 'enabled') {
                $this->stateTransitionService->changeOrderStatus($order, $context, 'cancel');
                $this->stateTransitionService->changeDeliveryStatus($order, $context, 'cancel');
            }

            return $this->response('buckaroo.messages.orderCancelled');
        }

        if ($status == ResponseStatus::BUCKAROO_STATUSCODE_CANCELLED_BY_USER) {
            if (
                $this->stateTransitionService->isTransitionPaymentState(
                    ['paid', 'pay_partially'],
                    $orderTransactionId,
                    $context
                ) ||
                $this->stateTransitionService->isOrderPaid($order)
            ) {
                $this->logger->info(__METHOD__ . '|Push ignored because order is already paid');
                return $this->response('buckaroo.messages.skippedPush');
            }
        }

        return $this->response('buckaroo.messages.paymentError', false);
    }

    private function getSuccessAuthorizeStatus(Request $request, string $salesChannelId): string
    {
        if (
            in_array(
                $request->request->get('brq_transaction_method'),
                ['afterpay', 'afterpaydigiaccept']
            )
        ) {
            $captureOnShipment = $this->checkoutHelper->getSettingsValue('afterpayCaptureonshippent', $salesChannelId);
            if ($captureOnShipment) {
                $status = $this->checkoutHelper->getSettingsValue('afterpayPaymentstatus', $salesChannelId);
                return $status !== null && is_scalar($status) ? (string)$status : "authorize";
            }
        }

        return "authorize";
    }

    private function setStatusAuthorized(
        string $orderTransactionId,
        SalesChannelContext $salesChannelContext,
        Request $request,
        string $status
    ): void {
        if ($this->stateTransitionService->isTransitionPaymentState(
            ['paid', 'pay_partially'],
            $orderTransactionId,
            $salesChannelContext->getContext()
        )) {
            return;
        }

        $orderStatus = null;
        if ($status == ResponseStatus::BUCKAROO_STATUSCODE_SUCCESS) {
            $orderStatus = $this->getSuccessAuthorizeStatus(
                $request,
                $salesChannelContext->getSalesChannelId()
            );
        }

        if (in_array(
            $status,
            [
                ResponseStatus::BUCKAROO_STATUSCODE_TECHNICAL_ERROR,
                ResponseStatus::BUCKAROO_STATUSCODE_VALIDATION_FAILURE,
                ResponseStatus::BUCKAROO_STATUSCODE_CANCELLED_BY_MERCHANT,
                ResponseStatus::BUCKAROO_STATUSCODE_FAILED,
                ResponseStatus::BUCKAROO_STATUSCODE_REJECTED
            ]
        )) {
            $orderStatus = "fail";
        }

        if ($orderStatus !== null) {
            $this->setPaymentState($orderStatus, $orderTransactionId, $salesChannelContext, $request);
        }
    }

    private function setPaymentState(
        string $state,
        string $orderTransactionId,
        SalesChannelContext $salesChannelContext,
        Request $request
    ): void {
        $this->stateTransitionService->transitionPaymentState(
            $state,
            $orderTransactionId,
            $salesChannelContext->getContext()
        );
        $this->eventDispatcher->dispatch(
            new PushPaymentStateChangeEvent(
                $request,
                $salesChannelContext,
                $state
            )
        );
    }

    private function getPaymentSuccessStatus(string $salesChannelId): string
    {
        $status = $this->checkoutHelper->getSettingsValue('paymentSuccesStatus', $salesChannelId);
        if ($status !== null && is_string($status)) {
            return $status;
        }
        return "completed";
    }
    
    private function getCancelOpenOrderSetting(string $salesChannelId): string
    {
        $status = $this->checkoutHelper->getSettingsValue('automaticallyCloseOpenOrders', $salesChannelId);
        if ($status !== null && is_string($status)) {
            return $status;
        }

        return "disabled";
    }

    private function response(
        string $message,
        bool $status = true,
        int $httpStatus = JsonResponse::HTTP_OK
    ): JsonResponse {
        return $this->json(['status' => $status, 'message' => $this->trans($message)], $httpStatus);
    }

    /**
     * Return the order transaction of the push when the push belongs to an order of the
     * current sales channel, and matches that order's transaction and currency.
     *
     * @param array<mixed> $pushData
     */
    private function findPushOrderTransaction(
        array $pushData,
        string $orderId,
        string $orderTransactionId,
        string $salesChannelId,
        Context $context
    ): ?OrderTransactionEntity {
        $order = $this->checkoutHelper->getOrderById($orderId, $context);
        if ($order === null) {
            $this->logger->warning(__METHOD__ . "|Push rejected: order not found|orderId:" . $orderId);
            return null;
        }

        if ($order->getSalesChannelId() !== $salesChannelId) {
            $this->logger->warning(
                __METHOD__ . "|Push rejected: order belongs to another sales channel|orderId:" . $orderId
            );
            return null;
        }

        $transactions = $order->getTransactions();
        $orderTransaction = $transactions?->get($orderTransactionId);
        if ($orderTransaction === null) {
            $this->logger->warning(
                __METHOD__ . "|Push rejected: transaction is not on the order|orderId:" . $orderId .
                "|transactionId:" . $orderTransactionId
            );
            return null;
        }

        if (!$this->isPushForWebsite($pushData, $salesChannelId)) {
            $this->logger->warning(
                __METHOD__ . "|Push rejected: website key does not match the sales channel|orderId:" . $orderId
            );
            return null;
        }

        if (!$this->isPushForEnvironment($pushData, $orderTransaction, $salesChannelId)) {
            $this->logger->warning(
                __METHOD__ . "|Push rejected: test push for a payment method configured live|orderId:" . $orderId .
                "|transactionId:" . $orderTransactionId
            );
            return null;
        }

        $currency = $this->getPushField($pushData, 'brq_currency', 'brq_Currency');
        $orderCurrency = $order->getCurrency()?->getIsoCode();
        if ($currency !== '' && strcasecmp($currency, (string)$orderCurrency) !== 0) {
            $this->logger->warning(
                __METHOD__ . "|Push rejected: currency does not match the order|orderId:" . $orderId .
                "|currency:" . $currency . "|orderCurrency:" . $orderCurrency
            );
            return null;
        }

        return $orderTransaction;
    }

    /**
     * A push that names a website key must name the one of the sales channel.
     *
     * @param array<mixed> $pushData
     */
    private function isPushForWebsite(array $pushData, string $salesChannelId): bool
    {
        $websiteKey = $this->getPushField($pushData, 'brq_websitekey', 'brq_WebsiteKey');
        if ($websiteKey === '') {
            return true;
        }

        $configuredWebsiteKey = $this->checkoutHelper->getSettingsValue('websiteKey', $salesChannelId);

        return is_scalar($configuredWebsiteKey) &&
            strcasecmp($websiteKey, trim((string)$configuredWebsiteKey)) === 0;
    }

    /**
     * A test push is only accepted for a payment method configured for the test environment.
     * Payment links are always sent with the environment of Pay Per Email.
     *
     * @param array<mixed> $pushData
     */
    private function isPushForEnvironment(
        array $pushData,
        OrderTransactionEntity $orderTransaction,
        string $salesChannelId
    ): bool {
        if (!$this->isTestPush($pushData)) {
            return true;
        }

        $buckarooKey = $this->getAdditionalParameter($pushData, 'fromPayLink') !== ''
            ? 'payperemail'
            : $this->getBuckarooKey($orderTransaction);

        // Same rule as ClientService: every value other than live is the test environment.
        return $buckarooKey !== null
            && $this->checkoutHelper->getSettingsValue($buckarooKey . 'Environment', $salesChannelId) !== 'live';
    }

    /**
     * The first non-empty of the given fields, trimmed. Payment pushes name their metadata in
     * lower case, subscription invoice pushes in PascalCase.
     *
     * @param array<mixed> $pushData
     */
    private function getPushField(array $pushData, string ...$fields): string
    {
        foreach ($fields as $field) {
            $value = trim($this->getPushValue($pushData, $field));
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * @param array<mixed> $pushData
     */
    private function getAdditionalParameter(array $pushData, string $name): string
    {
        return $this->getPushField($pushData, 'brq_AdditionalParameters_' . $name, 'ADD_' . $name);
    }

    private function getBuckarooKey(OrderTransactionEntity $orderTransaction): ?string
    {
        $handlerIdentifier = $orderTransaction->getPaymentMethod()?->getHandlerIdentifier();
        if ($handlerIdentifier === null) {
            return null;
        }

        foreach (GatewayHelper::GATEWAYS as $gateway) {
            $paymentMethod = new $gateway();
            if ($paymentMethod->getPaymentHandler() === $handlerIdentifier) {
                return $paymentMethod->getBuckarooKey();
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private function getPushLogContext(Request $request): array
    {
        $context = [];
        foreach (self::LOGGED_PUSH_FIELDS as $field) {
            if ($request->request->has($field)) {
                $context[$field] = (string)$request->request->get($field);
            }
        }

        return $context;
    }

    /**
     * A push carries a Buckaroo mutation type, and either a transaction type or, for a
     * data request (Klarna MoR reserve), the data request key. Buckaroo sends the data
     * request push without a mutation type, so a data request key is enough there.
     *
     * @param array<mixed> $pushData
     */
    private function isPushMessage(array $pushData): bool
    {
        if ($this->isInvoicePush($pushData)) {
            return true;
        }

        $mutationType = strtolower(trim($this->getPushValue($pushData, 'brq_mutationtype')));
        if ($mutationType === '') {
            return $this->getDataRequestKey($pushData) !== '';
        }

        if (!in_array($mutationType, self::PUSH_MUTATION_TYPES, true)) {
            return false;
        }

        return preg_match('/^[A-Z][0-9]{3}$/i', trim($this->getPushValue($pushData, 'brq_transaction_type'))) === 1
            || $this->getDataRequestKey($pushData) !== '';
    }

    /**
     * Buckaroo transaction keys are unique per payment, refund, etc. (a data request push
     * carries its data request key instead). Together with the status code, transaction
     * type and mutation type they identify a push, so an informational push never blocks
     * the processing push of the same transaction.
     *
     * @param array<mixed> $pushData
     */
    private function getProcessedPushKey(array $pushData): ?string
    {
        if ($this->isInvoicePush($pushData)) {
            return $this->getInvoicePushKey($pushData);
        }

        $transactionKey = trim($this->getPushValue($pushData, 'brq_transactions'));
        if ($transactionKey === '') {
            $transactionKey = $this->getDataRequestKey($pushData);
        }
        $status = trim($this->getPushValue($pushData, 'brq_statuscode'));

        if ($transactionKey === '' || $status === '') {
            return null;
        }

        return strtoupper(implode('|', [
            $transactionKey,
            $status,
            trim($this->getPushValue($pushData, 'brq_transaction_type')),
            trim($this->getPushValue($pushData, 'brq_mutationtype')),
        ]));
    }

    /**
     * Subscription invoice pushes (brq_Type RegularInvoice and friends) carry no mutation type,
     * transaction type, transaction key or status code: they are identified by the invoice key.
     * They are handled by listeners of PushProcessingEvent (the Subscriptions plugin creates the
     * recurring order and marks it paid from them), so they must reach that event.
     *
     * @param array<mixed> $pushData
     */
    private function isInvoicePush(array $pushData): bool
    {
        return trim($this->getPushValue($pushData, 'brq_InvoiceKey')) !== ''
            && trim($this->getPushValue($pushData, 'brq_Type')) !== '';
    }

    /**
     * One invoice gets several pushes (invoice created, collection started, paid, ...), each a
     * different event. Buckaroo's retries of one event repeat its event and event time, so those
     * identify a single push.
     *
     * @param array<mixed> $pushData
     */
    private function getInvoicePushKey(array $pushData): ?string
    {
        $invoiceKey = trim($this->getPushValue($pushData, 'brq_InvoiceKey'));
        $eventDateTime = trim($this->getPushValue($pushData, 'brq_EventDateTime'));

        if ($invoiceKey === '' || $eventDateTime === '') {
            return null;
        }

        return strtoupper(implode('|', [
            'INVOICE',
            $invoiceKey,
            trim($this->getPushValue($pushData, 'brq_Event')),
            $eventDateTime,
            trim($this->getPushValue($pushData, 'brq_InvoiceStatusCode')),
        ]));
    }

    /**
     * @param array<mixed> $pushData
     */
    private function getDataRequestKey(array $pushData): string
    {
        foreach (['brq_datarequest', 'brq_DataRequest'] as $field) {
            $dataRequestKey = trim($this->getPushValue($pushData, $field));
            if ($dataRequestKey !== '') {
                return $dataRequestKey;
            }
        }

        return '';
    }

    /**
     * A push that reports a successful payment is confirmed with Buckaroo before it is applied.
     * Refunds, informational pushes and subscription invoice pushes are not payments.
     *
     * When it is not confirmed the answer is not a 2xx, so Buckaroo sends the push again later:
     * 400 when Buckaroo does not report the payment, 503 when Buckaroo could not be asked.
     * Returns null when the push may be applied.
     *
     * @param array<mixed> $pushData
     */
    private function getConfirmationRefusal(array $pushData, string $salesChannelId): ?JsonResponse
    {
        if (
            $this->getPushValue($pushData, 'brq_statuscode') !== ResponseStatus::BUCKAROO_STATUSCODE_SUCCESS
            || (float) $this->getPushValue($pushData, 'brq_amount_credit') > 0
            || $this->isInformationalPush($pushData)
            || $this->isInvoicePush($pushData)
            || $this->isDataRequestPush($pushData)
        ) {
            return null;
        }

        $result = $this->pushStatusConfirmation->check(
            $this->getPushValue($pushData, 'brq_transactions'),
            $this->getPushValue($pushData, 'brq_invoicenumber'),
            $this->getPushValue($pushData, 'brq_amount'),
            $this->getPushValue($pushData, 'brq_currency'),
            $this->isTestPush($pushData),
            $salesChannelId
        );

        if ($result === PushStatusConfirmationService::CONFIRMED) {
            return null;
        }

        return $this->response(
            'buckaroo.messages.paymentError',
            false,
            $result === PushStatusConfirmationService::LOOKUP_FAILED
                ? JsonResponse::HTTP_SERVICE_UNAVAILABLE
                : JsonResponse::HTTP_BAD_REQUEST
        );
    }

    /**
     * An informational push changes no payment, except a group transaction push (giftcards paid
     * with several cards), which is applied as a payment.
     *
     * @param array<mixed> $pushData
     */
    private function isInformationalPush(array $pushData): bool
    {
        $mutationType = $this->getPushValue($pushData, 'brq_mutationtype');
        $transactionType = $this->getPushValue($pushData, 'brq_transaction_type');

        return $mutationType === ResponseStatus::BUCKAROO_MUTATION_TYPE_INFORMATIONAL
            && $transactionType !== ResponseStatus::BUCKAROO_AUTHORIZE_TYPE_GROUP_TRANSACTION;
    }

    /**
     * A data request push (Klarna reserve) carries a data request key instead of a transaction key,
     * so there is no transaction to look up.
     *
     * @param array<mixed> $pushData
     */
    private function isDataRequestPush(array $pushData): bool
    {
        return trim($this->getPushValue($pushData, 'brq_transactions')) === ''
            && $this->getDataRequestKey($pushData) !== '';
    }

    /**
     * Whether the push belongs to the payment stored on the order transaction. When a key is
     * stored, a push without one cannot show it belongs to that payment either.
     */
    private function isStoredTransactionKey(OrderTransactionEntity $orderTransaction, string $transactionKey): bool
    {
        $storedKey = $orderTransaction->getCustomFields()['originalTransactionKey'] ?? '';
        if (!is_string($storedKey) || $storedKey === '') {
            return true;
        }

        return $storedKey === $transactionKey;
    }

    /**
     * @param array<mixed> $pushData
     */
    private function isTestPush(array $pushData): bool
    {
        return !in_array(
            strtolower($this->getPushField($pushData, 'brq_test', 'brq_IsTest')),
            ['', 'false', '0'],
            true
        );
    }

    /**
     * @param array<mixed> $pushData
     */
    private function getPushValue(array $pushData, string $field): string
    {
        $value = $pushData[$field] ?? '';

        return is_string($value) ? $value : '';
    }

    /**
     * Forget a push whose processing failed, so Buckaroo's retry of it is not ignored.
     */
    private function releaseProcessedPush(string $pushKey): void
    {
        try {
            $this->processedPushService->release($pushKey);
        } catch (\Throwable $exception) {
            $this->logger->warning(
                __METHOD__ . "|could not release processed push|" . $pushKey . "|" . $exception->getMessage()
            );
        }
    }

    protected function isIdealQrRequest(string $invoiceNumber): bool
    {
        return strpos($invoiceNumber, IdealQrPaymentHandler::IDEAL_QR_INVOICE_PREFIX) !== false;
    }

    protected function isIdealFastCheckout(Request $request): bool
    {
        $transactionFlow = $request->request->get('brq_SERVICE_ideal_TransactionFlow');
        return $transactionFlow === 'Fast_Checkout';
    }

    protected function getIdealQrEntity(string $invoiceNumber, SalesChannelContext $salesChannelContext): ?IdealQrOrderEntity
    {
        $invoice = str_replace(IdealQrPaymentHandler::IDEAL_QR_INVOICE_PREFIX, "", $invoiceNumber);
        return $this->idealQrRepository->findByInvoice((int)$invoice, $salesChannelContext);
    }

    /**
     * The contact and address details are read as they were signed, not url-decoded again,
     * so a + in a phone number, e-mail address or street is kept.
     *
     * @param Request $request
     * @param array<mixed> $pushData
     * @param SalesChannelContext $salesChannelContext
     */
    private function updateIdealFastCheckout(
        Request $request,
        array $pushData,
        SalesChannelContext $salesChannelContext
    ): void {
        try {
            $orderTransactionId = (string)($request->request->get('ADD_orderTransactionId') ??
                $request->request->get('brq_AdditionalParameters_orderTransactionId'));

            if (empty($orderTransactionId)) {
                $this->logger->warning(__METHOD__ . '|Missing orderTransactionId for Ideal Fast Checkout');
                return;
            }

            $context = $salesChannelContext->getContext();
            $order = $this->orderService
                ->setSaleChannelContext($salesChannelContext)
                ->getOrderById(
                    (string)($request->request->get('ADD_orderId') ??
                        $request->request->get('brq_AdditionalParameters_orderId')),
                    ['transactions', 'orderCustomer', 'addresses', 'deliveries.shippingOrderAddress'],
                    $context
                );

            if (!$order || !$order->getOrderCustomer()) {
                $this->logger->warning(__METHOD__ . '|No customer found for Ideal Fast Checkout order');
                return;
            }

            $customerId = $order->getOrderCustomer()->getCustomerId();
            $customer = null;

            if ($customerId !== null) {
                $customer = $this->customerService
                    ->setSaleChannelContext($salesChannelContext)
                    ->getCustomerById($customerId);
            }

            $countryId = $salesChannelContext->getSalesChannel()->getCountryId();

            $customerData = [
                'first_name'   => $this->getPushValue($pushData, 'brq_SERVICE_ideal_ContactDetailsFirstName'),
                'last_name'    => $this->getPushValue($pushData, 'brq_SERVICE_ideal_ContactDetailsLastName'),
                'email'        => $this->getPushValue($pushData, 'brq_SERVICE_ideal_ContactDetailsEmail'),
                'country_code' => $countryId
            ];

            $billingData = [
                'firstName'   => $this->getPushValue($pushData, 'brq_SERVICE_ideal_InvoiceAddressFirstName'),
                'lastName'    => $this->getPushValue($pushData, 'brq_SERVICE_ideal_InvoiceAddressLastName'),
                'street'      => $this->getPushValue($pushData, 'brq_SERVICE_ideal_InvoiceAddressStreet'),
                'zipcode'     => $this->getPushValue($pushData, 'brq_SERVICE_ideal_InvoiceAddressPostalCode'),
                'city'        => $this->getPushValue($pushData, 'brq_SERVICE_ideal_InvoiceAddressCity'),
                'company'     => $this->getPushValue($pushData, 'brq_SERVICE_ideal_InvoiceAddressCompanyName'),
                'country_code'=> $countryId
            ];

            $shippingData = [
                'firstName'   => $this->getPushValue($pushData, 'brq_SERVICE_ideal_ShippingAddressFirstName'),
                'lastName'    => $this->getPushValue($pushData, 'brq_SERVICE_ideal_ShippingAddressLastName'),
                'street'      => $this->getPushValue($pushData, 'brq_SERVICE_ideal_ShippingAddressStreet'),
                'zipcode'     => $this->getPushValue($pushData, 'brq_SERVICE_ideal_ShippingAddressPostalCode'),
                'city'        => $this->getPushValue($pushData, 'brq_SERVICE_ideal_ShippingAddressCity'),
                'company'     => $this->getPushValue($pushData, 'brq_SERVICE_ideal_ShippingAddressCompanyName'),
                'country_code'=> $countryId
            ];

            if ($customer != null) {
                $this->customerService
                    ->setSaleChannelContext($salesChannelContext)
                    ->updateDummyCustomerFromPush($order, $customer, $customerData, $billingData, $shippingData, $context);

                $this->orderService->updateOrderAddresses($order, $billingData, $shippingData, $countryId, $context);

                $this->logger->info(__METHOD__ . '|Customer and order addresses updated for Ideal Fast Checkout', [
                    'customerId' => $customer->getId()
                ]);
            }
        } catch (\Exception $e) {
            $this->logger->error(__METHOD__ . '|Exception occurred: ' . $e->getMessage());
        }
    }
}
