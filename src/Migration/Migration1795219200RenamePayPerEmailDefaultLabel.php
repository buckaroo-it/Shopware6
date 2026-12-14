<?php declare(strict_types=1);

namespace Buckaroo\Shopware6\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * The PayPerEmail title had "Belfius" as its default, so shops that kept the default show
 * PayPerEmail as "Belfius" at checkout. Only that exact stored default is renamed (for
 * "All Sales Channels" and every sales channel); titles a merchant changed are left alone.
 *
 * @internal
 */
class Migration1795219200RenamePayPerEmailDefaultLabel extends MigrationStep
{
    public const KEY = 'BuckarooPayments.config.payperemailLabel';

    public const OLD_DEFAULT = 'Belfius';

    public const NEW_DEFAULT = 'PayPerEmail';

    public function getCreationTimestamp(): int
    {
        return 1795219200;
    }

    public function update(Connection $connection): void
    {
        $rows = $connection->fetchAllAssociative(
            'SELECT `id`, `configuration_value` FROM `system_config` WHERE `configuration_key` = :key',
            ['key' => self::KEY]
        );

        foreach ($rows as $row) {
            $decoded = is_string($row['configuration_value']) ? json_decode($row['configuration_value'], true) : null;

            if (!is_array($decoded) || ($decoded['_value'] ?? null) !== self::OLD_DEFAULT) {
                continue;
            }

            $connection->executeStatement(
                'UPDATE `system_config` SET `configuration_value` = :value, `updated_at` = :updatedAt WHERE `id` = :id',
                [
                    'value' => json_encode(['_value' => self::NEW_DEFAULT]),
                    'updatedAt' => (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                    'id' => $row['id'],
                ]
            );
        }
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
