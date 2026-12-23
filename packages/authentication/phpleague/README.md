# Kiota Authentication Provider Library for PHP

![Build Status](https://github.com/microsoft/kiota-authentication-phpleague-php/actions/workflows/pr-validation.yml/badge.svg)
[![Latest Stable Version](https://poser.pugx.org/microsoft/kiota-authentication-phpleague/version)](https://packagist.org/packages/microsoft/kiota-authentication-phpleague)

The Kiota Authentication provider library for PHP uses the [PHP League OAuth 2.0 client](https://oauth2-client.thephpleague.com/) to authenticate against the Microsoft Identity platform.

A [Kiota](https://github.com/microsoft/kiota) generated project will need a reference to a authentication provider library to authenticate HTTP requests to an API endpoint.

Read more about Kiota [here](https://github.com/microsoft/kiota/blob/main/README.md).


## Using the Kiota Authentication Provider Library for PHP

run `composer require microsoft/kiota-authentication-phpleague` or add the following to your `composer.json` file:

```
{
    "require": {
        // x-release-please-start-version
        "microsoft/kiota-authentication-phpleague": "^2.3.1"
        // x-release-please-end
    }
}
```
## Sharing an access-token cache

Providers partition cache entries by token endpoint, tenant and identity, grant type, resource, and scopes.
Scope order and duplicate scopes do not affect the cache key. Sharing a token request context does not
change another provider's cached identity. Existing context cache keys, including custom keys, are
preserved as identity components rather than used as complete cache keys, including during refresh.

Context-only cache entries (including entries added with `InMemoryAccessTokenCache::withToken()`) are
not used by access-token providers because they do not identify the token's authority or scopes.
To preload a token, initialize the context's identity with `setCacheKey($token)`, construct the provider
with explicit scopes, and call
`$cache->persistAccessToken($provider->getCacheKey(), $token)`.
The provider's `getCacheKey()` returns `null` until its identity and scopes are known; when scopes
are omitted, they are inferred from the first request URL.

Providers that share the same authorization-code context object, cache instance, and token endpoint
can also reuse the sign-in's current refresh token while those objects are alive. Their access tokens
remain separate. If the code was redeemed without a refresh token and a new access token is needed,
the app must obtain a fresh authorization code. This does not share refresh state across PHP requests
or separately created contexts.

## Contributing

This project welcomes contributions and suggestions. This project welcomes contributions and suggestions. Issues and pull requests should be made against the [kiota-php](https://github.com/microsoft/kiota-php/) repository.
This repository is only used for releases.

## Trademarks

This project may contain trademarks or logos for projects, products, or services. Authorized use of Microsoft
trademarks or logos is subject to and must follow
[Microsoft's Trademark & Brand Guidelines](https://www.microsoft.com/en-us/legal/intellectualproperty/trademarks/usage/general).
Use of Microsoft trademarks or logos in modified versions of this project must not cause confusion or imply Microsoft sponsorship.
Any use of third-party trademarks or logos are subject to those third-party's policies.
