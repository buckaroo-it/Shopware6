<?php declare(strict_types=1);

namespace Buckaroo\Shopware6\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Bancontact's "Client-side encryption" setting is removed: card details are entered with
 * Hosted Fields now ("bancontactmrcashHostedFields"). Its stored values (for "All Sales
 * Channels" and every sales channel) go too.
 *
 * @internal
 */
class Migration1795132800RemoveBancontactClientSideEncryption extends MigrationStep
{
    public const KEY = 'BuckarooPayments.config.redirectBancontact';

    public function getCreationTimestamp(): int
    {
        return 1795132800;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(
            'DELETE FROM `system_config` WHERE `configuration_key` = :key',
            ['key' => self::KEY]
        );
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
