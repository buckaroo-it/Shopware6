<?php

declare(strict_types=1);

namespace Buckaroo\Shopware6\Tests\Unit\Migration;

use Buckaroo\Shopware6\Migration\Migration1795219200RenamePayPerEmailDefaultLabel;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

class Migration1795219200RenamePayPerEmailDefaultLabelTest extends TestCase
{
    /**
     * Only the stored old default is renamed; titles a merchant chose stay as they are
     */
    public function testRenamesOnlyTheOldDefault(): void
    {
        $written = $this->runMigration([
            $this->row('global', 'Belfius'),
            $this->row('channel', 'Belfius'),
            $this->row('custom', 'Pay by e-mail'),
            $this->row('already', 'PayPerEmail'),
            $this->row('similar', 'belfius'),
            $this->row('empty', ''),
            ['id' => 'invalid', 'configuration_value' => 'not json'],
        ]);

        $this->assertSame(['global' => 'PayPerEmail', 'channel' => 'PayPerEmail'], $written);
    }

    public function testReadsOnlyThePayPerEmailTitle(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('fetchAllAssociative')
            ->with($this->anything(), ['key' => 'BuckarooPayments.config.payperemailLabel'])
            ->willReturn([]);
        $connection->expects($this->never())->method('executeStatement');

        (new Migration1795219200RenamePayPerEmailDefaultLabel())->update($connection);
    }

    public function testTheConfigDefaultIsTheNewTitle(): void
    {
        $document = new \DOMDocument();
        $document->load(__DIR__ . '/../../../src/Resources/config/config.xml');
        $default = (new \DOMXPath($document))
            ->evaluate('string(//input-field[name="payperemailLabel"]/defaultValue)');

        $this->assertSame(Migration1795219200RenamePayPerEmailDefaultLabel::NEW_DEFAULT, $default);
    }

    /**
     * @return array{id: string, configuration_value: string}
     */
    private function row(string $id, string $value): array
    {
        return ['id' => $id, 'configuration_value' => (string) json_encode(['_value' => $value])];
    }

    /**
     * @param array<int, array<string, string>> $rows
     *
     * @return array<string, string>
     */
    private function runMigration(array $rows): array
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn($rows);

        $written = [];
        $connection->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $params) use (&$written): int {
                $written[$params['id']] = json_decode($params['value'], true)['_value'];

                return 1;
            }
        );

        (new Migration1795219200RenamePayPerEmailDefaultLabel())->update($connection);

        return $written;
    }
}
