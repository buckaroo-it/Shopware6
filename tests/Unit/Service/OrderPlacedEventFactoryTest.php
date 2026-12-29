<?php

declare(strict_types=1);

namespace Buckaroo\Shopware6\Tests\Unit\Service;

use Buckaroo\Shopware6\Service\OrderPlacedEventFactory;
use Buckaroo\Shopware6\Tests\Unit\TestHelper\ExpressOrderServiceFactory;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Event\CheckoutOrderPlacedEvent;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Event\EventData\MailRecipientStruct;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * The constructor of CheckoutOrderPlacedEvent differs between the supported Shopware versions.
 * Only one of them is installed, so the others are covered by classes with the same constructor.
 */
class OrderPlacedEventFactoryTest extends TestCase
{
    private SalesChannelContext $salesChannelContext;

    private OrderEntity $order;

    private MailRecipientStruct $mailRecipients;

    protected function setUp(): void
    {
        $this->salesChannelContext = (new ExpressOrderServiceFactory($this))->salesChannelContext();
        $this->order = new OrderEntity();
        $this->order->setId(ExpressOrderServiceFactory::ORDER_ID);
        $this->mailRecipients = new MailRecipientStruct(['customer@example.com' => 'Test']);
    }

    public function testBelow6610ThePlainContextAndSalesChannelIdArePassed(): void
    {
        $event = new class (Context::createDefaultContext(), new OrderEntity(), '') {
            public function __construct(
                public readonly Context $context,
                public readonly OrderEntity $order,
                public readonly string $salesChannelId,
                public readonly ?MailRecipientStruct $mailRecipientStruct = null
            ) {
            }
        };

        $this->assertArguments(
            [
                'context' => $this->salesChannelContext->getContext(),
                'order' => $this->order,
                'salesChannelId' => ExpressOrderServiceFactory::SALES_CHANNEL_ID,
                'mailRecipientStruct' => $this->mailRecipients,
            ],
            $event
        );
    }

    public function testFrom6610TheSalesChannelContextAndSalesChannelIdArePassed(): void
    {
        $event = new class (Context::createDefaultContext(), new OrderEntity()) {
            public function __construct(
                public readonly Context|SalesChannelContext $context,
                public readonly OrderEntity $order,
                public readonly string $salesChannelId = '',
                public readonly ?MailRecipientStruct $mailRecipientStruct = null
            ) {
            }
        };

        $this->assertArguments(
            [
                'context' => $this->salesChannelContext,
                'order' => $this->order,
                'salesChannelId' => ExpressOrderServiceFactory::SALES_CHANNEL_ID,
                'mailRecipientStruct' => $this->mailRecipients,
            ],
            $event
        );
    }

    public function testFrom67OnlyTheSalesChannelContextIsPassed(): void
    {
        $event = new class ($this->salesChannelContext, new OrderEntity()) {
            public function __construct(
                public readonly SalesChannelContext $context,
                public readonly OrderEntity $order,
                public readonly ?MailRecipientStruct $mailRecipientStruct = null
            ) {
            }
        };

        $this->assertArguments(
            [
                'context' => $this->salesChannelContext,
                'order' => $this->order,
                'mailRecipientStruct' => $this->mailRecipients,
            ],
            $event
        );
    }

    /**
     * Uses the event of the installed Shopware version, through the way the express checkouts and
     * Apple Pay place their order
     */
    public function testPlacingAnOrderDispatchesTheEventOfTheInstalledShopwareVersion(): void
    {
        $customer = new OrderCustomerEntity();
        $customer->setId('ffffffffffffffffffffffffffffffff');
        $customer->setEmail('customer@example.com');
        $customer->setFirstName('Test');
        $this->order->setOrderCustomer($customer);

        $dispatched = null;
        $factory = new ExpressOrderServiceFactory($this);
        $factory->order->setAmountTotal(10.0);
        $factory->eventDispatcher->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(static function (object $event) use (&$dispatched): object {
                return $dispatched = $event;
            });

        $factory->create()
            ->setSaleChannelContext($this->salesChannelContext)
            ->place($this->order, new RequestDataBag());

        $this->assertInstanceOf(CheckoutOrderPlacedEvent::class, $dispatched);
        $this->assertSame($this->order, $dispatched->getOrder());
        $this->assertSame($this->salesChannelContext->getContext(), $dispatched->getContext());
        $this->assertSame(ExpressOrderServiceFactory::SALES_CHANNEL_ID, $dispatched->getSalesChannelId());
        $this->assertSame(['customer@example.com' => 'Test'], $dispatched->getMailStruct()->getRecipients());
    }

    /**
     * @param array<string, mixed> $expected
     */
    private function assertArguments(array $expected, object $eventOfVersion): void
    {
        $event = (new OrderPlacedEventFactory($eventOfVersion::class))
            ->create($this->salesChannelContext, $this->order, $this->mailRecipients);

        $actual = get_object_vars($event);
        $this->assertSame(array_keys($expected), array_keys($actual));
        foreach ($expected as $name => $value) {
            $this->assertSame($value, $actual[$name], $name);
        }
    }
}
