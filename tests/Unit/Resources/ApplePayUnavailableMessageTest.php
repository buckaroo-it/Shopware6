<?php

declare(strict_types=1);

namespace Buckaroo\Shopware6\Tests\Unit\Resources;

use PHPUnit\Framework\TestCase;

/**
 * Every place that starts Apple Pay hands the storefront plugin a translated message to show
 * when Apple Pay is not available
 */
class ApplePayUnavailableMessageTest extends TestCase
{
    private const RESOURCES = __DIR__ . '/../../../src/Resources/';

    public function testTheMessageIsTranslated(): void
    {
        foreach (['en_GB' => 'en-GB', 'nl_NL' => 'nl-NL', 'de_DE' => 'de-DE', 'fr_FR' => 'fr-FR'] as $dir => $locale) {
            $snippets = json_decode($this->read("snippet/$dir/messages.$locale.json"), true);

            $this->assertNotEmpty($snippets['buckaroo']['checkout']['applePayUnavailable'] ?? null, $locale);
        }
    }

    public function testEveryApplePayTemplatePassesTheMessage(): void
    {
        $line = 'apple_pay_unavailable: "buckaroo.checkout.applePayUnavailable"|trans|sw_sanitize';
        $templates = [
            // The payment method itself and the express button
            'page/checkout/confirm/confirm-payment.html.twig' => 2,
            'page/checkout/cart/index.html.twig' => 1,
            'buckaroo/product-express-buttons.html.twig' => 1,
        ];

        foreach ($templates as $template => $count) {
            $this->assertSame($count, substr_count($this->read('views/storefront/' . $template), $line), $template);
        }
    }

    private function read(string $file): string
    {
        $content = file_get_contents(self::RESOURCES . $file);
        $this->assertIsString($content);

        return $content;
    }
}
