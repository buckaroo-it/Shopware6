<?php

declare(strict_types=1);

namespace Buckaroo\Shopware6\Tests\Unit\Service;

use Buckaroo\Shopware6\Entity\Transaction\BuckarooTransactionEntity;
use Buckaroo\Shopware6\Entity\Transaction\BuckarooTransactionEntityCollection;
use Buckaroo\Shopware6\Entity\Transaction\BuckarooTransactionEntityRepository;
use Buckaroo\Shopware6\Helpers\Constants\ResponseStatus;
use Buckaroo\Shopware6\Service\BuckarooTransactionService;
use Buckaroo\Shopware6\Service\FormatRequestParamService;
use Buckaroo\Shopware6\Service\OrderService;
use Buckaroo\Shopware6\Tests\Unit\TestHelper\PhpNoticeGuard;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;

class BuckarooTransactionServiceTest extends TestCase
{
    use PhpNoticeGuard;

    /**
     * BTI-2319: 299.91 - 89.97 is 209.94000000000003 in floating point.
     */
    public function testRemainingTransactionAmountIsRoundedToCents(): void
    {
        $result = $this->loadTransactions(
            $this->buckarooTransaction('299.91', '89.97', []),
            [$this->orderLine('line-item-a', 1, 299.91)]
        );

        $this->assertSame(209.94, $result['transactions'][0]->total);
        $this->assertSame(209.94, $result['transactionsToRefund'][0]->total);
    }

    /**
     * BTI-2319: 107.97 - 35.99 is 71.97999999999999 in floating point.
     */
    public function testRemainingItemTotalIsRoundedToCents(): void
    {
        $result = $this->loadTransactions(
            $this->buckarooTransaction('107.97', '35.99', ['line-item-a' => 1]),
            [$this->orderLine('line-item-a', 3, 35.99)]
        );

        $this->assertSame(2, $result['orderItems'][0]['quantity']);
        $this->assertSame(71.98, $result['orderItems'][0]['totalAmount']['value']);
    }

    /**
     * @param array<int, array<string, mixed>> $orderLines
     *
     * @return array<string, mixed>
     */
    private function loadTransactions(BuckarooTransactionEntity $transaction, array $orderLines): array
    {
        $order = new OrderEntity();
        $order->setId('order-id');
        $order->setAmountTotal(299.91);
        $order->setPrice(new CartPrice(
            299.91,
            299.91,
            299.91,
            new CalculatedTaxCollection(),
            new TaxRuleCollection(),
            CartPrice::TAX_STATE_GROSS
        ));
        $order->setShippingCosts(new CalculatedPrice(0.0, 0.0, new CalculatedTaxCollection(), new TaxRuleCollection()));

        $orderService = $this->createMock(OrderService::class);
        $orderService->method('getOrderById')->willReturn($order);

        $formatRequestParamService = $this->createMock(FormatRequestParamService::class);
        $formatRequestParamService->method('getOrderLinesArray')->willReturn($orderLines);

        $repository = $this->createMock(BuckarooTransactionEntityRepository::class);
        $repository->method('findByOrderId')->willReturn(new BuckarooTransactionEntityCollection([$transaction]));

        $service = new BuckarooTransactionService($orderService, $formatRequestParamService, $repository);

        return $this->withoutPhpNotices(
            fn () => $service->getBuckarooTransactionsByOrderId('order-id', $this->createMock(Context::class))
        );
    }

    /**
     * @param array<string, int> $refundedItems
     */
    private function buckarooTransaction(
        string $amount,
        string $amountCredit,
        array $refundedItems
    ): BuckarooTransactionEntity {
        $transaction = new BuckarooTransactionEntity();
        $transaction->setId('bk-transaction-id');
        $transaction->setAmount($amount);
        $transaction->setAmountCredit($amountCredit);
        $transaction->setCurrency('EUR');
        $transaction->setStatuscode((string) ResponseStatus::BUCKAROO_STATUSCODE_SUCCESS);
        $transaction->setTransactionMethod('ideal');
        $transaction->setTransactions('TRX123');
        $transaction->setRefundedItems($refundedItems);

        return $transaction;
    }

    /**
     * @return array<string, mixed>
     */
    private function orderLine(string $id, int $quantity, float $unitPrice): array
    {
        return [
            'id' => $id,
            'quantity' => $quantity,
            'unitPrice' => ['currency' => 'EUR', 'value' => $unitPrice],
            'totalAmount' => ['currency' => 'EUR', 'value' => round($unitPrice * $quantity, 2)],
        ];
    }
}
