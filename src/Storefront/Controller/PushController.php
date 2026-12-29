<?php

declare(strict_types=1);

namespace Buckaroo\Shopware6\Storefront\Controller;

use Buckaroo\Shopware6\Entity\IdealQrOrder\IdealQrOrderEntity;
use Buckaroo\Shopware6\Entity\IdealQrOrder\IdealQrOrderRepository;
use Buckaroo\Shopware6\Events\PushPaymentStateChangeEvent;
use Buckaroo\Shopware6\Events\PushProcessingEvent;
use Buckaroo\Shopware6\Handlers\IdealQrPaymentHandler;
use Buckaroo\Shopware6\Helpers\CheckoutHelper;
use Buckaroo\Shopware6\Helpers\Constants\ResponseStatus;
use Buckaroo\Shopware6\Helpers\GatewayHelper;
use Buckaroo\Shopware6\Helpers\KlarnaKpCaptureDetector;
use Buckaroo\Shopware6\Service\CaptureService;
use Buckaroo\Shopware6\Service\CustomerService;
use Buckaroo\Shopware6\Service\InvoiceService;
use Buckaroo\Shopware6\Service\KlarnaMorService;
use Buckaroo\Shopware6\Service\OrderService;
use Buckaroo\Shopware6\Service\ProcessedPushService;
use Buckaroo\Shopware6\Service\PushStatusConfirmationService;
use Buckaroo\Shopware6\Service\RefundPushService;
use Buckaroo\Shopware6\Service\SignatureValidationService;
use Buckaroo\Shopware6\Service\StateTransitionService;
use Buckaroo\Shopware6\Service\TransactionService;
use Buckaroo\Shopware6\Service\UrlService;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\OrderStates;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Framework\Context;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceParameters;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Annotation\Route;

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
        'I106',
        'I108',
    ];

    /**
     * Payment states in which the transaction is settled. A failure push (technical
     * error, validation failure 491, rejected, cancelled) must never move a transaction
     * that is already in one of these states: such a push reports a rejected follow-up
     * operation - a pay/capture on an already captured reservation, a declined refund -
     * and not a failed payment.
     *
     * The refunded states matter in particular: without them a Klarna KP 491 "Pay on
     * reservation ... reservation has status FullyCaptured" push arriving after a refund
     * falls through to the fail/cancel fallback and flips the payment to cancelled.
     *
     * `authorized` is deliberately NOT in this list. An authorization is not settled, so
     * a failure push against it is plausibly a real payment failure.
     *
     * Values are the plugin's internal status names consumed by
     * StateTransitionService::getCorrectTransitionAction().
     *
     * @var array<int, string>
     */
    public const SETTLED_PAYMENT_STATES = [
        'paid',
        'pay_partially',
        'refunded',
        'partial_refunded',
    ];

    /**
     * Order transaction custom field in which earlier plugin versions recorded the identity
     * (transaction key, status code, transaction type, mutation type) of every push accepted
     * for processing. It is still read, so those pushes are not processed again; new pushes
     * are claimed through ProcessedPushService.
     */
    public const PROCESSED_PUSHES_FIELD = 'buckarooProcessedPushes';

    /**
     * Mutation types of a Buckaroo push. A return (the reply Buckaroo sends back through the
     * shopper's browser) is signed with the same secret but carries no mutation type, so it
     * cannot be posted to the push route as a push.
     */
    private const PUSH_MUTATION_TYPES = [
        'collecting',
        'processing',
        'informational',
        'notset',
    ];

    private const KLARNA_RESERVE_ACTION = 'Reserve';

    /**
     * Klarna (MoR) data request actions that confirm or change a reservation without
     * capturing it. CancelReservation is handled on its own.
     */
    private const KLARNA_RESERVATION_ACTIONS = [
        self::KLARNA_RESERVE_ACTION,
        KlarnaMorService::ACTION_UPDATE_RESERVATION,
        KlarnaMorService::ACTION_EXTEND_RESERVATION,
        KlarnaMorService::ACTION_ADD_SHIPPING_INFO,
    ];

    /**
     * Statuses with which Buckaroo rejects a reservation action. The pending statuses
     * (790 to 793) are not a rejection.
     */
    private const RESERVATION_PUSH_FAILURE_STATUSES = [
        ResponseStatus::BUCKAROO_STATUSCODE_FAILED,
        ResponseStatus::BUCKAROO_STATUSCODE_VALIDATION_FAILURE,
        ResponseStatus::BUCKAROO_STATUSCODE_TECHNICAL_ERROR,
        ResponseStatus::BUCKAROO_STATUSCODE_REJECTED,
        ResponseStatus::BUCKAROO_STATUSCODE_CANCELLED_BY_USER,
        ResponseStatus::BUCKAROO_STATUSCODE_CANCELLED_BY_MERCHANT,
    ];

    /**
     * The only push parameters that are logged. The push body also carries the signature,
     * customer personal data (iDEAL Fast Checkout) and ADD_ parameters such as the context
     * token, none of which may end up in the logs.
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

    protected SignatureValidationService $signatureValidationService;

    protected TransactionService $transactionService;

    protected StateTransitionService $stateTransitionService;

    protected InvoiceService $invoiceService;

    protected EventDispatcherInterface $eventDispatcher;

    protected IdealQrOrderRepository $idealQrRepository;

    protected OrderService $orderService;

    protected CustomerService $customerService;

    protected ProcessedPushService $processedPushService;

    private LoggerInterface $logger;

    private CheckoutHelper $checkoutHelper;

    private SalesChannelContextServiceInterface $salesChannelContextService;

    private RefundPushService $refundPushService;

    private ?PushStatusConfirmationService $pushStatusConfirmation;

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
        SalesChannelContextServiceInterface $salesChannelContextService,
        RefundPushService $refundPushService,
        ?PushStatusConfirmationService $pushStatusConfirmation = null,
    ) {
        $this->signatureValidationService = $signatureValidationService;
        $this->transactionService = $transactionService;
        $this->stateTransitionService = $stateTransitionService;
        $this->invoiceService = $invoiceService;
        $this->checkoutHelper = $checkoutHelper;
        $this->logger = $logger;
        $this->eventDispatcher = $eventDispatcher;
        $this->idealQrRepository = $idealQrRepository;
        $this->orderService = $orderService;
        $this->customerService = $customerService;
        $this->processedPushService = $processedPushService;
        $this->salesChannelContextService = $salesChannelContextService;
        $this->refundPushService = $refundPushService;
        $this->pushStatusConfirmation = $pushStatusConfirmation;
    }

    /**
     * Push endpoint for orders of API/headless sales channels.
     *
     * The storefront push route can only be reached through a storefront sales channel
     * domain: Shopware maps every non-API request to a storefront domain and answers with
     * "Domain Mapping Misconfiguration" when none matches, and it never maps the domains of
     * an API sales channel. This route lives under /api, which Shopware excludes from domain
     * mapping, and takes the sales channel of the order from the URL the plugin generated
     * for it (UrlService::getApiPushUrl()) instead of from the request's domain.
     *
     * Authentication is the Buckaroo push signature, exactly as on the storefront route: it
     * is verified against the secret key of the sales channel named in the URL before any
     * push parameter is acted on, and the order named in the push must belong to that sales
     * channel. Naming another sales channel in the URL therefore gains nothing without that
     * sales channel's secret key. No admin API authentication is required, which is the same
     * trust model Shopware uses for its own unauthenticated /api endpoints.
     */
    #[Route(path: UrlService::API_PUSH_PATH . '/{salesChannelId}', defaults: ['_routeScope' => ['api'], 'auth_required' => false], requirements: ['salesChannelId' => '[0-9a-fA-F]{32}'], name: 'api.buckaroo.push', methods: ['POST'])]
    public function pushBuckarooApi(string $salesChannelId, Request $request, Context $context): JsonResponse
    {
        return $this->pushBuckaroo(
            $request,
            $this->createPushSalesChannelContext(strtolower($salesChannelId), $context)
        );
    }

    #[Route(path: '/buckaroo/push', defaults: ['_routeScope' => ['storefront']], options: ['seo' => false], name: 'buckaroo.payment.push', methods: ['POST'])]
    public function pushBuckaroo(Request $request, SalesChannelContext $salesChannelContext): JsonResponse
    {
        $claimedPushKey = null;

        try {
            return $this->handlePush($request, $salesChannelContext, $claimedPushKey);
        } catch (\Throwable $exception) {
            // Processing did not complete, so Buckaroo's retry of this push must not be ignored.
            if ($claimedPushKey !== null) {
                $this->releaseProcessedPush($claimedPushKey);
            }
            throw $exception;
        }
    }

    protected function isIdealQrRequest(Request $request): bool
    {
        $invoice = $request->request->get('brq_invoicenumber');

        return is_string($invoice) && strpos($invoice, IdealQrPaymentHandler::IDEAL_QR_INVOICE_PREFIX) !== false;
    }

    protected function isIdealFastCheckout(Request $request): bool
    {
        $transactionFlow = $request->request->get('brq_SERVICE_ideal_TransactionFlow');

        return $transactionFlow === 'Fast_Checkout';
    }

    protected function getIdealQrEntity(Request $request, SalesChannelContext $salesChannelContext): ?IdealQrOrderEntity
    {
        if (!is_scalar($request->request->get('brq_invoicenumber'))) {
            return null;
        }

        $invoice = str_replace(IdealQrPaymentHandler::IDEAL_QR_INVOICE_PREFIX, '', (string) $request->request->get('brq_invoicenumber'));

        return $this->idealQrRepository->findByInvoice((int) $invoice, $salesChannelContext);
    }

    /**
     * Builds the sales channel context the push is processed in, for the sales channel
     * named in the API push URL. Nothing from the push body is used here. An unknown sales
     * channel id surfaces as a Shopware API error response (not a 200), so Buckaroo retries
     * the push instead of marking it delivered.
     */
    private function createPushSalesChannelContext(string $salesChannelId, Context $context): SalesChannelContext
    {
        return $this->salesChannelContextService->get(
            new SalesChannelContextServiceParameters(
                $salesChannelId,
                'buckaroo-push-' . bin2hex(random_bytes(16)),
                null,
                null,
                null,
                $context
            )
        );
    }

    private function handlePush(
        Request $request,
        SalesChannelContext $salesChannelContext,
        ?string &$claimedPushKey
    ): JsonResponse {
        $this->logger->info(__METHOD__ . '|1|', $this->getPushLogContext($request));

        $salesChannelId = $salesChannelContext->getSalesChannelId();

        /*
         * The Buckaroo signature is the only thing that authenticates a push. It is therefore
         * verified before a single push parameter is acted on, and there is deliberately no
         * exception to it: until the signature over the body has been verified the whole body
         * is attacker controlled, so no parameter in it - iDEAL Fast Checkout included - can
         * be trusted to grant itself an exemption.
         */
        if (!$this->signatureValidationService->validateSignature(
            $request,
            $salesChannelId
        )) {
            $this->logger->info(__METHOD__ . '|5|');

            return $this->response('buckaroo.messages.signatureIncorrect', false);
        }

        // The fields that identify the push are read as they were signed, not as posted.
        $pushData = $this->signatureValidationService->getSignedPushData($request);

        if (!$this->isPushMessage($pushData)) {
            $this->logger->warning(__METHOD__ . '|Push rejected: no push mutation type or transaction type|');

            return $this->response('buckaroo.messages.paymentError', false);
        }

        $pushKey = $this->getProcessedPushKey($pushData);
        if ($pushKey === null) {
            $this->logger->warning(__METHOD__ . '|Push rejected: no transaction key or status code|');

            return $this->response('buckaroo.messages.paymentError', false);
        }

        $status = $this->getPushValue($pushData, 'brq_statuscode');
        $context = $salesChannelContext->getContext();

        $brqAmount = (float) $request->request->get('brq_amount');
        $brqOrderId = (string) $request->request->get('ADD_orderId');
        if ($request->request->has('brq_AdditionalParameters_orderId')) {
            $brqOrderId = (string) $request->request->get('brq_AdditionalParameters_orderId');
        }

        $brqAmountCredit = (float) $request->request->get('brq_amount_credit', 0);
        $brqInvoicenumber = (string) $request->request->get('brq_invoicenumber');
        $orderTransactionId = (string) $request->request->get('ADD_orderTransactionId');
        if ($request->request->has('brq_AdditionalParameters_orderTransactionId')) {
            $orderTransactionId = (string) $request->request->get('brq_AdditionalParameters_orderTransactionId');
        }

        $brqTransactionType = $this->getPushValue($pushData, 'brq_transaction_type');
        $paymentMethod = (string) $request->request->get('brq_primary_service');
        $mutationType = $this->getPushValue($pushData, 'brq_mutationtype');
        $brqPaymentMethod = (string) $request->request->get('brq_transaction_method');
        $originalTransactionKey = $this->getPushValue($pushData, 'brq_transactions');

        if ($this->isIdealQrRequest($request)) {
            $entity = $this->getIdealQrEntity($request, $salesChannelContext);
            if ($entity !== null) {
                $brqOrderId = $entity->getOrderId();
                $orderTransactionId = $entity->getOrderTransactionId();
            }
        }

        // Fallback: If orderId or orderTransactionId are missing, try to lookup by order number
        if (empty($brqOrderId) || empty($orderTransactionId)) {
            if (!empty($brqInvoicenumber)) {
                $this->logger->info(__METHOD__ . '|Attempting order lookup by invoice number|' . $brqInvoicenumber);
                $order = $this->checkoutHelper->getOrderByOrderNumber($brqInvoicenumber, $context, $salesChannelId);
                if ($order !== null) {
                    $brqOrderId = $order->getId();
                    $lastTransactionId = $this->transactionService->getLastTransactionId($order);
                    if ($lastTransactionId !== null) {
                        $orderTransactionId = $lastTransactionId;
                        $this->logger->info(__METHOD__ . '|Order found by invoice number|orderId:' . $brqOrderId . '|transactionId:' . $orderTransactionId);
                    }
                }
            }
        }

        if (empty($brqOrderId) || empty($orderTransactionId)) {
            $this->logger->warning(__METHOD__ . '|Missing order or transaction ID|orderId:' . $brqOrderId . '|transactionId:' . $orderTransactionId . '|invoice:' . $brqInvoicenumber);

            return $this->response('buckaroo.messages.paymentError', false);
        }

        $orderTransaction = $this->findPushOrderTransaction(
            $request,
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
        if (!$this->claimPush($pushKey, $orderTransaction)) {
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

        // An invoice push is complete once its PushProcessingEvent listeners (the Subscriptions
        // plugin) have run, and nothing below applies to it. Its claim is kept, so a Buckaroo
        // retry of the same invoice event is not handled twice; a failure still releases it in
        // pushBuckaroo(), so a retry after an error is processed.
        if ($this->isInvoicePush($pushData)) {
            return $this->response('buckaroo.messages.pushInterrupted');
        }

        if (!$event->canContinue()) {
            $this->releaseProcessedPush($pushKey);

            return $this->response('buckaroo.messages.pushInterrupted');
        }
        // end handle event

        if (
            in_array($brqTransactionType, self::AUTHORIZE_REQUESTS, true)
        ) {
            $this->setStatusAuthorized($orderTransactionId, $salesChannelContext, $request, $status);
        }

        // skip mutationType Informational except for group transactions
        if (
            $mutationType === ResponseStatus::BUCKAROO_MUTATION_TYPE_INFORMATIONAL
            && $brqTransactionType !== 'I150'
        ) {
            $this->logger->info(__METHOD__ . '|5.1|');
            $data = [
                'originalTransactionKey' => $originalTransactionKey,
                'brqPaymentMethod' => $brqPaymentMethod,
                'brqInvoicenumber' => $brqInvoicenumber,
            ];

            // For Klarna (MoR), the informational authorize push carries the DataRequestKey
            // needed for all follow-up actions (capture/pay, cancel, etc.).
            // If we skip it here without persisting, the key is never stored and capture fails
            // with Buckaroo error 491 "Parameter 'DataRequestKey' is empty".
            if ($paymentMethod && strtolower($paymentMethod) === 'klarna') {
                $dataRequestKey = $request->request->get('brq_SERVICE_klarna_DataRequestKey')
                    ?: $request->request->get('brq_DataRequest')
                    ?: $request->request->get('brq_datarequest')
                    ?: $request->request->get('brq_datarequest_');
                if (!empty($dataRequestKey)) {
                    $data['dataRequestKey'] = $dataRequestKey;
                }
            }

            $this->transactionService->saveTransactionData($orderTransactionId, $context, $data);

            return $this->response('buckaroo.messages.skipInformational');
        }
        if (
            !empty($request->request->get('brq_transaction_method'))
            && ($request->request->get('brq_transaction_method') === 'paypal')
            && ($status === ResponseStatus::BUCKAROO_STATUSCODE_PENDING_PROCESSING)
        ) {
            $status = ResponseStatus::BUCKAROO_STATUSCODE_CANCELLED_BY_USER;
        }

        $order = $this->checkoutHelper->getOrderById($brqOrderId, $context);

        if ($order === null) {
            return $this->response('buckaroo.messages.paymentError', false);
        }

        if ($brqTransactionType !== ResponseStatus::BUCKAROO_AUTHORIZE_TYPE_GROUP_TRANSACTION) {
            $this->logger->info(__METHOD__ . '|10|');
            $this->checkoutHelper->saveBuckarooTransaction($request, $context, $brqOrderId, $orderTransactionId);
        }

        if ($this->isKlarnaReservationCancelPush($pushData, $paymentMethod, $order, $context)) {
            return $this->handleKlarnaReservationCancelPush($status, $orderTransactionId, $context);
        }

        if ($this->isReservationPushForUnauthorizablePayment($pushData, $status, $orderTransactionId, $context)) {
            return $this->handleReservationPushForUnauthorizablePayment(
                $pushData,
                $status,
                $orderTransactionId,
                $context
            );
        }

        $totalPrice = $order->getPrice()->getTotalPrice();

        // Check if the push is a refund request or cancel authorize
        if ($brqAmountCredit > 0) {
            $this->logger->info(__METHOD__ . '|15|', [$brqAmountCredit]);
            if (
                $status !== ResponseStatus::BUCKAROO_STATUSCODE_SUCCESS
                && $brqTransactionType === ResponseStatus::BUCKAROO_AUTHORIZE_TYPE_CANCEL
            ) {
                $this->logger->info(__METHOD__ . '|20|');

                return $this->response('buckaroo.messages.paymentCancelled');
            }

            $this->logger->info(__METHOD__ . '|23|', [$brqAmountCredit, $totalPrice]);

            $status = $this->refundPushService->registerRefund(
                $orderTransactionId,
                $brqAmountCredit,
                $totalPrice,
                $context
            );

            $this->logger->info(__METHOD__ . '|25|', [$status]);

            return $this->response('buckaroo.messages.refundSuccessful');
        }

        // skip any giftcard pushes
        if ($request->request->has('brq_relatedtransaction_partialpayment')) {
            return $this->response('buckaroo.messages.giftcards.skippedPush');
        }

        if ($status === ResponseStatus::BUCKAROO_STATUSCODE_SUCCESS) {
            $this->logger->info(__METHOD__ . '|30|');
            try {
                $orderReopened = false;
                if ($this->stateTransitionService->isOrderState($order, ['cancel'])) {
                    if (!$this->isStoredTransactionKey($orderTransaction, $originalTransactionKey)) {
                        $this->logger->warning(
                            __METHOD__ . '|Push not applied: cancelled order, other transaction|orderId:' . $brqOrderId
                        );

                        return $this->response('buckaroo.messages.paymentError', false);
                    }
                    $this->logger->info(__METHOD__ . '|35|');
                    $this->stateTransitionService->changeOrderStatus($order, $context, 'reopen');
                    $orderReopened = true;
                }

                if ($this->stateTransitionService->isTransitionPaymentState(
                    ['refunded', 'partial_refunded'],
                    $orderTransactionId,
                    $context
                )) {
                    $this->logger->info(__METHOD__ . '|40|');

                    return $this->response('buckaroo.messages.paymentUpdatedEarlier');
                }

                $lastTransactionId = $this->transactionService->getLastTransactionId($order);

                if ($lastTransactionId) {
                    $this->transactionService->updateTransactionCustomFields($lastTransactionId, [
                        'originalTransactionKey' => $originalTransactionKey,
                    ], $context);
                }

                $customFields = $this->transactionService->getCustomFields($order, $context);
                $paymentSuccesStatus = $this->getPaymentSuccessStatus($salesChannelId);
                $alreadyPaid = round($brqAmount + ($customFields['alreadyPaid'] ?? 0), 2);
                $paymentState = ($alreadyPaid >= round($totalPrice, 2)) ? $paymentSuccesStatus : 'pay_partially';
                $data = [];
                if ($paymentMethod && in_array(strtolower($paymentMethod), ['klarnakp', 'klarna'])) {
                    $this->logger->info(__METHOD__ . '|42|');
                    $paymentState = 'authorize';
                    if (strtolower($paymentMethod) === 'klarnakp') {
                        $data['reservationNumber'] = $request->request->get('brq_SERVICE_klarnakp_ReservationNumber');
                        $originalTransactionKey = $request->request->get('brq_SERVICE_klarnakp_AutoPayTransactionKey');
                    } else {
                        // brq_SERVICE_klarna_DataRequestKey is the Klarna-specific DataRequestKey
                        // from the Reserve push Services parameters, used for all follow-up actions.
                        // brq_DataRequest / brq_datarequest (Buckaroo sends lowercase for MoR) is the
                        // fallback overall DataRequest transaction key.
                        // brq_datarequest_ (trailing underscore) is a variant some Buckaroo account
                        // configurations send alongside or instead of brq_datarequest.
                        $data['dataRequestKey'] = $request->request->get('brq_SERVICE_klarna_DataRequestKey')
                            ?: $request->request->get('brq_DataRequest')
                            ?: $request->request->get('brq_datarequest')
                            ?: $request->request->get('brq_datarequest_');
                        // When the authorize transition is no longer available the transaction is
                        // already in authorized state, meaning this is a capture (pay) push.
                        if (!$this->stateTransitionService->canTransitionStatus('authorize', $orderTransactionId, $context)) {
                            $paymentState = $paymentSuccesStatus;
                            // This success push confirms the Klarna MoR capture (Pay on the
                            // reservation). Record it durably and release the in-flight
                            // marker, so no capture-on-shipment trigger (state_enter, DAL
                            // write, or a later shipment) can ever send a second Pay —
                            // Buckaroo rejects those with OrderService_Capture_InvalidOrderStatus.
                            $data['captured'] = 1;
                            $data[CaptureService::CAPTURE_INITIATED] = 0;
                        }
                    }
                }
                // The engine may have paid the Klarna KP reservation itself (AutoPay) or
                // it may have been paid in the Plaza. Record that, otherwise
                // capture-on-shipment keeps retrying a Pay on a FullyCaptured
                // reservation and Buckaroo answers 491.
                if (KlarnaKpCaptureDetector::isEngineCapture($request)) {
                    $this->logger->info(
                        __METHOD__ . '|44|Klarna KP reservation already captured by the payment engine'
                    );
                    $data['captured'] = 1;
                }

                if (
                    $paymentState !== 'authorize'
                    && $this->isCaptureOfAuthorization($brqTransactionType, $orderTransactionId, $context)
                ) {
                    $this->logger->info(__METHOD__ . '|44.1|Authorized payment captured');
                    $data['captured'] = 1;
                    $data[CaptureService::CAPTURE_INITIATED] = 0;
                }

                $this->logger->info(__METHOD__ . '|45|', [$paymentState, $brqAmount, $totalPrice]);

                // Record the capture before the payment state changes. The transition runs
                // flows and other subscribers (e.g. an integration that writes the order
                // delivery again), and a capture-on-shipment trigger fired from there must
                // already see the capture, otherwise it sends a second Pay for the same
                // reservation. Only these idempotent flags are saved early: the rest of
                // $data (alreadyPaid) is saved after the transition, as before.
                $captureData = array_intersect_key(
                    $data,
                    array_flip(['captured', CaptureService::CAPTURE_INITIATED])
                );
                if (isset($captureData['captured'])) {
                    $this->transactionService->saveTransactionData(
                        $orderTransactionId,
                        $context,
                        $captureData
                    );
                }

                $this->setPaymentState(
                    $paymentState,
                    $orderTransactionId,
                    $salesChannelContext,
                    $request
                );

                $paymentMethodCode = $paymentMethod ? $paymentMethod : $request->request->get('brq_transaction_method');
                $data = array_merge($data, [
                    'originalTransactionKey' => $originalTransactionKey,
                    'brqPaymentMethod' => $paymentMethodCode,
                    'alreadyPaid' => $alreadyPaid,
                ]);

                $this->transactionService->saveTransactionData(
                    $orderTransactionId,
                    $context,
                    $data
                );

                // The order shows the mode of its current payment, not of an earlier attempt.
                if ($orderTransactionId === $lastTransactionId) {
                    $this->checkoutHelper->setPaymentInTestMode(
                        $order,
                        $this->isTestPush($pushData),
                        $context
                    );
                }

                $this->applyOrderStatusAfterPayment(
                    $order,
                    $context,
                    $salesChannelId,
                    $paymentState === $paymentSuccesStatus,
                    $orderReopened
                );

                $this->logger->info(__METHOD__ . '|50.1|');
                if (!$this->invoiceService->isInvoiced($brqOrderId, $context)) {
                    $this->logger->info(__METHOD__ . '|50.2|');
                    if (round($brqAmount, 2) === round($totalPrice, 2)) {
                        $this->invoiceService->generateInvoice(
                            $order,
                            $context,
                            $salesChannelId
                        );
                    }
                }
            } catch (\Throwable $exception) {
                $this->logger->info(__METHOD__ . '|55|');
                throw PaymentException::asyncProcessInterrupted(
                    $orderTransactionId,
                    $exception->getMessage(),
                    $exception
                );
            }
            $this->logger->info(__METHOD__ . '|60|');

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
                ResponseStatus::BUCKAROO_STATUSCODE_CANCELLED_BY_USER,
            ]
        )) {
            if (
                $this->stateTransitionService->isTransitionPaymentState(
                    self::SETTLED_PAYMENT_STATES,
                    $orderTransactionId,
                    $context
                )
                || $this->stateTransitionService->isOrderPaid($order)
            ) {
                $this->logger->info(
                    __METHOD__ . '|Failure push ignored because the transaction is already settled'
                );

                return $this->response('buckaroo.messages.skippedPush');
            }
            if ($this->stateTransitionService->canTransitionStatus('fail', $orderTransactionId, $context)) {
                $this->setPaymentState('fail', $orderTransactionId, $salesChannelContext, $request);
            } elseif ($this->stateTransitionService->canTransitionStatus('cancelled', $orderTransactionId, $context)) {
                $this->setPaymentState('cancelled', $orderTransactionId, $salesChannelContext, $request);
            } else {
                $this->logger->warning(__METHOD__ . '|Illegal transition prevented for failure push', [
                    'orderTransactionId' => $orderTransactionId,
                ]);

                return $this->response('buckaroo.messages.skippedPush');
            }

            if ($this->isCancelOrderOnFailedPaymentEnabled($salesChannelId)) {
                $this->stateTransitionService->changeOrderStatus($order, $context, 'cancel');
                $this->stateTransitionService->changeDeliveryStatus($order, $context, 'cancel');
            }

            return $this->response('buckaroo.messages.orderCancelled');
        }

        if ($status === ResponseStatus::BUCKAROO_STATUSCODE_CANCELLED_BY_USER) {
            if (
                $this->stateTransitionService->isTransitionPaymentState(
                    self::SETTLED_PAYMENT_STATES,
                    $orderTransactionId,
                    $context
                )
                || $this->stateTransitionService->isOrderPaid($order)
            ) {
                $this->logger->info(__METHOD__ . '|Push ignored because order is already paid');

                return $this->response('buckaroo.messages.skippedPush');
            }
        }

        return $this->response('buckaroo.messages.paymentError', false);
    }

    /**
     * Klarna (MoR) confirms a released reservation (CancelReservation) with a push of its own.
     * That push is not a payment: it must not reopen the order the merchant cancelled, and it
     * must not be read as the confirmation of a capture.
     *
     * The push is recognised by its action code, or by the reservation already being released
     * by OrderStateChangeEvent: after that no Klarna MoR push can be a payment for the order.
     *
     * @param array<mixed> $pushData
     */
    private function isKlarnaReservationCancelPush(
        array $pushData,
        string $paymentMethod,
        OrderEntity $order,
        Context $context
    ): bool {
        if (strtolower($paymentMethod) !== 'klarna') {
            return false;
        }

        if (strcasecmp($this->getPushActionCode($pushData), KlarnaMorService::ACTION_CANCEL_RESERVATION) === 0) {
            return true;
        }

        $customFields = $this->transactionService->getCustomFields($order, $context);

        return ($customFields['reservationCancelled'] ?? null) === true;
    }

    private function handleKlarnaReservationCancelPush(
        string $status,
        string $orderTransactionId,
        Context $context
    ): JsonResponse {
        if ($status !== ResponseStatus::BUCKAROO_STATUSCODE_SUCCESS) {
            $this->logger->warning(__METHOD__ . '|Klarna reservation cancellation push reported a failure', [
                'orderTransactionId' => $orderTransactionId,
                'statusCode' => $status,
            ]);

            return $this->response('buckaroo.messages.skippedPush');
        }

        $this->logger->info(__METHOD__ . '|Klarna reservation cancellation confirmed', [
            'orderTransactionId' => $orderTransactionId,
        ]);

        $this->transactionService->saveTransactionData(
            $orderTransactionId,
            $context,
            ['reservationCancelled' => true]
        );

        return $this->response('buckaroo.messages.skippedPush');
    }

    /**
     * Klarna (MoR) confirms, updates and extends a reservation, and adds shipping info to it,
     * with data request pushes. Only the Pay on the reservation captures it, so such a push
     * for a payment that can no longer be authorized (authorized, settled, failed or
     * cancelled) is not the capture and must not change the payment.
     *
     * A rejected or pending UpdateReservation, ExtendReservation or AddShippingInfo only
     * concerns that follow-up action: the reservation itself is still valid, so the payment
     * is left as it is as well. A Reserve that is not successful keeps the normal handling.
     *
     * @param array<mixed> $pushData
     */
    private function isReservationPushForUnauthorizablePayment(
        array $pushData,
        string $status,
        string $orderTransactionId,
        Context $context
    ): bool {
        if (!$this->isDataRequestPush($pushData) || $this->isKlarnaKpPush($pushData)) {
            return false;
        }

        $action = $this->getPushActionCode($pushData);
        foreach (self::KLARNA_RESERVATION_ACTIONS as $reservationAction) {
            if (strcasecmp($action, $reservationAction) !== 0) {
                continue;
            }

            if (
                $status !== ResponseStatus::BUCKAROO_STATUSCODE_SUCCESS
                && strcasecmp($action, self::KLARNA_RESERVE_ACTION) === 0
            ) {
                return false;
            }

            return !$this->stateTransitionService->canTransitionStatus('authorize', $orderTransactionId, $context);
        }

        return false;
    }

    /**
     * The payment is left as it is. When a Reserve push arrives and no data request key is
     * stored yet on the transaction the push names (the payment failed or was cancelled
     * first, or the processing of the first Reserve push stopped after the payment was
     * authorized), the key is stored there.
     *
     * The payment method is stored as well only while the payment is authorized: capture on
     * shipment needs it for this reservation. A failed or cancelled payment does not get it,
     * so capture on shipment never sends a Pay for it; the automatic release recognises a
     * cancelled Klarna payment by its payment method instead.
     *
     * @param array<mixed> $pushData
     */
    private function handleReservationPushForUnauthorizablePayment(
        array $pushData,
        string $status,
        string $orderTransactionId,
        Context $context
    ): JsonResponse {
        $logContext = [
            'orderTransactionId' => $orderTransactionId,
            'action' => $this->getPushActionCode($pushData),
        ];

        if ($status !== ResponseStatus::BUCKAROO_STATUSCODE_SUCCESS) {
            if (in_array($status, self::RESERVATION_PUSH_FAILURE_STATUSES, true)) {
                $this->logger->warning(
                    __METHOD__ . '|Klarna reservation push reported a failure, payment left unchanged',
                    $logContext + ['statusCode' => $status]
                );
            } else {
                $this->logger->info(
                    __METHOD__ . '|Klarna reservation push not final yet, payment left unchanged',
                    $logContext + ['statusCode' => $status]
                );
            }

            return $this->response('buckaroo.messages.skippedPush');
        }

        if (strcasecmp($this->getPushActionCode($pushData), self::KLARNA_RESERVE_ACTION) === 0) {
            $this->storeReservationDetails($pushData, $orderTransactionId, $context);
        }

        if ($this->stateTransitionService->isTransitionPaymentState(['authorize'], $orderTransactionId, $context)) {
            $this->logger->info(__METHOD__ . '|Reservation push for an authorized payment skipped', $logContext);
        } else {
            $this->logger->warning(
                __METHOD__ . '|Reservation push for a payment that cannot be authorized skipped',
                $logContext
            );
        }

        return $this->response('buckaroo.messages.skippedPush');
    }

    /**
     * @param array<mixed> $pushData
     */
    private function storeReservationDetails(array $pushData, string $orderTransactionId, Context $context): void
    {
        $customFields = $this->transactionService
            ->getOrderTransactionById($context, $orderTransactionId)
            ?->getCustomFields() ?? [];

        $data = [];

        $storedKey = $customFields['dataRequestKey'] ?? '';
        if (!is_string($storedKey) || $storedKey === '') {
            $data['dataRequestKey'] = trim($this->getPushValue($pushData, 'brq_SERVICE_klarna_DataRequestKey'))
                ?: $this->getDataRequestKey($pushData);
        }

        $storedMethod = $customFields['brqPaymentMethod'] ?? '';
        if (
            (!is_string($storedMethod) || $storedMethod === '')
            && $this->stateTransitionService->isTransitionPaymentState(['authorize'], $orderTransactionId, $context)
        ) {
            $data['brqPaymentMethod'] = 'klarna';
        }

        if ($data !== []) {
            $this->transactionService->saveTransactionData($orderTransactionId, $context, $data);
        }
    }

    /**
     * Klarna KP pushes name their method klarnakp: in brq_primary_service on the reserve push,
     * in brq_transaction_method on the financial pushes.
     *
     * @param array<mixed> $pushData
     */
    private function isKlarnaKpPush(array $pushData): bool
    {
        foreach (['brq_primary_service', 'brq_transaction_method'] as $field) {
            if (strtolower(trim($this->getPushValue($pushData, $field))) === 'klarnakp') {
                return true;
            }
        }

        return false;
    }

    /**
     * The action of the push, e.g. Reserve, Pay or CancelReservation. Form pushes name the
     * field brq_action or brq_actioncode, in varying case.
     *
     * @param array<mixed> $pushData
     */
    private function getPushActionCode(array $pushData): string
    {
        foreach ($pushData as $field => $value) {
            if (
                in_array(strtolower((string) $field), ['brq_action', 'brq_actioncode'], true)
                && is_string($value)
                && trim($value) !== ''
            ) {
                return trim($value);
            }
        }

        return '';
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

                return $status !== null && is_scalar($status) ? (string) $status : 'authorize';
            }
        }

        return 'authorize';
    }

    private function setStatusAuthorized(
        string $orderTransactionId,
        SalesChannelContext $salesChannelContext,
        Request $request,
        string $status
    ): void {
        if ($this->stateTransitionService->isTransitionPaymentState(
            self::SETTLED_PAYMENT_STATES,
            $orderTransactionId,
            $salesChannelContext->getContext()
        )) {
            return;
        }

        $orderStatus = null;
        if ($status === ResponseStatus::BUCKAROO_STATUSCODE_SUCCESS) {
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
                ResponseStatus::BUCKAROO_STATUSCODE_REJECTED,
            ]
        )) {
            // Only set fail if transition is available; otherwise keep null and let caller decide
            if ($this->stateTransitionService->canTransitionStatus('fail', $orderTransactionId, $salesChannelContext->getContext())) {
                $orderStatus = 'fail';
            } elseif ($this->stateTransitionService->canTransitionStatus('cancelled', $orderTransactionId, $salesChannelContext->getContext())) {
                $orderStatus = 'cancelled';
            } else {
                $orderStatus = null;
            }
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

    /**
     * A successful push that settles an authorized payment is its capture, whether the
     * capture was sent from the shop or made in Buckaroo Plaza. A capture made in Plaza
     * never passes through CaptureService, so this is the only place it is recorded;
     * without it capture on shipment sends a second capture, which Buckaroo rejects.
     * The authorization push itself is not a capture.
     */
    private function isCaptureOfAuthorization(
        string $transactionType,
        string $orderTransactionId,
        Context $context
    ): bool {
        if (in_array($transactionType, self::AUTHORIZE_REQUESTS, true)) {
            return false;
        }

        return $this->stateTransitionService->isTransitionPaymentState(
            ['authorize'],
            $orderTransactionId,
            $context
        );
    }

    private function getPaymentSuccessStatus(string $salesChannelId): string
    {
        $status = $this->checkoutHelper->getSettingsValue('paymentSuccesStatus', $salesChannelId);
        if ($status !== null && is_string($status)) {
            return $status;
        }

        return 'completed';
    }

    /**
     * "Cancel order when payment fails". Also accepts the former select value "enabled".
     */
    private function isCancelOrderOnFailedPaymentEnabled(string $salesChannelId): bool
    {
        $value = $this->checkoutHelper->getSettingsValue('automaticallyCloseOpenOrders', $salesChannelId);

        return in_array($value, [true, 1, '1', 'true', 'enabled'], true);
    }

    /**
     * "Order status after payment": open (leave as is), process (In progress) or complete (Done).
     * Shopware only allows In progress from Open and Done from In progress, so an open order is
     * moved through In progress, and an order that is already further along is left alone.
     * An order that is only authorized or partially paid goes no further than In progress.
     * A cancelled order this push reopened is Open, although the loaded $order still says cancelled.
     */
    private function applyOrderStatusAfterPayment(
        OrderEntity $order,
        Context $context,
        string $salesChannelId,
        bool $isFullyPaid,
        bool $orderReopened = false
    ): void {
        $orderStatus = $this->checkoutHelper->getSettingsValue('orderStatus', $salesChannelId);
        $currentState = $orderReopened
            ? OrderStates::STATE_OPEN
            : $order->getStateMachineState()?->getTechnicalName();

        if ($orderStatus === 'complete' && !$isFullyPaid) {
            $orderStatus = 'process';
        }

        // Transitions per current order state that lead to the selected status
        $transitions = [
            'process' => [OrderStates::STATE_OPEN => ['process']],
            'complete' => [
                OrderStates::STATE_OPEN => ['process', 'complete'],
                OrderStates::STATE_IN_PROGRESS => ['complete'],
            ],
        ];

        if (!is_string($orderStatus) || !is_string($currentState)) {
            return;
        }

        foreach ($transitions[$orderStatus][$currentState] ?? [] as $transition) {
            $this->stateTransitionService->changeOrderStatus($order, $context, $transition);
        }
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
     */
    private function findPushOrderTransaction(
        Request $request,
        string $orderId,
        string $orderTransactionId,
        string $salesChannelId,
        Context $context
    ): ?OrderTransactionEntity {
        $order = $this->checkoutHelper->getOrderById($orderId, $context);
        if ($order === null) {
            $this->logger->warning(__METHOD__ . '|Push rejected: order not found|orderId:' . $orderId);

            return null;
        }

        if ($order->getSalesChannelId() !== $salesChannelId) {
            $this->logger->warning(
                __METHOD__ . '|Push rejected: order belongs to another sales channel|orderId:' . $orderId
            );

            return null;
        }

        $transactions = $order->getTransactions();
        $orderTransaction = $transactions?->get($orderTransactionId);
        if ($orderTransaction === null) {
            $this->logger->warning(
                __METHOD__ . '|Push rejected: transaction is not on the order|orderId:' . $orderId .
                '|transactionId:' . $orderTransactionId
            );

            return null;
        }

        if (!$this->isPushForWebsite($request, $salesChannelId)) {
            $this->logger->warning(
                __METHOD__ . '|Push rejected: website key does not match the sales channel|orderId:' . $orderId
            );

            return null;
        }

        if (!$this->isPushForEnvironment($request, $orderTransaction, $salesChannelId)) {
            $this->logger->warning(
                __METHOD__ . '|Push rejected: test push for a payment method configured live|orderId:' . $orderId .
                '|transactionId:' . $orderTransactionId
            );

            return null;
        }

        $currency = $this->getPushField($request, 'brq_currency', 'brq_Currency');
        $orderCurrency = $order->getCurrency()?->getIsoCode();
        if ($currency !== '' && strcasecmp($currency, (string) $orderCurrency) !== 0) {
            $this->logger->warning(
                __METHOD__ . '|Push rejected: currency does not match the order|orderId:' . $orderId .
                '|currency:' . $currency . '|orderCurrency:' . $orderCurrency
            );

            return null;
        }

        return $orderTransaction;
    }

    /**
     * A push that names a website key must name the one of the sales channel.
     */
    private function isPushForWebsite(Request $request, string $salesChannelId): bool
    {
        $websiteKey = $this->getPushField($request, 'brq_websitekey', 'brq_WebsiteKey');
        if ($websiteKey === '') {
            return true;
        }

        $configuredWebsiteKey = $this->checkoutHelper->getSettingsValue('websiteKey', $salesChannelId);

        return is_scalar($configuredWebsiteKey)
            && strcasecmp($websiteKey, trim((string) $configuredWebsiteKey)) === 0;
    }

    /**
     * A test push is only accepted for a payment method configured for the test environment.
     * Otherwise a payment made on the Buckaroo test environment, where no money is moved,
     * would mark the order paid, authorized or refunded.
     *
     * Only an explicit live value counts as a live push. The signature covers the decoded
     * value, so an encoded variant of a signed `true` must not pass as live.
     */
    private function isPushForEnvironment(
        Request $request,
        OrderTransactionEntity $orderTransaction,
        string $salesChannelId
    ): bool {
        $isLivePush = in_array(
            strtolower($this->getPushField($request, 'brq_test', 'brq_IsTest')),
            ['', 'false', '0'],
            true
        );
        if ($isLivePush) {
            return true;
        }

        $buckarooKey = $this->getBuckarooKey($orderTransaction);

        return $buckarooKey !== null && $this->checkoutHelper->isTestEnvironment($buckarooKey, $salesChannelId);
    }

    /**
     * Payment pushes name their metadata in lower case (brq_websitekey, brq_test, brq_currency);
     * subscription invoice pushes use PascalCase (brq_WebsiteKey, brq_IsTest, brq_Currency).
     * The first non-empty of the given fields is returned, trimmed.
     */
    private function getPushField(Request $request, string ...$fields): string
    {
        foreach ($fields as $field) {
            $value = $request->request->get($field);
            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return '';
    }

    /**
     * Whether the signed push comes from the Buckaroo test environment, read the same way
     * as in isPushForEnvironment(): only an explicit live value counts as live.
     *
     * @param array<mixed> $pushData
     */
    private function isTestPush(array $pushData): bool
    {
        return !in_array(
            strtolower(trim($this->getPushValue($pushData, 'brq_test'))),
            ['', 'false', '0'],
            true
        );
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
     * Record the push as processed, or return false when it already was.
     */
    private function claimPush(string $pushKey, OrderTransactionEntity $orderTransaction): bool
    {
        $processedPushes = $this->filterProcessedPushes($orderTransaction->getCustomFields() ?? []);
        if (in_array($pushKey, $processedPushes, true)
            || !$this->processedPushService->claim($pushKey, $orderTransaction->getId())
        ) {
            $this->logger->info(__METHOD__ . '|push already processed|' . $pushKey);

            return false;
        }

        return true;
    }

    /**
     * @return array<string, string>
     */
    private function getPushLogContext(Request $request): array
    {
        $context = [];
        foreach (self::LOGGED_PUSH_FIELDS as $field) {
            if ($request->request->has($field)) {
                $context[$field] = (string) $request->request->get($field);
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
     * @param array<mixed> $pushData
     */
    /**
     * Subscription invoice pushes (brq_Type RegularInvoice and friends) carry no mutation type,
     * transaction type, transaction key or status code: they are identified by the invoice key.
     * They are handled by listeners of PushProcessingEvent (the Subscriptions plugin creates the
     * recurring order and marks it paid from them), so they must reach that event.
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
            $this->pushStatusConfirmation === null
            || $this->getPushValue($pushData, 'brq_statuscode') !== ResponseStatus::BUCKAROO_STATUSCODE_SUCCESS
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
    private function getPushValue(array $pushData, string $field): string
    {
        $value = $pushData[$field] ?? '';

        return is_string($value) ? $value : '';
    }

    /**
     * @param array<mixed> $customFields
     *
     * @return array<int, string>
     */
    private function filterProcessedPushes(array $customFields): array
    {
        $processedPushes = $customFields[self::PROCESSED_PUSHES_FIELD] ?? [];

        if (!is_array($processedPushes)) {
            return [];
        }

        return array_values(array_filter($processedPushes, 'is_string'));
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
                __METHOD__ . '|could not release processed push|' . $pushKey . '|' . $exception->getMessage()
            );
        }
    }

    /**
     * The contact and address details are read as they were signed, not url-decoded again,
     * so a + in a phone number, e-mail address or street is kept.
     *
     * @param array<mixed> $pushData
     */
    private function updateIdealFastCheckout(
        Request $request,
        array $pushData,
        SalesChannelContext $salesChannelContext
    ): void {
        try {
            $orderTransactionId = (string) ($request->request->get('ADD_orderTransactionId') ??
                $request->request->get('brq_AdditionalParameters_orderTransactionId'));

            if (empty($orderTransactionId)) {
                $this->logger->warning(__METHOD__ . '|Missing orderTransactionId for Ideal Fast Checkout');

                return;
            }

            $context = $salesChannelContext->getContext();
            $order = $this->orderService
                ->setSaleChannelContext($salesChannelContext)
                ->getOrderById(
                    (string) ($request->request->get('ADD_orderId') ??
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
                'first_name' => $this->getPushValue($pushData, 'brq_SERVICE_ideal_ContactDetailsFirstName'),
                'last_name' => $this->getPushValue($pushData, 'brq_SERVICE_ideal_ContactDetailsLastName'),
                'email' => $this->getPushValue($pushData, 'brq_SERVICE_ideal_ContactDetailsEmail'),
                'country_code' => $countryId,
            ];

            $billingData = [
                'firstName' => $this->getPushValue($pushData, 'brq_SERVICE_ideal_InvoiceAddressFirstName'),
                'lastName' => $this->getPushValue($pushData, 'brq_SERVICE_ideal_InvoiceAddressLastName'),
                'street' => $this->getPushValue($pushData, 'brq_SERVICE_ideal_InvoiceAddressStreet'),
                'zipcode' => $this->getPushValue($pushData, 'brq_SERVICE_ideal_InvoiceAddressPostalCode'),
                'city' => $this->getPushValue($pushData, 'brq_SERVICE_ideal_InvoiceAddressCity'),
                'company' => $this->getPushValue($pushData, 'brq_SERVICE_ideal_InvoiceAddressCompanyName'),
                'country_code' => $countryId,
            ];

            $shippingData = [
                'firstName' => $this->getPushValue($pushData, 'brq_SERVICE_ideal_ShippingAddressFirstName'),
                'lastName' => $this->getPushValue($pushData, 'brq_SERVICE_ideal_ShippingAddressLastName'),
                'street' => $this->getPushValue($pushData, 'brq_SERVICE_ideal_ShippingAddressStreet'),
                'zipcode' => $this->getPushValue($pushData, 'brq_SERVICE_ideal_ShippingAddressPostalCode'),
                'city' => $this->getPushValue($pushData, 'brq_SERVICE_ideal_ShippingAddressCity'),
                'company' => $this->getPushValue($pushData, 'brq_SERVICE_ideal_ShippingAddressCompanyName'),
                'country_code' => $countryId,
            ];

            if ($customer != null) {
                $this->customerService
                    ->setSaleChannelContext($salesChannelContext)
                    ->updateDummyCustomerFromPush($order, $customer, $customerData, $billingData, $shippingData, $context);

                $this->orderService->updateOrderAddresses($order, $billingData, $shippingData, $countryId, $context);

                $this->logger->info(__METHOD__ . '|Customer and order addresses updated for Ideal Fast Checkout', [
                    'customerId' => $customer->getId(),
                ]);
            }
        } catch (\Exception $e) {
            $this->logger->error(__METHOD__ . '|Exception occurred: ' . $e->getMessage());
        }
    }
}
