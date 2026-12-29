<?php

declare(strict_types=1);

namespace Buckaroo\Shopware6\Service;

use Shopware\Core\Checkout\Cart\Event\CheckoutOrderPlacedEvent;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Event\EventData\MailRecipientStruct;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Creates Shopware's CheckoutOrderPlacedEvent for the installed Shopware version.
 *
 * The constructor differs within the supported range:
 *
 * - below 6.6.10: (Context, OrderEntity, string $salesChannelId, ?MailRecipientStruct)
 * - 6.6.10 and up: (Context|SalesChannelContext, OrderEntity, string $salesChannelId, ?MailRecipientStruct)
 * - 6.7: (SalesChannelContext, OrderEntity, ?MailRecipientStruct)
 *
 * The SalesChannelContext is passed wherever it is accepted: from 6.6.10 on the event reads the
 * customer group from it.
 */
class OrderPlacedEventFactory
{
    /**
     * @param class-string $eventClass
     */
    public function __construct(private readonly string $eventClass = CheckoutOrderPlacedEvent::class)
    {
    }

    public function create(
        SalesChannelContext $salesChannelContext,
        OrderEntity $order,
        MailRecipientStruct $mailRecipients
    ): object {
        $parameters = [];
        foreach ((new \ReflectionMethod($this->eventClass, '__construct'))->getParameters() as $parameter) {
            $parameters[$parameter->getName()] = (string) $parameter->getType();
        }

        $acceptsSalesChannelContext = str_contains($parameters['context'] ?? '', SalesChannelContext::class);

        $arguments = [
            'context' => $acceptsSalesChannelContext ? $salesChannelContext : $salesChannelContext->getContext(),
            'order' => $order,
            'mailRecipientStruct' => $mailRecipients,
        ];

        if (isset($parameters['salesChannelId'])) {
            $arguments['salesChannelId'] = $salesChannelContext->getSalesChannelId();
        }

        return new ($this->eventClass)(...$arguments);
    }
}
