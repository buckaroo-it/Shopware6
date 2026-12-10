<?php

declare(strict_types=1);

namespace Buckaroo\Shopware6\PaymentMethods;

use Buckaroo\Shopware6\Handlers\SepaDirectDebitPaymentHandler;

class SepaDirectDebit extends AbstractPayment
{
    /*
    * @return string
    */
    public function getBuckarooKey(): string
    {
        return 'sepadirectdebit';
    }

    /**
     * {@inheritDoc}
     *
     * @return string
     */
    public function getName(): string
    {
        return 'SEPA Direct Debit';
    }

    /**
     * {@inheritDoc}
     *
     * @return string
     */
    public function getDescription(): string
    {
        return 'Pay by SEPA Direct Debit';
    }

    /**
     * {@inheritDoc}
     *
     * @return string
     */
    public function getMedia(): string
    {
        return __DIR__  . '/../Resources/views/storefront/buckaroo/payments/sepa-directdebit.svg';
    }

    /**
     * {@inheritDoc}
     *
     * @return string
     */
    public function getPaymentHandler(): string
    {
        return SepaDirectDebitPaymentHandler::class;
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
                'name'        => 'SEPA-Lastschrift',
                'description' => 'Bezahlen per SEPA-Lastschrift',
            ],
            'en-GB' => [
                'name'        => $this->getName(),
                'description' => $this->getDescription(),
            ],
            'nl-NL' => [
                'name'        => 'SEPA-incasso',
                'description' => 'Betalen per SEPA-incasso',
            ],
            'fr-FR' => [
                'name'        => 'Prélèvement SEPA',
                'description' => 'Payer par prélèvement SEPA',
            ],
        ];
    }
}
