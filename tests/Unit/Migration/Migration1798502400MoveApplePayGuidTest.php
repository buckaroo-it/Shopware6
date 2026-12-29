<?php

declare(strict_types=1);

namespace Buckaroo\Shopware6\Tests\Unit\Migration;

use Buckaroo\Shopware6\Migration\Migration1798502400MoveApplePayGuid;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

class Migration1798502400MoveApplePayGuidTest extends TestCase
{
    private const CHANNEL_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const CHANNEL_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, array<string, string>}>
     */
    public static function storedGuids(): iterable
    {
        yield 'every scope is copied' => [
            ['' => 'OLD', self::CHANNEL_A => 'OLD-A'],
            [],
            ['' => 'OLD', self::CHANNEL_A => 'OLD-A'],
        ];
        yield 'an empty new value does not count' => [
            ['' => 'OLD', self::CHANNEL_A => 'OLD-A'],
            ['' => '', self::CHANNEL_A => null],
            ['' => 'OLD', self::CHANNEL_A => 'OLD-A'],
        ];
        yield 'a new GUID for all sales channels stays in use everywhere' => [
            ['' => 'OLD', self::CHANNEL_A => 'OLD-A'],
            ['' => 'NEW'],
            [],
        ];
        yield 'a new GUID of one sales channel is kept' => [
            ['' => 'OLD', self::CHANNEL_A => 'OLD-A', self::CHANNEL_B => 'OLD-B'],
            [self::CHANNEL_A => 'NEW-A'],
            ['' => 'OLD', self::CHANNEL_B => 'OLD-B'],
        ];
        yield 'empty former values are skipped' => [
            ['' => '  ', self::CHANNEL_A => null],
            [],
            [],
        ];
        yield 'nothing stored' => [[], [], []];
    }

    /**
     * @dataProvider storedGuids
     *
     * @param array<string, mixed> $former
     * @param array<string, mixed> $current
     * @param array<string, string> $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('storedGuids')]
    public function testCopiesTheFormerGuidWhereNoNewOneApplies(array $former, array $current, array $expected): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturnCallback(
            fn (string $sql, array $params): array => $this->rows(
                $params['key'] === 'BuckarooPayments.config.guid' ? $former : $current
            )
        );

        $written = [];
        $connection->method('insert')->willReturnCallback(
            function (string $table, array $data) use (&$written): int {
                $this->assertSame('system_config', $table);
                $this->assertSame('BuckarooPayments.config.applepayGuid', $data['configuration_key']);
                $scope = $data['sales_channel_id'] === null ? '' : bin2hex($data['sales_channel_id']);
                $written[$scope] = json_decode($data['configuration_value'], true)['_value'];

                return 1;
            }
        );
        // Only an empty new value of a scope that gets the former GUID is replaced
        $deleted = [];
        $connection->method('executeStatement')->willReturnCallback(
            function (string $sql, array $params) use (&$deleted, &$written): int {
                $this->assertStringStartsWith('DELETE FROM `system_config`', $sql);
                $this->assertStringContainsString('`sales_channel_id` <=> :salesChannelId', $sql);
                $this->assertSame('BuckarooPayments.config.applepayGuid', $params['key']);
                $scope = $params['salesChannelId'] === null ? '' : bin2hex($params['salesChannelId']);
                $this->assertArrayNotHasKey($scope, $written, 'The empty value is removed before the GUID is written');
                $deleted[] = $scope;

                return 1;
            }
        );

        (new Migration1798502400MoveApplePayGuid())->update($connection);

        $this->assertSame($expected, $written);
        $this->assertSame(array_keys($expected), $deleted);
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<int, array<string, string|null>>
     */
    private function rows(array $values): array
    {
        $rows = [];
        foreach ($values as $salesChannelId => $value) {
            $rows[] = [
                'configuration_value' => (string) json_encode(['_value' => $value]),
                'sales_channel_id' => $salesChannelId === '' ? null : $salesChannelId,
            ];
        }

        return $rows;
    }
}
