<?php

declare(strict_types=1);

namespace Buckaroo\Shopware6\Tests\Unit\Service;

use Buckaroo\Shopware6\Service\SalesChannelContextServiceDecorator;
use PHPUnit\Framework\TestCase;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceParameters;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * A generated payment-context token is replaced by the token of the current
 * request, keeping every other parameter, on all supported Shopware versions.
 */
class SalesChannelContextServiceDecoratorTest extends TestCase
{
    private const SALES_CHANNEL_ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const CUSTOMER_ID = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const IMITATING_USER_ID = 'cccccccccccccccccccccccccccccccc';
    private const REQUEST_TOKEN = 'request-token';

    private ?SalesChannelContextServiceParameters $passedParameters = null;

    public function testReplacesPaymentContextTokenWithRequestToken(): void
    {
        $decorator = $this->createDecorator(self::REQUEST_TOKEN);

        $decorator->get($this->parameters('payment-context-0123456789abcdef'));

        $passed = $this->passedParameters;
        $this->assertNotNull($passed);
        $this->assertSame(self::REQUEST_TOKEN, $passed->getToken());
        $this->assertSame(self::SALES_CHANNEL_ID, $passed->getSalesChannelId());
        $this->assertSame(self::CUSTOMER_ID, $passed->getCustomerId());
        if (method_exists($passed, 'getImitatingUserId')) {
            $this->assertSame(self::IMITATING_USER_ID, $passed->getImitatingUserId());
        }
    }

    public function testKeepsPaymentContextTokenWithoutRequestToken(): void
    {
        $parameters = $this->parameters('payment-context-0123456789abcdef');

        $this->createDecorator(null)->get($parameters);

        $this->assertSame($parameters, $this->passedParameters);
    }

    public function testKeepsOtherTokens(): void
    {
        $parameters = $this->parameters('customer-token');

        $this->createDecorator(self::REQUEST_TOKEN)->get($parameters);

        $this->assertSame($parameters, $this->passedParameters);
    }

    /**
     * Shopware 6.5 parameters have no getImitatingUserId()
     */
    public function testImitatingUserIdIsNullWithoutGetter(): void
    {
        $method = new \ReflectionMethod(SalesChannelContextServiceDecorator::class, 'getImitatingUserId');
        $method->setAccessible(true);

        $this->assertNull($method->invoke($this->createDecorator(null), new \stdClass()));
    }

    private function createDecorator(?string $requestToken): SalesChannelContextServiceDecorator
    {
        $inner = $this->createMock(SalesChannelContextServiceInterface::class);
        $inner->method('get')->willReturnCallback(
            function (SalesChannelContextServiceParameters $parameters): SalesChannelContext {
                $this->passedParameters = $parameters;

                return $this->createMock(SalesChannelContext::class);
            }
        );

        $requestStack = new RequestStack();
        $request = new Request();
        if ($requestToken !== null) {
            $request->headers->set(PlatformRequest::HEADER_CONTEXT_TOKEN, $requestToken);
        }
        $requestStack->push($request);

        return new SalesChannelContextServiceDecorator($inner, $requestStack);
    }

    private function parameters(string $token): SalesChannelContextServiceParameters
    {
        return new SalesChannelContextServiceParameters(
            self::SALES_CHANNEL_ID,
            $token,
            null,
            null,
            null,
            null,
            self::CUSTOMER_ID,
            self::IMITATING_USER_ID
        );
    }
}
