<?php

declare(strict_types=1);

namespace Buckaroo\Shopware6\Tests\Unit\Storefront\Controller;

use Buckaroo\Shopware6\Service\CartService;
use Buckaroo\Shopware6\Service\CustomerService;
use Buckaroo\Shopware6\Service\OrderService;
use Buckaroo\Shopware6\Service\SettingsService;
use Buckaroo\Shopware6\Storefront\Controller\AbstractPaymentController;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Validation\DataBag\DataBag;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;

/**
 * The express checkout product form is read from the posted form data, which
 * can also hold numeric keys.
 */
class AbstractPaymentControllerProductDataTest extends TestCase
{
    private const PRODUCT_ID = '0123456789abcdef0123456789abcdef';

    private const EXPECTED = [
        'id' => self::PRODUCT_ID,
        'quantity' => 2,
        'referencedId' => self::PRODUCT_ID,
        'removable' => true,
        'stackable' => true,
        'type' => 'product',
    ];

    public function testReadsFlatLineItemFieldsAndSkipsNumericKeys(): void
    {
        $prefix = 'lineItems[' . self::PRODUCT_ID . ']';
        $formData = new DataBag([
            0 => 'unrelated',
            $prefix . '[id]' => self::PRODUCT_ID,
            $prefix . '[referencedId]' => self::PRODUCT_ID,
            $prefix . '[type]' => 'product',
            $prefix . '[quantity]' => '2',
        ]);

        $this->assertSame(self::EXPECTED, $this->controller()->productData($formData));
    }

    public function testReadsNestedLineItems(): void
    {
        $formData = new DataBag([
            'lineItems' => [
                self::PRODUCT_ID => [
                    'id' => self::PRODUCT_ID,
                    'referencedId' => self::PRODUCT_ID,
                    'type' => 'product',
                    'quantity' => 2,
                ],
            ],
        ]);

        $this->assertSame(self::EXPECTED, $this->controller()->productData($formData));
    }

    private function controller(): object
    {
        return new class (
            $this->createMock(CartService::class),
            $this->createMock(CustomerService::class),
            $this->createMock(OrderService::class),
            $this->createMock(SettingsService::class),
            $this->createMock(SalesChannelRepository::class)
        ) extends AbstractPaymentController {
            /**
             * @return array<mixed>
             */
            public function productData(DataBag $formData): array
            {
                return $this->getProductData($formData);
            }
        };
    }
}
