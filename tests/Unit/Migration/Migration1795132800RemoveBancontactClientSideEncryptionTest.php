<?php

declare(strict_types=1);

namespace Buckaroo\Shopware6\Tests\Unit\Migration;

use Buckaroo\Shopware6\Migration\Migration1793232000ConvertSelectSettingsToSwitches;
use Buckaroo\Shopware6\Migration\Migration1795132800RemoveBancontactClientSideEncryption;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

class Migration1795132800RemoveBancontactClientSideEncryptionTest extends TestCase
{
    /**
     * Deletes the stored values of the setting, for "All Sales Channels" and every sales
     * channel, and nothing else
     */
    public function testDeletesOnlyTheStoredSetting(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('executeStatement')
            ->with(
                'DELETE FROM `system_config` WHERE `configuration_key` = :key',
                ['key' => 'BuckarooPayments.config.redirectBancontact']
            )
            ->willReturn(2);

        (new Migration1795132800RemoveBancontactClientSideEncryption())->update($connection);
    }

    public function testTheSettingIsGoneFromTheConfig(): void
    {
        $config = (string) file_get_contents(__DIR__ . '/../../../src/Resources/config/config.xml');

        $this->assertStringNotContainsString('redirectBancontact', $config);
    }

    /**
     * The setting is removed, so it is no longer converted into a switch first
     */
    public function testTheSettingIsNotConvertedToASwitch(): void
    {
        $this->assertArrayNotHasKey(
            Migration1795132800RemoveBancontactClientSideEncryption::KEY,
            Migration1793232000ConvertSelectSettingsToSwitches::ENABLED_VALUES
        );
    }
}
