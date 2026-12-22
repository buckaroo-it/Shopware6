<?php

declare(strict_types=1);

namespace Buckaroo\Shopware6\Tests\Unit\Service;

use Buckaroo\Shopware6\Service\PushStatusConfirmationService;
use Buckaroo\Shopware6\Service\SettingsService;
use Buckaroo\Transaction\Response\TransactionResponse;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PushStatusConfirmationServiceTest extends TestCase
{
    private const KEY = 'E213D80EA4D342EF9F8D9D11023614A0';

    public function testConfirmsAPaymentBuckarooReportsAsPaid(): void
    {
        $service = $this->service($this->status());

        $this->assertSame(
            PushStatusConfirmationService::CONFIRMED,
            $service->check(self::KEY, '10001', '40.05', 'EUR', true, 'sales-channel-id')
        );
        $this->assertTrue($service->confirms(self::KEY, '10001', '40.05', 'EUR', true, 'sales-channel-id'));
        $this->assertSame([self::KEY, true, 'sales-channel-id'], $service->lookup);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, string>}>
     */
    public static function refusedProvider(): array
    {
        return [
            'not paid at Buckaroo' => [['Status' => ['Code' => ['Code' => 890]]], []],
            'other invoice' => [['Invoice' => '10002'], []],
            'other amount' => [[], ['amount' => '100.00']],
            'other currency' => [[], ['currency' => 'USD']],
            'amount not a number' => [['AmountDebit' => 'x'], []],
        ];
    }

    /**
     * @dataProvider refusedProvider
     *
     * @param array<string, mixed>  $status
     * @param array<string, string> $push
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedProvider')]
    public function testRefusesWhenBuckarooDoesNotReportTheSamePayment(array $status, array $push): void
    {
        $service = $this->service(array_replace_recursive($this->status(), $status));
        $push += ['amount' => '40.05', 'currency' => 'EUR'];

        $this->assertSame(
            PushStatusConfirmationService::NOT_CONFIRMED,
            $service->check(self::KEY, '10001', $push['amount'], $push['currency'], false, 'sc')
        );
    }

    public function testRefusesWhenTheLookupFails(): void
    {
        $service = $this->service(null);

        $this->assertFalse($service->confirms(self::KEY, '10001', '40.05', 'EUR', false, 'sc'));
        $this->assertSame(
            PushStatusConfirmationService::LOOKUP_FAILED,
            $service->check(self::KEY, '10001', '40.05', 'EUR', false, 'sc')
        );
    }

    public function testRefusesAPushWithoutTransactionKey(): void
    {
        $service = $this->service($this->status());

        $this->assertSame(
            PushStatusConfirmationService::NOT_CONFIRMED,
            $service->check(' ', '10001', '40.05', 'EUR', false, 'sc')
        );
        $this->assertNull($service->lookup);
    }

    /**
     * @return array<string, mixed>
     */
    private function status(): array
    {
        return [
            'Key' => self::KEY,
            'Status' => ['Code' => ['Code' => 190]],
            'Invoice' => '10001',
            'Currency' => 'EUR',
            'AmountDebit' => 40.05,
        ];
    }

    /**
     * @param array<string, mixed>|null $status Status at Buckaroo; null when the lookup fails
     */
    private function service(?array $status): object
    {
        $settings = $this->createMock(SettingsService::class);
        $logger = $this->createMock(LoggerInterface::class);

        return new class ($settings, $logger, $status) extends PushStatusConfirmationService {
            /** @var array<int, mixed>|null */
            public ?array $lookup = null;

            /** @var array<string, mixed>|null */
            private ?array $status;

            /**
             * @param array<string, mixed>|null $status
             */
            public function __construct(SettingsService $settings, LoggerInterface $logger, ?array $status)
            {
                parent::__construct($settings, $logger, '6.7');
                $this->status = $status;
            }

            protected function getTransactionStatus(
                string $transactionKey,
                bool $isTestPush,
                string $salesChannelId
            ): TransactionResponse {
                $this->lookup = [$transactionKey, $isTestPush, $salesChannelId];
                if ($this->status === null) {
                    throw new \RuntimeException('timeout');
                }

                return new TransactionResponse(null, $this->status);
            }
        };
    }
}
