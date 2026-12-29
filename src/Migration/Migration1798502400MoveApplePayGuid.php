<?php declare(strict_types=1);

namespace Buckaroo\Shopware6\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * The GUID moved from the general settings ("guid") to the Apple Pay settings ("applepayGuid") in
 * 3.3.0, without its stored value. Copy the former value to every scope ("All Sales Channels" or a
 * sales channel) that has no Apple Pay GUID yet.
 *
 * A GUID that was entered since then is never replaced: a sales channel that inherits a new GUID
 * from "All Sales Channels" keeps inheriting it. The former setting is left in place.
 *
 * @internal
 */
class Migration1798502400MoveApplePayGuid extends MigrationStep
{
    public const FORMER_KEY = 'BuckarooPayments.config.guid';

    public const KEY = 'BuckarooPayments.config.applepayGuid';

    public function getCreationTimestamp(): int
    {
        return 1798502400;
    }

    public function update(Connection $connection): void
    {
        $former = $this->guidsPerScope($connection, self::FORMER_KEY);
        $current = $this->guidsPerScope($connection, self::KEY);

        // '' is "All Sales Channels": every sales channel already has or inherits a new GUID
        if (isset($current[''])) {
            return;
        }

        foreach ($former as $salesChannelId => $guid) {
            if (isset($current[$salesChannelId])) {
                continue;
            }

            $this->write($connection, $salesChannelId === '' ? null : (string) $salesChannelId, $guid);
        }
    }

    public function updateDestructive(Connection $connection): void
    {
    }

    /**
     * An empty value counts as not set, as it does in the shop
     *
     * @return array<string, string> GUID per sales channel id (hex), '' for "All Sales Channels"
     */
    private function guidsPerScope(Connection $connection, string $key): array
    {
        $rows = $connection->fetchAllAssociative(
            'SELECT `configuration_value`, LOWER(HEX(`sales_channel_id`)) AS `sales_channel_id`
             FROM `system_config` WHERE `configuration_key` = :key',
            ['key' => $key]
        );

        $guids = [];
        foreach ($rows as $row) {
            $decoded = is_string($row['configuration_value']) ? json_decode($row['configuration_value'], true) : null;
            $guid = is_array($decoded) ? ($decoded['_value'] ?? null) : null;

            if (is_string($guid) && trim($guid) !== '') {
                $guids[is_string($row['sales_channel_id']) ? $row['sales_channel_id'] : ''] = trim($guid);
            }
        }

        return $guids;
    }

    /**
     * Replaces an empty value the scope may have
     */
    private function write(Connection $connection, ?string $salesChannelId, string $guid): void
    {
        $salesChannelBytes = $salesChannelId === null ? null : Uuid::fromHexToBytes($salesChannelId);

        $connection->executeStatement(
            'DELETE FROM `system_config` WHERE `configuration_key` = :key AND `sales_channel_id` <=> :salesChannelId',
            ['key' => self::KEY, 'salesChannelId' => $salesChannelBytes]
        );

        $connection->insert('system_config', [
            'id' => Uuid::randomBytes(),
            'configuration_key' => self::KEY,
            'configuration_value' => json_encode(['_value' => $guid]),
            'sales_channel_id' => $salesChannelBytes,
            'created_at' => (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);
    }
}
