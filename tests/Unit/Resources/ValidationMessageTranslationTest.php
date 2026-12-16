<?php

declare(strict_types=1);

namespace Buckaroo\Shopware6\Tests\Unit\Resources;

use PHPUnit\Framework\TestCase;

/**
 * Guards the messages returned when a capture or refund cannot be sent.
 *
 * The capture message is translated on the server (src/translations), the refund message
 * is a snippet key the administration translates with $tc(). Either way the key must exist,
 * otherwise the merchant sees the raw key.
 */
class ValidationMessageTranslationTest extends TestCase
{
    private const LOCALES = ['en-GB', 'nl-NL', 'de-DE', 'fr-FR'];

    private const ROOT = __DIR__ . '/../../..';

    /**
     * @return array<string, array{string}>
     */
    public static function localeProvider(): array
    {
        return array_combine(self::LOCALES, array_map(fn (string $locale) => [$locale], self::LOCALES));
    }

    /**
     * @dataProvider localeProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('localeProvider')]
    public function testCaptureErrorIsTranslated(string $locale): void
    {
        $messages = $this->readJson('/src/translations/messages.' . $locale . '.json');

        $this->assertNotEmpty($this->find($messages, 'buckaroo.capture.general_capture_error'));
    }

    /**
     * @dataProvider localeProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('localeProvider')]
    public function testRefundErrorIsAnAdministrationSnippet(string $locale): void
    {
        $snippets = $this->readJson(
            '/src/Resources/app/administration/src/module/buckaroo-payment/snippet/' . $locale . '.json'
        );

        $this->assertNotEmpty($this->find($snippets, 'buckaroo-payment.general_request_error'));
    }

    /**
     * Error keys returned to the Administration are translated there, so they must not be server translations.
     *
     * @dataProvider localeProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('localeProvider')]
    public function testReturnedErrorKeysAreAdministrationSnippets(string $locale): void
    {
        $snippets = $this->readJson(
            '/src/Resources/app/administration/src/module/buckaroo-payment/snippet/' . $locale . '.json'
        );
        $messages = $this->readJson('/src/translations/messages.' . $locale . '.json');

        $files = array_merge(
            (array) glob(self::ROOT . '/src/Storefront/Controller/*Controller.php'),
            (array) glob(self::ROOT . '/src/Service/*.php')
        );
        $keys = [];
        foreach ($files as $file) {
            preg_match_all(
                '/->trans\(\s*[\'"](buckaroo-payment\.[\w.]+)[\'"]/',
                (string) file_get_contents((string) $file),
                $matches
            );
            $keys = array_merge($keys, $matches[1]);
        }

        $this->assertNotEmpty($keys);
        foreach (array_unique($keys) as $key) {
            $this->assertNotEmpty($this->find($snippets, $key), $key . ' missing in snippet/' . $locale . '.json');
            $this->assertSame(
                '',
                $this->find($messages, $key),
                $key . ' is a server translation in messages.' . $locale . '.json'
            );
        }
    }

    public function testServicesUseTheTranslatedKeys(): void
    {
        $capture = (string) file_get_contents(self::ROOT . '/src/Service/CaptureService.php');
        $refund = (string) file_get_contents(self::ROOT . '/src/Service/RefundService.php');

        $this->assertStringNotContainsString('buckaroo-payment.general_error', $capture);
        $this->assertStringNotContainsString('buckaroo-payment.general_error', $refund);
    }

    /**
     * @return array<mixed>
     */
    private function readJson(string $path): array
    {
        $data = json_decode((string) file_get_contents(self::ROOT . $path), true);
        $this->assertIsArray($data, $path);

        return $data;
    }

    /**
     * @param array<mixed> $data
     */
    private function find(array $data, string $key): string
    {
        foreach (explode('.', $key) as $part) {
            if (!is_array($data) || !array_key_exists($part, $data)) {
                return '';
            }
            $data = $data[$part];
        }

        return is_string($data) ? $data : '';
    }
}
