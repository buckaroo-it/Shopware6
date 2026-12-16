<?php

declare(strict_types=1);

namespace Buckaroo\Shopware6\Service;

use Buckaroo\Shopware6\Buckaroo\Client;
use Buckaroo\Shopware6\Buckaroo\ClientResponseInterface;
use Buckaroo\Shopware6\Entity\Transaction\BuckarooTransactionEntityRepository;
use Buckaroo\Shopware6\Helpers\Constants\IPProtocolVersion;
use Buckaroo\Shopware6\Service\Buckaroo\ClientService;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

class RefundService
{
    protected TransactionService $transactionService;

    protected TranslatorInterface $translator;

    protected BuckarooTransactionEntityRepository $buckarooTransactionEntityRepository;

    protected SettingsService $settingsService;

    protected UrlService $urlService;

    protected StateTransitionService $stateTransitionService;

    protected ClientService $clientService;

    protected FormatRequestParamService $formatRequestParamService;

    protected RefundPushService $refundPushService;

    public function __construct(
        BuckarooTransactionEntityRepository $buckarooTransactionEntityRepository,
        SettingsService $settingsService,
        TransactionService $transactionService,
        UrlService $urlService,
        StateTransitionService $stateTransitionService,
        TranslatorInterface $translator,
        ClientService $clientService,
        FormatRequestParamService $formatRequestParamService,
        RefundPushService $refundPushService
    ) {
        $this->buckarooTransactionEntityRepository = $buckarooTransactionEntityRepository;
        $this->transactionService = $transactionService;
        $this->settingsService = $settingsService;
        $this->urlService = $urlService;
        $this->stateTransitionService = $stateTransitionService;
        $this->translator = $translator;
        $this->clientService = $clientService;
        $this->formatRequestParamService = $formatRequestParamService;
        $this->refundPushService = $refundPushService;
    }

    public function refundAll(
        Request $request,
        OrderEntity $order,
        Context $context,
        array $transactionsToRefund
    ): array {
        if (!$this->transactionService->isBuckarooPaymentMethod($order)) {
            return [];
        }

        $orderItems = $request->get('orderItems');

        if (!is_array($orderItems)) {
            throw new \InvalidArgumentException('OrderItems must be an array');
        }

        $customFields = $this->transactionService->getCustomFields($order, $context);
        $configCode = $this->getConfigCode($customFields);
        $validationErrors = $this->validate($order, $customFields);

        if ($validationErrors !== null) {
            return [$validationErrors];
        }

        if (!$this->hasValidItemAmounts($orderItems)) {
            return [[
                'status' => false,
                'message' => $this->translator->trans('buckaroo-payment.paylink.invalid_amount'),
            ]];
        }

        $amountRemaining = $this->getMaxAmount(
            $orderItems,
            $request->get('customRefundAmount'),
        );

        if ($amountRemaining <= 0) {
            return [[
                'status' => false,
                'message' => $this->translator->trans('buckaroo-payment.paylink.invalid_amount'),
            ]];
        }

        $responses = [];
        foreach ($transactionsToRefund as $item) {
            if ($amountRemaining <= 0) {
                break;
            }

            if (is_array($item) && isset($item['amount']) && is_scalar($item['amount'])) {
                $amount = round((float) $item['amount'], 2);

                $diff = $amountRemaining - $amount;

                if ($diff < 0) {
                    $amount = $amountRemaining;
                    $amountRemaining = 0;
                } else {
                    $amountRemaining = round($diff, 2);
                }

                if ($amount <= 0) {
                    continue;
                }

                if (
                    $configCode === 'giftcards'
                    && $amount < (float) $item['amount']
                    && isset($item['transaction_method'])
                    && $item['transaction_method'] !== 'fashioncheque'
                ) {
                    $responses[] = [
                        'status' => false,
                        'message' => $this->translator->trans('buckaroo-payment.refund.giftcard_partial_not_allowed'),
                        'amount' => sprintf('%s %s', (float) $item['amount'], $this->getCurrencyIso($order)),
                    ];
                    continue;
                }

                $responses[] = $this->refund(
                    $request,
                    $order,
                    $context,
                    $item,
                    $amount,
                    $configCode,
                    $orderItems
                );
            }
        }

        return $responses;
    }

    /**
     * Do a buckaroo refund request
     *
     * @param array<mixed> $transaction
     * @param array<mixed> $orderItems
     *
     * @return array<mixed>|null
     */
    public function refund(
        Request $request,
        OrderEntity $order,
        Context $context,
        array $transaction,
        float $amount,
        string $configCode,
        array $orderItems
    ): ?array {
        $transactionKey = $transaction['transactions'] ?? null;
        $transactionId = $transaction['id'] ?? null;

        if (
            !is_scalar($transactionKey) || (string) $transactionKey === ''
            || !is_scalar($transactionId) || (string) $transactionId === ''
        ) {
            return [
                'status' => false,
                'message' => $this->translator->trans('buckaroo-payment.missing_transaction'),
            ];
        }

        $methodPayload = $this->getMethodPayload(
            $order,
            $amount,
            $configCode,
            $transaction,
            $orderItems
        );

        $client = $this->getClient(
            $configCode,
            $order->getSalesChannelId()
        )
            ->setAction('refund')
            ->setPayload(
                array_merge_recursive(
                    $this->getCommonRequestPayload(
                        $request,
                        $order,
                        $context,
                        $transactionKey,
                        $amount
                    ),
                    $methodPayload
                )
            );

        if (
            $configCode === 'giftcards'
            && isset($transaction['transaction_method'])
            && is_string($transaction['transaction_method'])
        ) {
            $client->setPaymentCode($transaction['transaction_method']);
        }

        // Override payByBank if transaction was made with ideal
        if ($configCode === 'paybybank' && ($transaction['transaction_method'] ?? null) === 'ideal') {
            $client->setPaymentCode('ideal');
        }

        return $this->handleResponse(
            $client->execute(),
            $order,
            $context,
            $orderItems,
            $transactionId,
            $amount,
            $this->refundsSelectedLines(
                $request->get('customRefundAmount'),
                $orderItems,
                $amount,
                $configCode,
                $methodPayload
            )
        );
    }

    /**
     * @param array<mixed> $orderItems
     * @param mixed $customRefundAmount
     */
    public function getMaxAmount(
        array $orderItems,
        $customRefundAmount
    ): float {
        $amount = 0;

        $customAmount = $this->getCustomRefundAmount($customRefundAmount);
        if ($customAmount > 0) {
            $amount = $customAmount;
        } else {
            if (!empty($orderItems)) {
                foreach ($orderItems as $orderItem) {
                    if (
                        is_array($orderItem)
                        && isset($orderItem['totalAmount'])
                        && is_numeric($orderItem['totalAmount'])
                    ) {
                        $amount = $amount + (float) $orderItem['totalAmount'];
                    }
                }
            }
        }

        return round($amount, 2);
    }

    /**
     * @param array<mixed> $customFields
     */
    public function getConfigCode(
        array $customFields
    ): string {
        $serviceName = $customFields['serviceName'] ?? null;
        if (!is_string($serviceName)) {
            throw new \InvalidArgumentException('Service name is not a string');
        }

        return $serviceName;
    }

    protected function getLastTransaction(OrderEntity $order): OrderTransactionEntity
    {
        $transactions = $order->getTransactions();

        if ($transactions === null) {
            throw new \InvalidArgumentException('Cannot find last transaction on order');
        }

        /** @var OrderTransactionEntity|null */
        $transaction = $transactions->last();

        if ($transaction === null) {
            throw new \InvalidArgumentException('Cannot find last transaction on order');
        }

        return $transaction;
    }

    protected function getCurrencyIso(OrderEntity $order): string
    {
        $currency = $order->getCurrency();
        if ($currency === null) {
            throw new \InvalidArgumentException('Cannot find currency on order');
        }

        return $currency->getIsoCode();
    }

    /**
     * Handle response from payment engine
     *
     * @param array<mixed> $orderItems
     * @param mixed $transactionId
     *
     * @return array<mixed>
     */
    private function handleResponse(
        ClientResponseInterface $response,
        OrderEntity $order,
        Context $context,
        array $orderItems,
        $transactionId,
        float $amount,
        bool $refundsSelectedLines
    ): array {
        if (!is_scalar($transactionId)) {
            throw new \InvalidArgumentException('Transaction id must be a string');
        }
        $transactionId = (string) $transactionId;

        $transaction = $this->getLastTransaction($order);

        if ($response->isSuccess()) {
            $status = ($amount < $order->getAmountTotal()) ? 'partial_refunded' : 'refunded';
            $this->stateTransitionService->transitionPaymentState($status, $transaction->getId(), $context);
            $this->refundPushService->saveTransactionData($transaction->getId(), $context, [$status => 1]);

            $amountCredit = 0;
            $bkTransaction = $this->buckarooTransactionEntityRepository->getById($transactionId, $context);
            if ($bkTransaction !== null && is_scalar($bkTransaction->get('amountCredit'))) {
                $amountCredit = (float) $bkTransaction->get('amountCredit');
            }

            // BTI-2319: rounded so the remaining amount shown in the admin stays in cents
            $transactionData = ['amountCredit' => (string) round($amountCredit + $amount, 2)];

            // BTI-2319: lines are recorded only when the refund returned them, so lines
            // sent along with a different custom amount stay refundable by item
            if ($refundsSelectedLines && count($orderItems)) {
                $orderItemsRefunded = [];
                foreach ($orderItems as $value) {
                    if (
                        is_array($value)
                        && isset($value['id'])
                        && isset($value['quantity'])
                        && is_string($value['id'])
                        && is_scalar($value['quantity'])
                    ) {
                        $orderItemsRefunded[$value['id']] = $value['quantity'];
                    }
                }
                $refunded_items = '';

                if ($bkTransaction !== null) {
                    $refunded_items = $bkTransaction->get('refundedItems');
                }

                if (!is_string($refunded_items)) {
                    $refunded_items = '';
                }

                if (!empty($refunded_items)) {
                    $refunded_items = json_decode($refunded_items, true);
                    if (is_array($refunded_items)) {
                        foreach ($refunded_items as $k => $qnt) {
                            if (!is_scalar($qnt)) {
                                $qnt = 0;
                            }
                            $qnt = (int) $qnt;
                            if (!isset($orderItemsRefunded[$k])) {
                                $orderItemsRefunded[$k] = 0;
                            }
                            $orderItemsRefunded[$k] = $orderItemsRefunded[$k] + $qnt;
                        }
                    }
                }

                $transactionData['refundedItems'] = json_encode($orderItemsRefunded);
            }

            if ($bkTransaction !== null) {
                $this->buckarooTransactionEntityRepository->save($transactionId, $transactionData, $context, []);
            }

            return [
                'status' => true,
                'message' => $this->translator->trans('buckaroo-payment.refund.refunded_amount'),
                'amount' => sprintf(' %s %s', round($amount, 2), $this->getCurrencyIso($order)),
            ];
        }

        return [
            'status' => false,
            'message' => $response->getSomeError(),
            'code' => $response->getStatusCode(),
        ];
    }

    /**
     * Get parameters common to all payment methods
     *
     * @param mixed $transactionKey
     *
     * @return array<mixed>
     */
    private function getCommonRequestPayload(
        Request $request,
        OrderEntity $order,
        Context $context,
        $transactionKey,
        float $amount
    ): array {
        if (!is_scalar($transactionKey)) {
            $transactionKey = '';
        }

        $transaction = $this->getLastTransaction($order);

        return [
            'order' => $order->getOrderNumber(),
            'invoice' => $order->getOrderNumber(),
            'amountCredit' => $amount,
            'currency' => $this->getCurrencyIso($order),
            'description' => $this->settingsService->getParsedLabel(
                $order,
                $order->getSalesChannelId(),
                'refundLabel'
            ),
            'pushURL' => $this->urlService->getPushUrlForOrder($order, $context),
            'pushURLFailure' => $this->urlService->getPushUrlForOrder($order, $context),
            'clientIP' => $this->getIp($request),
            'originalTransactionKey' => (string) $transactionKey,
            'additionalParameters' => [
                'orderTransactionId' => $transaction->getId(),
                'orderId' => $order->getId(),
            ],
        ];
    }

    /**
     * Get method specific payloads
     *
     * @param array<mixed> $transaction
     * @param array<mixed> $orderItems
     *
     * @return array<mixed>
     */
    private function getMethodPayload(
        OrderEntity $order,
        float $amount,
        string $configCode,
        array $transaction,
        array $orderItems
    ): array {
        $salesChannelId = $order->getSalesChannelId();

        if (
            $configCode === 'afterpay'
            && $this->settingsService->getSetting('afterpayEnabledold', $salesChannelId) === true
        ) {
            return $this->getRefundRequestArticlesForAfterpayOld($amount);
        }

        if (in_array($configCode, ['klarnakp', 'klarna'])) {
            return $this->getKlarnaRefundArticles($order, $configCode, $orderItems, $amount);
        }

        if (in_array($configCode, ['afterpay', 'Billink'])) {
            return $this->getRefundArticleData($amount);
        }

        if (
            in_array($configCode, ['creditcard', 'creditcards', 'giftcards'])
            && isset($transaction['transaction_method'])
            && is_string($transaction['transaction_method'])
        ) {
            return [
                'name' => $transaction['transaction_method'],
                'version' => 2,
            ];
        }

        return [];
    }

    /**
     * Validate request and return any errors
     *
     * @param array<mixed> $customFields
     *
     * @return array<mixed>|null
     */
    private function validate(OrderEntity $order, array $customFields): ?array
    {
        if ($order->getAmountTotal() <= 0) {
            return [
                'status' => false,
                'message' => $this->translator->trans('buckaroo-payment.refund.invalid_amount'),
            ];
        }

        // Check if refund is supported with proper existence check and strict comparison
        if (!isset($customFields['canRefund'])
            || $customFields['canRefund'] === 0
            || $customFields['canRefund'] === '0'
            || $customFields['canRefund'] === false
        ) {
            return [
                'status' => false,
                'message' => $this->translator->trans('buckaroo-payment.refund.not_supported'),
            ];
        }

        // Check if already refunded with proper existence check and strict comparison
        if (isset($customFields['refunded'])
            && ($customFields['refunded'] === 1
            || $customFields['refunded'] === '1'
            || $customFields['refunded'] === true)
        ) {
            return [
                'status' => false,
                'message' => $this->translator->trans('buckaroo-payment.refund.already_refunded'),
            ];
        }

        if (!isset($customFields['originalTransactionKey'])) {
            return [
                'status' => false,
                'message' => $this->translator->trans('buckaroo-payment.refund.missing_transaction_key'),
            ];
        }

        return null;
    }

    /**
     * Get buckaroo client
     */
    private function getClient(string $paymentCode, string $salesChannelId): Client
    {
        return $this->clientService
            ->get($paymentCode, $salesChannelId);
    }

    /**
     * Get client ip
     *
     * @return array<mixed>
     */
    private function getIp(Request $request): array
    {
        $remoteIp = $request->getClientIp();

        return [
            'address' => $remoteIp,
            'type' => IPProtocolVersion::getVersion($remoteIp),
        ];
    }

    /**
     * @param mixed $customRefundAmount
     */
    private function getCustomRefundAmount($customRefundAmount): float
    {
        return is_scalar($customRefundAmount) ? (float) $customRefundAmount : 0.0;
    }

    /**
     * Whether this transaction's refund returned the selected lines. A custom amount
     * returns them only when Klarna was sent them as articles or, for methods that
     * do not name lines, when the custom amount equals their total and this
     * transaction refunded all of it.
     *
     * @param mixed $customRefundAmount
     * @param array<mixed> $orderItems
     * @param array<mixed> $methodPayload
     */
    private function refundsSelectedLines(
        $customRefundAmount,
        array $orderItems,
        float $amount,
        string $configCode,
        array $methodPayload
    ): bool {
        $customAmount = round($this->getCustomRefundAmount($customRefundAmount), 2);
        if ($customAmount <= 0) {
            return true;
        }

        if (in_array($configCode, ['klarnakp', 'klarna'])) {
            return isset($methodPayload['articles']);
        }

        return abs(round($customAmount - $this->getMaxAmount($orderItems, null), 2)) < 0.01
            && abs(round($customAmount - $amount, 2)) < 0.01;
    }

    /**
     * Every order item must carry a numeric total amount. Discount lines carry a
     * negative total and lower the refund amount.
     *
     * @param array<mixed> $orderItems
     */
    private function hasValidItemAmounts(array $orderItems): bool
    {
        foreach ($orderItems as $orderItem) {
            if (
                !is_array($orderItem)
                || !isset($orderItem['totalAmount'])
                || !is_numeric($orderItem['totalAmount'])
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Klarna refunds name the captured order lines (article number and quantity).
     * When the refund amount does not match the selected lines (custom amount, or an
     * amount spread over several transactions) an amount-only refund is sent instead.
     *
     * @param array<mixed> $orderItems
     *
     * @return array<mixed>
     */
    private function getKlarnaRefundArticles(
        OrderEntity $order,
        string $configCode,
        array $orderItems,
        float $amount
    ): array {
        $orderLines = [];
        foreach ($this->formatRequestParamService->getOrderLinesArray($order, $configCode) as $line) {
            if (isset($line['id']) && is_scalar($line['id'])) {
                $orderLines[(string) $line['id']] = $line;
            }
        }

        $articles = [];
        $articlesTotal = 0.0;
        foreach ($orderItems as $item) {
            if (
                !is_array($item)
                || !isset($item['id'], $item['quantity'])
                || !is_scalar($item['id'])
                || !is_numeric($item['quantity'])
            ) {
                continue;
            }

            $line = $orderLines[(string) $item['id']] ?? null;
            $unitPrice = is_array($line) && is_array($line['unitPrice'] ?? null)
                ? ($line['unitPrice']['value'] ?? null)
                : null;
            if (
                $line === null
                || !isset($line['sku'], $line['quantity'])
                || !is_scalar($line['sku'])
                || !is_numeric($line['quantity'])
                || !is_numeric($unitPrice)
            ) {
                continue;
            }

            $quantity = min((int) $item['quantity'], (int) $line['quantity']);
            $lineTotal = round((float) $unitPrice * $quantity, 2);
            if ($quantity <= 0 || abs($lineTotal) < 0.01) {
                continue;
            }

            $articles[] = [
                'identifier' => (string) $line['sku'],
                'quantity' => $quantity,
            ];
            $articlesTotal += $lineTotal;
        }

        if (count($articles) === 0 || abs(round($articlesTotal - $amount, 2)) >= 0.01) {
            return [];
        }

        return ['articles' => $articles];
    }

    /**
     * @return array<mixed>
     */
    private function getRefundArticleData(float $amount): array
    {
        return [
            'articles' => [[
                'refundType' => 'Return',
                'identifier' => 1,
                'description' => 'Refund',
                'quantity' => 1,
                'price' => round($amount, 2),
                'vatPercentage' => 0,
            ]],
        ];
    }

    /**
     * @return array<mixed>
     */
    private function getRefundRequestArticlesForAfterpayOld(float $amount): array
    {
        return [
            'articles' => [[
                'identifier' => 1,
                'description' => 'Refund',
                'quantity' => 1,
                'price' => round($amount, 2),
                'vatCategory' => 4,
            ]],
        ];
    }
}
