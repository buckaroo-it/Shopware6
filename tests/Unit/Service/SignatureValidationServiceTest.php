<?php

declare(strict_types=1);

namespace Buckaroo\Shopware6\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Buckaroo\Shopware6\Service\SignatureValidationService;
use Buckaroo\Shopware6\Service\SettingsService;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;

class SignatureValidationServiceTest extends TestCase
{
    private SignatureValidationService $signatureValidationService;

    /** @var SettingsService&MockObject */
    private SettingsService $settingsService;

    /** @var LoggerInterface&MockObject */
    private LoggerInterface $logger;

    protected function setUp(): void
    {
        $this->settingsService = $this->createMock(SettingsService::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->signatureValidationService = new SignatureValidationService($this->settingsService, $this->logger);
    }

    /**
     * Test: it returns false when signature is missing from request
     */
    public function testValidateSignatureReturnsFalseWhenSignatureMissing(): void
    {
        // Arrange
        $request = new Request([], ['brq_amount' => '100.00']);

        // Act
        $result = $this->signatureValidationService->validateSignature($request);

        // Assert
        $this->assertFalse($result);
    }

    /**
     * Test: it returns true when signature matches calculated signature
     */
    public function testValidateSignatureReturnsTrueWhenSignatureMatches(): void
    {
        // Arrange
        $secretKey = 'test-secret-key';
        $postData = [
            'brq_amount' => '100.00',
            'brq_currency' => 'EUR',
            'brq_invoicenumber' => 'INV-001',
        ];

        // Calculate expected signature
        $signatureString = 'brq_amount=100.00brq_currency=EURbrq_invoicenumber=INV-001' . $secretKey;
        $expectedSignature = sha1($signatureString);

        $postData['brq_signature'] = $expectedSignature;

        $request = new Request([], $postData);

        $this->settingsService
            ->method('getSetting')
            ->with('secretKey', null)
            ->willReturn($secretKey);

        // Act
        $result = $this->signatureValidationService->validateSignature($request);

        // Assert
        $this->assertTrue($result);
    }

    /**
     * Test: it returns false when signature does not match
     */
    public function testValidateSignatureReturnsFalseWhenSignatureDoesNotMatch(): void
    {
        // Arrange
        $secretKey = 'test-secret-key';
        $postData = [
            'brq_amount' => '100.00',
            'brq_currency' => 'EUR',
            'brq_signature' => 'invalid-signature'
        ];

        $request = new Request([], $postData);

        $this->settingsService
            ->method('getSetting')
            ->willReturn($secretKey);

        // Act
        $result = $this->signatureValidationService->validateSignature($request);

        // Assert
        $this->assertFalse($result);
    }

    /**
     * Test: it uses sales channel ID when provided
     */
    public function testValidateSignatureUsesSalesChannelId(): void
    {
        // Arrange
        $salesChannelId = 'sales-channel-123';
        $secretKey = 'channel-specific-key';
        $postData = [
            'brq_amount' => '50.00',
        ];

        $signatureString = 'brq_amount=50.00' . $secretKey;
        $expectedSignature = sha1($signatureString);
        $postData['brq_signature'] = $expectedSignature;

        $request = new Request([], $postData);

        $this->settingsService
            ->expects($this->once())
            ->method('getSetting')
            ->with('secretKey', $salesChannelId)
            ->willReturn($secretKey);

        // Act
        $result = $this->signatureValidationService->validateSignature($request, $salesChannelId);

        // Assert
        $this->assertTrue($result);
    }

    /**
     * A push is rejected when no secret key is configured.
     *
     * @dataProvider missingSecretKeyProvider
     */
    public function testValidateSignatureRejectsPushWhenSecretKeyIsMissing(mixed $secretKey): void
    {
        $postData = ['brq_amount' => '50.00'];
        $postData['brq_signature'] = sha1('brq_amount=50.00');

        $this->settingsService
            ->method('getSetting')
            ->with('secretKey', 'sales-channel-without-secret')
            ->willReturn($secretKey);

        $this->assertFalse(
            $this->signatureValidationService->validateSignature(
                new Request([], $postData),
                'sales-channel-without-secret'
            )
        );
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function missingSecretKeyProvider(): array
    {
        return [
            'not configured' => [null],
            'empty' => [''],
            'whitespace only' => ['   '],
        ];
    }

    /**
     * Test: it sorts array keys case-insensitively for signature calculation
     */
    public function testValidateSignatureSortsKeysCorrectly(): void
    {
        // Arrange
        $secretKey = 'test-key';
        
        // Keys in non-alphabetical order
        $postData = [
            'brq_currency' => 'EUR',
            'brq_amount' => '100.00',
        ];

        // The sorting is case-insensitive but preserves original case
        // Expected order after sorting: amount, currency
        $signatureString = 'brq_amount=100.00brq_currency=EUR' . $secretKey;
        $expectedSignature = sha1($signatureString);
        $postData['brq_signature'] = $expectedSignature;

        $request = new Request([], $postData);

        $this->settingsService
            ->method('getSetting')
            ->willReturn($secretKey);

        // Act
        $result = $this->signatureValidationService->validateSignature($request);

        // Assert
        $this->assertTrue($result);
    }

    /**
     * Test: it excludes brq_signature from signature calculation
     */
    public function testCalculateSignatureExcludesBrqSignature(): void
    {
        // Arrange
        $secretKey = 'test-key';
        $postData = [
            'brq_amount' => '100.00',
            'brq_signature' => 'should-be-excluded'
        ];

        // Signature should only include brq_amount, not brq_signature
        $signatureString = 'brq_amount=100.00' . $secretKey;
        $expectedSignature = sha1($signatureString);
        $postData['brq_signature'] = $expectedSignature;

        $request = new Request([], $postData);

        $this->settingsService
            ->method('getSetting')
            ->willReturn($secretKey);

        // Act
        $result = $this->signatureValidationService->validateSignature($request);

        // Assert
        $this->assertTrue($result);
    }

    /**
     * Test: it does not decode specific fields in signature calculation
     */
    public function testCalculateSignatureDoesNotDecodeSpecificFields(): void
    {
        // Arrange
        $secretKey = 'test-key';
        $postData = [
            'brq_customer_name' => 'John%20Doe', // Should NOT be decoded
            'brq_amount' => '100.00'
        ];

        // brq_customer_name should remain encoded in signature
        $signatureString = 'brq_amount=100.00brq_customer_name=John%20Doe' . $secretKey;
        $expectedSignature = sha1($signatureString);
        $postData['brq_signature'] = $expectedSignature;

        $request = new Request([], $postData);

        $this->settingsService
            ->method('getSetting')
            ->willReturn($secretKey);

        // Act
        $result = $this->signatureValidationService->validateSignature($request);

        // Assert
        $this->assertTrue($result);
    }

    /**
     * Test: it decodes URL-encoded values for non-exempt fields
     */
    public function testCalculateSignatureDecodesNonExemptFields(): void
    {
        // Arrange
        $secretKey = 'test-key';
        $postData = [
            'brq_statuscode' => '190', // Regular field, should be decoded if encoded
            'brq_amount' => '100.00'
        ];

        $signatureString = 'brq_amount=100.00brq_statuscode=190' . $secretKey;
        $expectedSignature = sha1($signatureString);
        $postData['brq_signature'] = $expectedSignature;

        $request = new Request([], $postData);

        $this->settingsService
            ->method('getSetting')
            ->willReturn($secretKey);

        // Act
        $result = $this->signatureValidationService->validateSignature($request);

        // Assert
        $this->assertTrue($result);
    }

    /**
     * Test: it skips non-scalar values in signature calculation
     */
    public function testValidateSignatureRejectsNonScalarValues(): void
    {
        // Arrange: a signed field that is not scalar is not part of Buckaroo's push
        // format. The SDK does not silently skip it; validation fails closed and the
        // push is rejected rather than authenticated on a partial payload.
        $secretKey = 'test-key';
        $postData = [
            'brq_amount' => '100.00',
            'brq_array_field' => ['unexpected' => 'array'],
            'brq_currency' => 'EUR',
            'brq_signature' => sha1('brq_amount=100.00brq_currency=EUR' . $secretKey),
        ];

        $request = new Request([], $postData);

        $this->settingsService
            ->method('getSetting')
            ->willReturn($secretKey);

        // Act
        $result = $this->signatureValidationService->validateSignature($request);

        // Assert
        $this->assertFalse($result);
    }

    /**
     * Test: the signed push data carries the values the signature was validated over
     */
    public function testGetSignedPushDataReturnsTheValuesAsSigned(): void
    {
        $request = new Request([], [
            'brq_transactions' => '%6Bey-123',
            'brq_mutationtype' => 'Processing',
            'brq_customer_name' => 'J%20Doe',
            'brq_SERVICE_boekenbon_Additional_Info' => 'info',
            'brq_list' => ['not', 'a', 'string'],
        ]);

        $this->assertSame(
            [
                'brq_transactions' => 'key-123',
                'brq_mutationtype' => 'Processing',
                'brq_customer_name' => 'J%20Doe',
                'brq_SERVICE_boekenbon_Additional Info' => 'info',
                'brq_list' => ['not', 'a', 'string'],
            ],
            $this->signatureValidationService->getSignedPushData($request)
        );
    }

    /**
     * Test: it handles empty post data
     */
    public function testValidateSignatureHandlesEmptyPostData(): void
    {
        // Arrange
        $request = new Request();

        // Act
        $result = $this->signatureValidationService->validateSignature($request);

        // Assert
        $this->assertFalse($result);
    }

    /**
     * Test: it handles complex real-world signature validation
     */
    public function testValidateSignatureWithComplexRealWorldData(): void
    {
        // Arrange
        $secretKey = 'MySecretKey123';
        $postData = [
            'brq_amount' => '125.50',
            'brq_currency' => 'EUR',
            'brq_invoicenumber' => 'ORDER-12345',
            'brq_statuscode' => '190',
            'brq_payment' => 'ABC123XYZ',
            'brq_test' => 'true',
            'brq_transactions' => 'DEF456',
        ];

        // Calculate correct signature
        $sortedKeys = array_keys($postData);
        sort($sortedKeys);
        
        $signatureString = '';
        foreach ($sortedKeys as $key) {
            $signatureString .= $key . '=' . $postData[$key];
        }
        $signatureString .= $secretKey;
        
        $expectedSignature = sha1($signatureString);
        $postData['brq_signature'] = $expectedSignature;

        $request = new Request([], $postData);

        $this->settingsService
            ->method('getSetting')
            ->willReturn($secretKey);

        // Act
        $result = $this->signatureValidationService->validateSignature($request);

        // Assert
        $this->assertTrue($result);
    }

    /**
     * Test: it returns false when a signed value differs
     */
    public function testValidateSignatureReturnsFalseWhenASignedValueDiffers(): void
    {
        // Arrange
        $secretKey = 'test-key';
        $postData = [
            'brq_amount' => '100.00',
            'brq_currency' => 'EUR',
        ];

        // Create valid signature
        $signatureString = 'brq_amount=100.00brq_currency=EUR' . $secretKey;
        $validSignature = sha1($signatureString);
        $postData['brq_signature'] = $validSignature;

        // Change the amount after the signature calculation
        $postData['brq_amount'] = '200.00';

        $request = new Request([], $postData);

        $this->settingsService
            ->method('getSetting')
            ->willReturn($secretKey);

        // Act
        $result = $this->signatureValidationService->validateSignature($request);

        // Assert
        $this->assertFalse($result);
    }

    /**
     * Test: it handles numeric values correctly
     */
    public function testValidateSignatureRejectsNumericSignedValues(): void
    {
        // Arrange
        $secretKey = 'test-key';
        $postData = [
            'brq_amount' => 100.50,
            'brq_statuscode' => 190,
        ];

        $signatureString = 'brq_amount=100.5brq_statuscode=190' . $secretKey;
        $expectedSignature = sha1($signatureString);
        $postData['brq_signature'] = $expectedSignature;

        $request = new Request([], $postData);

        $this->settingsService
            ->method('getSetting')
            ->willReturn($secretKey);

        // Act
        $result = $this->signatureValidationService->validateSignature($request);

        // Assert
        $this->assertFalse($result);
    }

    /**
     * Test: a push that duplicates the signature field under a different letter casing
     * (e.g. brq_signature + BRQ_SIGNATURE) is rejected.
     */
    public function testValidateSignatureRequiresUniqueFieldNames(): void
    {
        // Arrange
        $secretKey = 'test-secret-key';
        $postData = [
            'brq_amount' => '100.00',
            'brq_signature' => sha1('brq_amount=100.00' . $secretKey),
            'BRQ_SIGNATURE' => 'other-value',
        ];

        $request = new Request([], $postData);

        $this->settingsService
            ->method('getSetting')
            ->willReturn($secretKey);

        // Act
        $result = $this->signatureValidationService->validateSignature($request);

        // Assert
        $this->assertFalse($result);
    }

    /**
     * Test: Buckaroo signs the boekenbon field with a space in its name, which PHP turns
     * into an underscore when parsing the request. The original name is restored before hashing.
     */
    public function testValidateSignatureRestoresBoekenbonAdditionalInfoKey(): void
    {
        // Arrange
        $secretKey = 'test-key';
        $postData = [
            'brq_amount' => '100.00',
            'brq_SERVICE_boekenbon_Additional_Info' => 'info',
            'brq_signature' => sha1(
                'brq_amount=100.00brq_SERVICE_boekenbon_Additional Info=info' . $secretKey
            ),
        ];

        $request = new Request([], $postData);

        $this->settingsService
            ->method('getSetting')
            ->willReturn($secretKey);

        // Act
        $result = $this->signatureValidationService->validateSignature($request);

        // Assert
        $this->assertTrue($result);
    }

    /**
     * Test: values that are not exempt are url-decoded before hashing, so encoded
     * characters such as %XX and + match the value Buckaroo signed.
     */
    public function testValidateSignatureUrlDecodesNonExemptValues(): void
    {
        // Arrange
        $secretKey = 'test-key';
        $postData = [
            'brq_amount' => '100.00',
            'brq_statusmessage' => 'Transaction+successfully+processed%3A+100%25',
            'brq_signature' => sha1(
                'brq_amount=100.00brq_statusmessage=Transaction successfully processed: 100%' . $secretKey
            ),
        ];

        $request = new Request([], $postData);

        $this->settingsService
            ->method('getSetting')
            ->willReturn($secretKey);

        // Act
        $result = $this->signatureValidationService->validateSignature($request);

        // Assert
        $this->assertTrue($result);
    }

    /**
     * Test: the iDEAL Fast Checkout contact and address details are signed as delivered,
     * so a + or % in them (phone number, e-mail, street) is not url-decoded before hashing.
     *
     * @dataProvider idealFastCheckoutDetailFieldProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('idealFastCheckoutDetailFieldProvider')]
    public function testValidateSignatureKeepsIdealFastCheckoutDetailsAsDelivered(string $field, string $value): void
    {
        // Arrange
        $secretKey = 'test-key';
        $fields = [
            'brq_amount' => '100.00',
            'brq_SERVICE_ideal_TransactionFlow' => 'Fast_Checkout',
            $field => $value,
        ];
        uksort($fields, static fn (string $a, string $b): int => strcmp(strtolower($a), strtolower($b)));

        $signatureString = '';
        foreach ($fields as $key => $fieldValue) {
            $signatureString .= $key . '=' . $fieldValue;
        }

        $request = new Request([], $fields + ['brq_signature' => sha1($signatureString . $secretKey)]);

        $this->settingsService
            ->method('getSetting')
            ->willReturn($secretKey);

        // Act
        $result = $this->signatureValidationService->validateSignature($request);

        // Assert
        $this->assertTrue($result);
        $this->assertSame($value, $this->signatureValidationService->getSignedPushData($request)[$field]);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function idealFastCheckoutDetailFieldProvider(): array
    {
        return [
            'contact first name'      => ['brq_SERVICE_ideal_ContactDetailsFirstName', 'Jan+Piet'],
            'contact last name'       => ['brq_SERVICE_ideal_ContactDetailsLastName', 'de+Vries'],
            'contact phone number'    => ['brq_SERVICE_ideal_ContactDetailsPhoneNumber', '+31612345678'],
            'contact email'           => ['brq_SERVICE_ideal_ContactDetailsEmail', 'jan+shop@example.com'],
            'shipping first name'     => ['brq_SERVICE_ideal_ShippingAddressFirstName', 'Jan+Piet'],
            'shipping last name'      => ['brq_SERVICE_ideal_ShippingAddressLastName', 'de+Vries'],
            'shipping company name'   => ['brq_SERVICE_ideal_ShippingAddressCompanyName', 'A+B 100%'],
            'shipping postal code'    => ['brq_SERVICE_ideal_ShippingAddressPostalCode', '1234+AB'],
            'shipping addition'       => ['brq_SERVICE_ideal_ShippingAddressAddition', 'A+1'],
            'shipping house number'   => ['brq_SERVICE_ideal_ShippingAddressHouseNumber', '1+2'],
            'shipping street'         => ['brq_SERVICE_ideal_ShippingAddressStreet', 'Straat+%2B'],
            'shipping city'           => ['brq_SERVICE_ideal_ShippingAddressCity', 'Den+Haag'],
            'shipping country name'   => ['brq_SERVICE_ideal_ShippingAddressCountryName', 'Nederland+'],
            'invoice first name'      => ['brq_SERVICE_ideal_InvoiceAddressFirstName', 'Jan+Piet'],
            'invoice last name'       => ['brq_SERVICE_ideal_InvoiceAddressLastName', 'de+Vries'],
            'invoice company name'    => ['brq_SERVICE_ideal_InvoiceAddressCompanyName', 'A+B 100%'],
            'invoice postal code'     => ['brq_SERVICE_ideal_InvoiceAddressPostalCode', '1234+AB'],
            'invoice addition'        => ['brq_SERVICE_ideal_InvoiceAddressAddition', 'A+1'],
            'invoice house number'    => ['brq_SERVICE_ideal_InvoiceAddressHouseNumber', '1+2'],
            'invoice street'          => ['brq_SERVICE_ideal_InvoiceAddressStreet', 'Straat+%2B'],
            'invoice city'            => ['brq_SERVICE_ideal_InvoiceAddressCity', 'Den+Haag'],
            'invoice country name'    => ['brq_SERVICE_ideal_InvoiceAddressCountryName', 'Nederland+'],
        ];
    }

    /**
     * Test: a signature over the still-encoded value of a non-exempt field is rejected,
     * as Buckaroo signs the decoded value.
     */
    public function testValidateSignatureRejectsSignatureOverEncodedNonExemptValue(): void
    {
        // Arrange
        $secretKey = 'test-key';
        $postData = [
            'brq_amount' => '100.00',
            'brq_statusmessage' => 'a+b%2Bc',
            'brq_signature' => sha1('brq_amount=100.00brq_statusmessage=a+b%2Bc' . $secretKey),
        ];

        $request = new Request([], $postData);

        $this->settingsService
            ->method('getSetting')
            ->willReturn($secretKey);

        // Act
        $result = $this->signatureValidationService->validateSignature($request);

        // Assert
        $this->assertFalse($result);
    }
}
