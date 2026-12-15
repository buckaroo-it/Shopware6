<?php

declare(strict_types=1);

namespace Buckaroo\Shopware6\Tests\Unit\Helpers;

use Buckaroo\Shopware6\Entity\Transaction\BuckarooTransactionEntityRepository;
use Buckaroo\Shopware6\Helpers\CheckoutHelper;
use Buckaroo\Shopware6\Service\SettingsService;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * A stored push names the order it was matched to, also when the push itself carries no
 * order id of the shop (an action made in Buckaroo Plaza).
 */
class CheckoutHelperPushToArrayTest extends TestCase
{
    public function testPushWithoutOrderIdsIsStoredWithTheMatchedOrder(): void
    {
        $data = $this->helper()->pusToArray(
            new Request([], ['brq_invoicenumber' => '10001', 'brq_statuscode' => '190']),
            'matched-order-id',
            'matched-transaction-id'
        );

        $this->assertSame('matched-order-id', $data['orderId']);
        $this->assertSame('matched-transaction-id', $data['orderTransactionId']);
        $this->assertSame('10001', $data['ordernumber']);
    }

    public function testOrderIdsOfThePushAreUsedWhenNoneAreGiven(): void
    {
        $data = $this->helper()->pusToArray(
            new Request([], ['ADD_orderId' => 'push-order-id', 'ADD_orderTransactionId' => 'push-transaction-id'])
        );

        $this->assertSame('push-order-id', $data['orderId']);
        $this->assertSame('push-transaction-id', $data['orderTransactionId']);
    }

    private function helper(): CheckoutHelper
    {
        return new CheckoutHelper(
            $this->createMock(SettingsService::class),
            $this->createMock(EntityRepository::class),
            $this->createMock(BuckarooTransactionEntityRepository::class),
            new RequestStack()
        );
    }
}
