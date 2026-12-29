<?php
/**
 * Copyright (c) Microsoft Corporation.  All Rights Reserved.
 * Licensed under the MIT License.  See License in the project root
 * for license information.
 */

namespace Microsoft\Kiota\Http\Middleware\Options;

use Microsoft\Kiota\Abstractions\RequestOption;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;

/**
 * Configures redirect scheme changes and sensitive headers removed on origin changes.
 */
class RedirectOption implements RequestOption
{
    private bool $allowRedirectOnSchemeChange;

    /**
     * @var string[]
     */
    private array $additionalSensitiveHeaders;

    /**
     * @var callable(RequestInterface, UriInterface, UriInterface): RequestInterface|null
     */
    private $scrubSensitiveHeaders;

    /**
     * @param bool $allowRedirectOnSchemeChange Whether redirects may change between HTTP and HTTPS.
     * @param string[] $additionalSensitiveHeaders Additional headers to remove on origin changes.
     * @param callable(RequestInterface, UriInterface, UriInterface): RequestInterface|null $scrubSensitiveHeaders
     * Custom-header policy receiving the redirected request, preceding URI, and redirect URI.
     * Replaces additionalSensitiveHeaders handling; mandatory bearer, cookie, and proxy protections still apply.
     */
    public function __construct(
        bool $allowRedirectOnSchemeChange = false,
        array $additionalSensitiveHeaders = ['X-API-Key', 'Ocp-Apim-Subscription-Key'],
        ?callable $scrubSensitiveHeaders = null
    ) {
        $this->setAllowRedirectOnSchemeChange($allowRedirectOnSchemeChange);
        $this->setAdditionalSensitiveHeaders($additionalSensitiveHeaders);
        $this->setScrubSensitiveHeaders($scrubSensitiveHeaders);
    }

    public function getAllowRedirectOnSchemeChange(): bool
    {
        return $this->allowRedirectOnSchemeChange;
    }

    public function setAllowRedirectOnSchemeChange(bool $allowRedirectOnSchemeChange): self
    {
        $this->allowRedirectOnSchemeChange = $allowRedirectOnSchemeChange;
        return $this;
    }

    /**
     * @return string[]
     */
    public function getAdditionalSensitiveHeaders(): array
    {
        return $this->additionalSensitiveHeaders;
    }

    /**
     * @param string[] $additionalSensitiveHeaders
     */
    public function setAdditionalSensitiveHeaders(array $additionalSensitiveHeaders): self
    {
        foreach ($additionalSensitiveHeaders as $header) {
            if (!is_string($header) || preg_match("/^[!#$%&'*+.^_`|~0-9A-Za-z-]+$/D", $header) !== 1) {
                throw new \InvalidArgumentException('Sensitive header names must be valid HTTP header names.');
            }
        }
        $this->additionalSensitiveHeaders = array_values($additionalSensitiveHeaders);
        return $this;
    }

    /**
     * @return callable(RequestInterface, UriInterface, UriInterface): RequestInterface|null
     */
    public function getScrubSensitiveHeaders(): ?callable
    {
        return $this->scrubSensitiveHeaders;
    }

    /**
     * Overrides custom-header scrubbing on each redirect. Return the modified immutable request
     * without changing its URI. Removed headers stay removed throughout the redirect chain.
     * Null restores the configured additionalSensitiveHeaders policy.
     *
     * @param callable(RequestInterface, UriInterface, UriInterface): RequestInterface|null $scrubSensitiveHeaders
     */
    public function setScrubSensitiveHeaders(?callable $scrubSensitiveHeaders): self
    {
        $this->scrubSensitiveHeaders = $scrubSensitiveHeaders;
        return $this;
    }
}
