<?php

declare(strict_types=1);

namespace Buckaroo\Shopware6\Storefront\Framework\Cookie;

use Shopware\Storefront\Framework\Cookie\CookieProviderInterface;

// @phpstan-ignore class.implementsDeprecatedInterface (CookieGroupCollectEvent replaces it from Shopware 6.7 only)
class BuckarooCookieProvider implements CookieProviderInterface
{
    private CookieProviderInterface $originalService;

    // @phpstan-ignore parameter.deprecatedInterface (CookieGroupCollectEvent replaces it from Shopware 6.7 only)
    public function __construct(CookieProviderInterface $service)
    {
        $this->originalService = $service;
    }

    /**
     * @return array<mixed>
     */
    public function getCookieGroups(): array
    {
        $cookies = $this->originalService->getCookieGroups();

        foreach ($cookies as &$cookie) {
            // @phpstan-ignore function.alreadyNarrowedType (Shopware 6.5 and 6.6 do not type the cookie groups)
            if (!\is_array($cookie)) {
                continue;
            }

            if (!$this->isRequiredCookieGroup($cookie)) {
                continue;
            }

            if (!\array_key_exists('entries', $cookie)) {
                continue;
            }

            foreach (['__cfduid', 'ARRAffinity', 'ARRAffinitySameSite'] as $key) {
                $cookie['entries'][] = [
                    'snippet_name' => 'Buckaroo Payments - ' . $key,
                    'cookie' => $key,
                ];
            }
        }

        return $cookies;
    }

    /**
     * @param array<mixed> $cookie
     */
    private function isRequiredCookieGroup(array $cookie): bool
    {
        return (\array_key_exists('isRequired', $cookie) && $cookie['isRequired'] === true)
            && (\array_key_exists('snippet_name', $cookie) && $cookie['snippet_name'] === 'cookie.groupRequired');
    }
}
