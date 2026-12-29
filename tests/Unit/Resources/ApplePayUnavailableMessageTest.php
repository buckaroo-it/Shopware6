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

    /**
     * The storefront code has no JavaScript test runner, so this guards the wiring in the source
     */
    public function testTheStorefrontPluginShowsTheMessage(): void
    {
        $plugin = $this->read('app/storefront/src/applepay/applepay.plugin.js');

        // Merchant validation failed
        $this->assertMatchesRegularExpression(
            '/options\.validationFailedCallback\s*=\s*this\.showUnavailableMessage\.bind\(this\)/',
            $plugin
        );
        // The sheet could not be opened
        $this->assertMatchesRegularExpression(
            '/could not open the payment sheet:\', e\);\s*this\.showUnavailableMessage\(\);/',
            $plugin
        );
        $this->assertMatchesRegularExpression(
            '/showUnavailableMessage\(\) \{.*?i18n\.apple_pay_unavailable.*?scrollIntoView\(/s',
            $plugin
        );
        // The SDK reports a failed validation after it closed the sheet
        $this->assertMatchesRegularExpression(
            '/_this\.abortSession\(\);[^}]*_this\.options\.validationFailedCallback\(\);/',
            $this->read('app/storefront/src/applepay/sdk.js')
        );
    }

    public function testTheShippedBundleContainsTheMessage(): void
    {
        $bundle = $this->read('app/storefront/dist/storefront/js/buckaroo-payments/buckaroo-payments.js');

        $this->assertStringContainsString('apple_pay_unavailable', $bundle);
        $this->assertStringContainsString('.validationFailedCallback()', $bundle);
        // Once as the method, once for each of the two ways Apple Pay can be unavailable
        $this->assertSame(3, substr_count($bundle, 'showUnavailableMessage'));
    }

    private function read(string $file): string
    {
        $content = file_get_contents(self::RESOURCES . $file);
        $this->assertIsString($content);

        return $content;
    }
}
