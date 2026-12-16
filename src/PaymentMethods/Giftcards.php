<?php

declare(strict_types=1);

namespace Buckaroo\Shopware6\PaymentMethods;

use Buckaroo\Shopware6\Handlers\GiftcardsPaymentHandler;

class Giftcards extends AbstractPayment
{
    /*
    * @return string
    */
    public function getBuckarooKey(): string
    {
        return 'giftcards';
    }

    public function getVersion(): string
    {
        return '2';
    }

    /**
     * {@inheritDoc}
     */
    public function getName(): string
    {
        return 'Gift cards';
    }

    /**
     * {@inheritDoc}
     */
    public function getDescription(): string
    {
        return 'Pay with a gift card';
    }

    /**
     * {@inheritDoc}
     */
    public function getPaymentHandler(): string
    {
        return GiftcardsPaymentHandler::class;
    }

    /**
     * {@inheritDoc}
     */
    public function getMedia(): string
    {
        return __DIR__ . '/../Resources/views/storefront/buckaroo/payments/giftcards.svg';
    }

    /**
     * {@inheritDoc}
     *
     * @return array<mixed>
     */
    public function getTranslations(): array
    {
        return [
            'de-DE' => [
                'name' => 'Geschenkkarten',
                'description' => 'Bezahlen mit einer Geschenkkarte',
            ],
            'en-GB' => [
                'name' => $this->getName(),
                'description' => $this->getDescription(),
            ],
            'nl-NL' => [
                'name' => 'Cadeaukaarten',
                'description' => 'Betalen met een cadeaukaart',
            ],
            'fr-FR' => [
                'name' => 'Cartes cadeaux',
                'description' => 'Payer avec une carte cadeau',
            ],
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function getType(): string
    {
        return 'direct';
    }
}
