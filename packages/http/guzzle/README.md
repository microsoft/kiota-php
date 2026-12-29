# Kiota HTTP Library for PHP

![Build Status](https://github.com/microsoft/kiota-http-guzzle-php/actions/workflows/pr-validation.yml/badge.svg)
[![Latest Stable Version](https://poser.pugx.org/microsoft/kiota-http-guzzle/version)](https://packagist.org/packages/microsoft/kiota-http-guzzle)

The Kiota HTTP Library for PHP is the PHP HTTP library implementation with [Guzzle](http://guzzlephp.org/).

A [Kiota](https://github.com/microsoft/kiota) generated project will need a reference to a HTTP package to make HTTP requests to an API endpoint.

Read more about Kiota [here](https://github.com/microsoft/kiota/blob/main/README.md).

## Using the Kiota HTTP Library for PHP

run `composer require microsoft/kiota-http-guzzle` or add the following to your `composer.json` file:

```
{
    "require": {
        // x-release-please-start-version
        "microsoft/kiota-http-guzzle": "^2.3.1"
        // x-release-please-end
    }
}
```

### HTTP middleware order

The default Guzzle stack runs URL replacement, query parameter name decoding, User-Agent configuration,
Kiota redirects, retries, and header inspection in that order. The first three prepare the initial
request only; a server-provided redirect target goes straight to the per-hop retry and inspection handlers.

Generated clients authenticate in the request adapter, and Guzzle handles response decompression. For
arbitrary requests, place any custom authentication middleware after User-Agent. Request compression
remains opt-in: insert `KiotaMiddleware::compression()` with
`$stack->before('kiotaRedirectHandler', KiotaMiddleware::compression())` on the default stack, after any
custom authentication middleware.

### Redirect authentication headers

By default, redirects cannot change the URI scheme. Origin changes remove `Authorization`, `Cookie`,
`X-API-Key`, and `Ocp-Apim-Subscription-Key`. `Proxy-Authorization` is retained only for the same
identified active HTTP(S) proxy; native SOCKS credentials follow the SOCKS proxy identity.
`RedirectOption` supports additional sensitive header names and a custom
header-scrubbing callback for APIs that intentionally redirect to another trusted origin.

The callback receives the redirected request, the preceding URI, and the target URI. It replaces
the `additionalSensitiveHeaders` policy, so it must handle all custom authentication headers used
by the application. It must return the modified immutable request without changing its URI.
Scheme, bearer-token, cookie, and proxy protections still apply; removed headers stay removed
throughout the redirect chain. Credentials that will be removed are stripped before the callback runs.

Raw cURL header lists and Guzzle 7 stream-context headers are not carried across origin changes,
and their `Proxy-Authorization` lines are removed when proxy credentials are not retained. Proxy
client certificates and TLS-auth credentials are cleared with other proxy credentials. Origin
TLS client certificates, keys, and TLS-auth credentials are not carried across origin changes.
cURL `.netrc` settings are also cleared on origin changes, because a `default` entry matches any host.
On Guzzle 7, a redirect to a host listed in the `no_proxy`/`NO_PROXY` environment variable does
not keep proxy credentials, because libcurl may connect to it directly.
Native cURL and stream redirect following is disabled so every redirect goes through this policy.
Use request headers for headers managed by the redirect callback.
On Guzzle 7, origin changes use an isolated, empty native cURL cookie store.
After an origin change, cookies from a Guzzle cookie jar are not sent; response cookies are still stored.

```php
use Microsoft\Kiota\Http\KiotaClientFactory;
use Microsoft\Kiota\Http\Middleware\Options\RedirectOption;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;

$option = new RedirectOption(
    scrubSensitiveHeaders: static function (
        RequestInterface $request,
        UriInterface $previousUri,
        UriInterface $redirectUri
    ): RequestInterface {
        $sameOrigin = $previousUri->getScheme() === $redirectUri->getScheme()
            && strcasecmp($previousUri->getHost(), $redirectUri->getHost()) === 0
            && ($previousUri->getPort() ?? ($previousUri->getScheme() === 'https' ? 443 : 80))
                === ($redirectUri->getPort() ?? ($redirectUri->getScheme() === 'https' ? 443 : 80));
        $trustedOrigin = $redirectUri->getScheme() === 'https'
            && strcasecmp($redirectUri->getHost(), 'api-new.example.com') === 0
            && ($redirectUri->getPort() ?? 443) === 443;

        if (!$sameOrigin && !$trustedOrigin) {
            return $request->withoutHeader('X-API-Key')
                ->withoutHeader('Ocp-Apim-Subscription-Key');
        }
        return $request;
    }
);

KiotaClientFactory::create()->get('https://api.example.com/resource', [
    RedirectOption::class => $option,
    'headers' => ['X-API-Key' => 'example-key'],
]);
```

Options can also be configured on a custom stack with `KiotaMiddleware::redirect($option)`.
Setting the callback to `null` restores the configured sensitive-header list.

## Contributing

This project welcomes contributions and suggestions.This project welcomes contributions and suggestions. Issues and pull requests should be made against the [kiota-php](https://github.com/microsoft/kiota-php/) repository.
This repository is only used for releases.

## Trademarks

This project may contain trademarks or logos for projects, products, or services. Authorized use of Microsoft
trademarks or logos is subject to and must follow
[Microsoft's Trademark & Brand Guidelines](https://www.microsoft.com/en-us/legal/intellectualproperty/trademarks/usage/general).
Use of Microsoft trademarks or logos in modified versions of this project must not cause confusion or imply Microsoft sponsorship.
Any use of third-party trademarks or logos are subject to those third-party's policies.
