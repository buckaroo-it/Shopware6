<?php

declare(strict_types=1);

namespace Buckaroo\Shopware6\Service;

use Buckaroo\Config\Config;
use Buckaroo\Shopware6\Buckaroo\Client;
use Buckaroo\Transaction\Response\TransactionResponse;
use Psr\Log\LoggerInterface;

/**
 * Confirms a push that reports a successful payment against the transaction status at Buckaroo.
 */
class PushStatusConfirmationService
{
    public const CONFIRMED = 'confirmed';

    public const NOT_CONFIRMED = 'not_confirmed';

    public const LOOKUP_FAILED = 'lookup_failed';

    private const STATUS_SUCCESS = 190;

    protected SettingsService $settingsService;

    protected LoggerInterface $logger;

    protected string $shopwareVersion;

    public function __construct(
        SettingsService $settingsService,
        LoggerInterface $logger,
        string $shopwareVersion
    ) {
        $this->settingsService = $settingsService;
        $this->logger = $logger;
        $this->shopwareVersion = $shopwareVersion;
    }

    /**
     * Buckaroo must report the transaction of the push as paid, for the same invoice, amount and
     * currency. Returns CONFIRMED, NOT_CONFIRMED, or LOOKUP_FAILED when Buckaroo could not be asked.
     */
    public function check(
        string $transactionKey,
        string $invoice,
        string $amount,
        string $currency,
        bool $isTestPush,
        string $salesChannelId
    ): string {
        if (trim($transactionKey) === '') {
            return $this->refuse($invoice, self::NOT_CONFIRMED, 'no transaction key');
        }

        try {
            $status = $this->getTransactionStatus($transactionKey, $isTestPush, $salesChannelId);
        } catch (\Throwable $exception) {
            return $this->refuse($invoice, self::LOOKUP_FAILED, 'status lookup failed: ' . $exception->getMessage());
        }

        if ($status->getStatusCode() !== self::STATUS_SUCCESS) {
            return $this->refuse($invoice, self::NOT_CONFIRMED, 'Buckaroo status ' . (string) $status->getStatusCode());
        }

        if (
            strcasecmp((string) $status->getInvoice(), $invoice) !== 0
            || strcasecmp((string) $status->getCurrency(), $currency) !== 0
            || !$this->sameAmount((string) $status->getAmount(), $amount)
        ) {
            return $this->refuse($invoice, self::NOT_CONFIRMED, 'invoice, amount or currency differ from Buckaroo');
        }

        return self::CONFIRMED;
    }

    /**
     * Whether Buckaroo reports the transaction of the push as paid, see check().
     */
    public function confirms(
        string $transactionKey,
        string $invoice,
        string $amount,
        string $currency,
        bool $isTestPush,
        string $salesChannelId
    ): bool {
        return $this->check($transactionKey, $invoice, $amount, $currency, $isTestPush, $salesChannelId)
            === self::CONFIRMED;
    }

    protected function getTransactionStatus(
        string $transactionKey,
        bool $isTestPush,
        string $salesChannelId
    ): TransactionResponse {
        $client = new Client(
            $this->settingsService->getSettingAsString('websiteKey', $salesChannelId),
            $this->settingsService->getSettingAsString('secretKey', $salesChannelId),
            '',
            $isTestPush ? Config::TEST_MODE : Config::LIVE_MODE,
            $this->shopwareVersion
        );

        return $client->getTransactionStatus($transactionKey);
    }

    private function sameAmount(string $first, string $second): bool
    {
        if (!is_numeric($first) || !is_numeric($second)) {
            return false;
        }

        return (int) round((float) $first * 100) === (int) round((float) $second * 100);
    }

    private function refuse(string $invoice, string $result, string $reason): string
    {
        $this->logger->warning(
            __METHOD__ . '|Push not confirmed by Buckaroo|invoice:' . $invoice . '|reason:' . $reason
        );

        return $result;
    }
}
