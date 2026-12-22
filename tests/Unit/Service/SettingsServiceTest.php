<?php

declare(strict_types=1);

namespace Buckaroo\Shopware6\Tests\Unit\Service;

use Buckaroo\Shopware6\Service\SettingsService;
use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SystemConfig\SystemConfigService;

class SettingsServiceTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function enabledMethods(): array
    {
        return [
            'ideal' => ['ideal', true],
            'klarnakp' => ['klarnakp', true],
            'klarna' => ['klarna', false],
            'klarnain' => ['klarnain', false],
            'knaken' => ['knaken', false],
        ];
    }

    /**
     * @dataProvider enabledMethods
     */
    public function testUnsupportedMethodsAreNeverEnabled(string $method, bool $expected): void
    {
        $systemConfigService = $this->createMock(SystemConfigService::class);
        $systemConfigService->method('get')->willReturn(true);

        $this->assertSame($expected, (new SettingsService($systemConfigService))->getEnabled($method));
    }
}
