<?php
/**
 * Copyright (c) Microsoft Corporation.  All Rights Reserved.
 * Licensed under the MIT License.  See License in the project root
 * for license information.
 */


namespace Microsoft\Kiota\Authentication;


use Exception;
use Http\Promise\FulfilledPromise;
use Http\Promise\Promise;
use Http\Promise\RejectedPromise;
use InvalidArgumentException;
use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Token\AccessToken;
use Microsoft\Kiota\Abstractions\Authentication\AccessTokenProvider;
use Microsoft\Kiota\Abstractions\Authentication\AllowedHostsValidator;
use Microsoft\Kiota\Authentication\Oauth\AuthorizationCodeCertificateContext;
use Microsoft\Kiota\Authentication\Oauth\AuthorizationCodeContext;
use Microsoft\Kiota\Authentication\Oauth\ContinuousAccessEvaluationException;
use Microsoft\Kiota\Authentication\Oauth\ProviderFactory;
use Microsoft\Kiota\Authentication\Cache\AccessTokenCache;
use Microsoft\Kiota\Authentication\Cache\InMemoryAccessTokenCache;
use Microsoft\Kiota\Authentication\Oauth\TokenRequestContext;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Context\Context;
use RuntimeException;
use WeakMap;

/**
 * Class PhpLeagueAccessTokenProvider
 * @package Microsoft\Kiota\Authentication
 * @copyright 2022 Microsoft Corporation
 * @license https://opensource.org/licenses/MIT MIT License
 * @link https://developer.microsoft.com/graph
 */
class PhpLeagueAccessTokenProvider implements AccessTokenProvider
{

    public const CP1_CLAIM = '{"access_token":{"xms_cc":{"values":["cp1"]}}}';
    /**
     * @var TokenRequestContext {@link TokenRequestContext}
     */
    private TokenRequestContext $tokenRequestContext;
    /**
     * @var AllowedHostsValidator Validates whether a token should be fetched for a request url
     */
    private AllowedHostsValidator $allowedHostsValidator;

    public const LOCALHOST_STRINGS = ['localhost' => true, '::1' => true, '[::1]' => true, '127.0.0.1' => true];
    /**
     * @var array<string>
     */
    private array $scopes;
    /** @var TracerInterface $tracer */
    private TracerInterface $tracer;

    /** @var ObservabilityOptions $observabilityOptions */
    private ObservabilityOptions $observabilityOptions;
    /**
     * @var AbstractProvider OAuth 2.0 provider from PHP League library
     */
    private AbstractProvider $oauthProvider;

    /**
     * @var AccessTokenCache Cache to store access token
     */
    private AccessTokenCache $accessTokenCache;

    /** @var string|null Identity owned by this provider, independent of other users of the context. */
    private ?string $cacheIdentity;

    /**
     * Share refresh tokens only while the same cache and sign-in context are in use.
     * A false entry records a redeemed code for which no refresh token is available.
     * @var WeakMap<AccessTokenCache, WeakMap<TokenRequestContext, array<string, array{token: string|false, cacheKeys: array<string, true>}>>>|null
     */
    private static ?WeakMap $sessionRefreshTokens = null;

    /**
     * Creates a new instance
     * @param TokenRequestContext $tokenRequestContext
     * @param array<string> $scopes
     * @param array<string> $allowedHosts
     * @param AbstractProvider|null $oauthProvider when null, defaults to a Microsoft Identity Authentication Provider
     * @param AccessTokenCache|null $accessTokenCache defaults to an in-memory cache
     * @param ObservabilityOptions|null $observabilityOptions
     */
    public function __construct(
        TokenRequestContext $tokenRequestContext,
        array $scopes = [],
        array $allowedHosts = [],
        ?AbstractProvider $oauthProvider = null,
        ?AccessTokenCache $accessTokenCache = null,
        ?ObservabilityOptions $observabilityOptions = null
    )
    {
        $this->tokenRequestContext = $tokenRequestContext;
        $this->scopes = $scopes;
        $this->allowedHostsValidator = new AllowedHostsValidator();
        $this->allowedHostsValidator->setAllowedHosts($allowedHosts);
        $this->oauthProvider = $oauthProvider ?? ProviderFactory::create($tokenRequestContext);
        $this->accessTokenCache = $accessTokenCache === null ? new InMemoryAccessTokenCache() : $accessTokenCache;
        $this->cacheIdentity = $tokenRequestContext->getCacheKey();
        if ($this->cacheIdentity === null) {
            $tokenRequestContext->setCacheKey();
            $this->cacheIdentity = $tokenRequestContext->getCacheKey();
        }
        $this->observabilityOptions = $observabilityOptions ?? new ObservabilityOptions();
        $this->tracer = $this->observabilityOptions::getTracer();

    }

    private const TOKEN_GET_RESULT_KEY = "get_authorization_token_success";
    private const TOKEN_FROM_CACHE_KEY = "get_authorization_from_cache";
    private const CONTAINS_CLAIMS_KEY = "com.microsoft.kiota.authentication.additional_claims_provided";
    private const TOKEN_CACHE_EVENT = 'token_cached';
    private const REFRESH_TOKEN_EVENT = 'refresh_token';
    private const TOKEN_REFRESHED = 'token_refreshed';
    private const REQUEST_NEW_TOKEN_EVENT = 'new_token_requested';
    private const SCOPES_KEY = 'com.microsoft.kiota.authentication.scopes';
    private const URL_VALID_KEY = 'com.microsoft.kiota.authentication.is_url_valid';

    /**
     * @inheritDoc
     */
    public function getAuthorizationTokenAsync(string $url, array $additionalAuthenticationContext = []): Promise
    {
        $span = $this->tracer->spanBuilder('getAuthorizationTokenAsync')->startSpan();
        $scope = $span->activate();
        $parsedUrl = parse_url($url);
        $scheme = $parsedUrl["scheme"] ?? null;
        $host = $parsedUrl["host"] ?? '';
        try {
            if (!$this->getAllowedHostsValidator()->isUrlHostValid($url)) {
                $span->setAttribute(self::URL_VALID_KEY, false);
                return new FulfilledPromise(null);
            }

            $isLocalhost = $this->isLocalHostUrl($host);

            if ($scheme !== 'https' && !$isLocalhost) {
                $span->setAttribute(self::URL_VALID_KEY, false);
                throw new InvalidArgumentException("Invalid URL. External URLs MUST use HTTPS and localhost URLs MAY use HTTP.");
            }
            $span->setAttribute(self::URL_VALID_KEY, true);
            $this->scopes = $this->scopes ?: ["{$scheme}://{$host}/.default"];
            $span->setAttribute(self::SCOPES_KEY, implode(',', $this->scopes));
            $params = $this->getTokenRequestParams();
            $cacheKey = $this->getCacheKey();
            $cachedToken = $cacheKey ? $this->accessTokenCache->getAccessToken($cacheKey) : null;
            $sessionRefreshToken = $this->getSessionRefreshToken($cacheKey, $cachedToken);
            $refreshToken = $sessionRefreshToken ?: $cachedToken?->getRefreshToken();
            if ($additionalAuthenticationContext['claims'] ?? false) {
                $span->setAttribute(self::CONTAINS_CLAIMS_KEY, true);
                $claims = base64_decode(strval($additionalAuthenticationContext['claims']));
                if ($cachedToken || $sessionRefreshToken !== null) {
                    $token = $this->tryCAETokenRefresh($refreshToken, $params, $claims, $span);
                    $this->cacheToken($token, $span);
                    $span->setAttribute(self::TOKEN_FROM_CACHE_KEY, $cachedToken !== null);
                    $span->setAttribute(self::TOKEN_GET_RESULT_KEY, true);
                    return new FulfilledPromise($token->getToken());
                }
            }

            if ($cachedToken && $cachedToken->getExpires() && !$cachedToken->hasExpired()) {
                $span->setAttribute(self::TOKEN_FROM_CACHE_KEY, true);
                $span->setAttribute(self::TOKEN_GET_RESULT_KEY, true);
                return new FulfilledPromise($cachedToken->getToken());
            }

            if ($refreshToken) {
                $token = $this->refreshToken($refreshToken, $this->getRefreshRequestParams($params), $span);
            } elseif ($sessionRefreshToken === false) {
                throw new RuntimeException('The authorization code has already been redeemed and no refresh token is available. Sign in again.');
            } else {
                $token = $this->requestNewToken($params, $span);
            }
            $this->cacheToken($token, $span);
            $result = new FulfilledPromise($token->getToken());
            $span->setAttribute(self::TOKEN_GET_RESULT_KEY, true);
            $span->setStatus(StatusCode::STATUS_OK);
            return $result;
        }
        catch (\Exception $ex) {
            $span->recordException($ex);
            $span->setStatus(StatusCode::STATUS_ERROR);
            return new RejectedPromise($ex);
        } finally {
            $scope->detach();
            $span->end();
        }
    }

    /**
     * Check if the given host string is a localhost string.
     * @param string $host
     * @return bool
     */
    private function isLocalHostUrl(string $host): bool
    {
        $lowerCasedHost = strtolower($host);
        return array_key_exists($lowerCasedHost, self::LOCALHOST_STRINGS) || $lowerCasedHost === ':';
    }
    /**
     * @inheritDoc
     */
    public function getAllowedHostsValidator(): AllowedHostsValidator
    {
        return $this->allowedHostsValidator;
    }

    /**
     * Returns the underlying OAuth provider
     *
     * @return AbstractProvider
     */
    public function getOauthProvider(): AbstractProvider
    {
        return $this->oauthProvider;
    }

    /**
     * Returns the underlying cache
     *
     * @return AccessTokenCache
     */
    public function getAccessTokenCache(): AccessTokenCache
    {
        return $this->accessTokenCache;
    }

    /**
     * Returns the cache key for this provider's authority, identity, grant, scopes and claims configuration.
     * Returns null until the identity and scopes are known. Context-only cache keys are not used.
     *
     * @return string|null
     */
    public function getCacheKey(): ?string
    {
        $this->cacheIdentity ??= $this->tokenRequestContext->getCacheKey();
        if (!$this->cacheIdentity || !$this->scopes) {
            return null;
        }
        $scopes = array_values(array_unique($this->scopes));
        sort($scopes, SORT_STRING);
        $params = $this->tokenRequestContext->getParams();
        return hash('sha256', serialize([
            $this->oauthProvider->getBaseAccessTokenUrl([]),
            $this->tokenRequestContext->getTenantId(),
            $this->cacheIdentity,
            $this->tokenRequestContext->getGrantType(),
            $params['resource'] ?? null,
            $scopes,
            $params['claims'] ?? null,
            $this->tokenRequestContext->isCAEEnabled()
        ]));
    }

    /**
     * @return TokenRequestContext
     */
    public function getTokenRequestContext(): TokenRequestContext
    {
        return $this->tokenRequestContext;
    }

    /**
     * @return array<string>
     */
    public function getScopes(): array
    {
        return $this->scopes;
    }

    /**
     * @return array<string>
     */
    public function getAllowedHosts(): array
    {
        return $this->allowedHostsValidator->getAllowedHosts();
    }

    /**
     * Attempts to cache the access token if the TokenRequestContext provides a cache key
     * @param AccessToken $token
     * @param SpanInterface $span
     */
    private function cacheToken(AccessToken $token, SpanInterface $span): void
    {
        if ($this->cacheIdentity === null) {
            $this->tokenRequestContext->setCacheKey($token);
            $this->cacheIdentity = $this->tokenRequestContext->getCacheKey();
        }
        $this->rememberSessionRefreshToken($token->getRefreshToken() ?: false);
        if ($cacheKey = $this->getCacheKey()) {
            $this->accessTokenCache->persistAccessToken($cacheKey, $token);
            $this->rememberSessionRefreshToken(false, $cacheKey);
            $span->addEvent(self::TOKEN_CACHE_EVENT);
        }
    }

    private function rememberSessionRefreshToken(string|false $refreshToken, ?string $cacheKey = null): void
    {
        if ($sessionKey = $this->getRefreshSessionKey()) {
            if (self::$sessionRefreshTokens === null) {
                self::$sessionRefreshTokens = new WeakMap();
            }
            $sessions = self::$sessionRefreshTokens[$this->accessTokenCache] ?? null;
            if ($sessions === null) {
                /** @var WeakMap<TokenRequestContext, array<string, array{token: string|false, cacheKeys: array<string, true>}>> $sessions */
                $sessions = new WeakMap();
                self::$sessionRefreshTokens->offsetSet($this->accessTokenCache, $sessions);
            }
            $entries = $sessions[$this->tokenRequestContext] ?? [];
            $entry = $entries[$sessionKey] ?? ['token' => false, 'cacheKeys' => []];
            if ($refreshToken && $refreshToken !== $entry['token']) {
                // A rotation invalidates the association with all other access-token partitions.
                $entry = ['token' => $refreshToken, 'cacheKeys' => []];
            }
            if ($cacheKey !== null) {
                $entry['cacheKeys'][$cacheKey] = true;
            }
            $entries[$sessionKey] = $entry;
            $sessions[$this->tokenRequestContext] = $entries;
        }
    }

    private function getRefreshSessionKey(): ?string
    {
        $context = $this->tokenRequestContext;
        if (!$this->cacheIdentity || !($context instanceof AuthorizationCodeContext || $context instanceof AuthorizationCodeCertificateContext)) {
            return null;
        }
        return serialize([$this->oauthProvider->getBaseAccessTokenUrl([]), $context->getTenantId(),
            $context->getClientId(), $this->cacheIdentity]);
    }

    private function getSessionRefreshToken(?string $cacheKey, ?AccessToken $cachedToken): string|false|null
    {
        $sessionKey = $this->getRefreshSessionKey();
        if ($sessionKey === null) {
            return null;
        }
        $entry = self::$sessionRefreshTokens[$this->accessTokenCache][$this->tokenRequestContext][$sessionKey] ?? null;
        if ($cacheKey !== null && $cachedToken !== null) {
            $cachedRefreshToken = $cachedToken->getRefreshToken() ?: false;
            // Only a partition known to follow the current session can report an external rotation.
            if ($entry === null || $cachedRefreshToken === $entry['token']
                || ($cachedRefreshToken && isset($entry['cacheKeys'][$cacheKey]))) {
                $this->rememberSessionRefreshToken($cachedRefreshToken, $cacheKey);
                return $cachedRefreshToken;
            }
        }
        return $entry['token'] ?? null;
    }

    /**
     * Refreshes token
     * @param string $refreshToken
     * @param array<string, string> $params
     * @param SpanInterface|null $span
     * @return AccessToken
     * @throws IdentityProviderException
     */
    private function refreshToken(string $refreshToken, array $params = [], ?SpanInterface $span = null): AccessToken
    {
        assert($span !== null);
        $span->addEvent(self::REFRESH_TOKEN_EVENT);
        $refreshParams = $this->tokenRequestContext->getRefreshTokenParams($refreshToken);
        if ($params['claims'] ?? false) {
            $refreshParams = $this->mergeClaims($refreshParams, $params['claims']);
            unset($params['claims']);
        }
        $params = array_merge($refreshParams, $params);
        $result = $this->oauthProvider->getAccessToken('refresh_token', $params);
        $this->rememberSessionRefreshToken($result->getRefreshToken() ?: $refreshToken);
        $span->setAttribute(self::TOKEN_REFRESHED, true);
        // @phpstan-ignore-next-line
        return $result;
    }

    /**
     * @return array<string, string>
     */
    private function getTokenRequestParams(): array
    {
        return array_merge($this->tokenRequestContext->getParams(), ['scope' => implode(' ', $this->scopes)]);
    }

    /**
     * @param array<string, string> $params
     * @return array<string, string>
     */
    private function getRefreshRequestParams(array $params): array
    {
        $params = array_intersect_key($params, ['scope' => true, 'resource' => true, 'claims' => true]);
        return $this->tokenRequestContext->isCAEEnabled() ? $this->mergeClaims($params, self::CP1_CLAIM) : $params;
    }

    /**
     * @param array<string, string> $params
     * @param SpanInterface $span
     * @return AccessToken
     * @throws IdentityProviderException
     */
    private function requestNewToken(array $params, SpanInterface $span): AccessToken
    {
        $span->addEvent(self::REQUEST_NEW_TOKEN_EVENT);
        if ($this->tokenRequestContext->isCAEEnabled()) {
            $params = $this->mergeClaims($params, self::CP1_CLAIM);
        }
        // @phpstan-ignore-next-line
        return $this->oauthProvider->getAccessToken($this->tokenRequestContext->getGrantType(), $params);
    }

    /**
     * Attempts to get a new access token using the refresh token + claims.
     * If that fails, call the redirect callback if it's available. Otherwise, fail with an exception containing the
     * claims
     *
     * @param string|null $refreshToken
     * @param array<string, string> $initialParams
     * @param string $claims
     * @param SpanInterface $span
     * @return AccessToken
     * @throws ContinuousAccessEvaluationException
     * @throws IdentityProviderException
     */
    private function tryCAETokenRefresh(?string $refreshToken, array $initialParams, string $claims, SpanInterface $span): AccessToken
    {
        $childSpan = $this->tracer->spanBuilder('tryCAETokenRefresh')
            ->setParent(Context::getCurrent())
            ->addLink($span->getContext())
            ->startSpan();
        $scope = $childSpan->activate();
        try {
            if ($refreshToken) {
                try {
                    $result = $this->refreshToken($refreshToken,
                        $this->mergeClaims($this->getRefreshRequestParams($initialParams), $claims, true),
                        $childSpan);
                    $childSpan->setStatus(StatusCode::STATUS_OK);
                    return $result;
                } catch (\Exception $ex) {
                    $childSpan->recordException($ex);
                    $childSpan->setStatus(StatusCode::STATUS_ERROR);
                }
            }
            $redeemedCode = $this->tokenRequestContext->getGrantType() === 'authorization_code'
                ? ($initialParams['code'] ?? null) : null;
            $this->handleFailedCAETokenRefresh($claims, $childSpan, $redeemedCode);
            return $this->requestNewToken($this->getTokenRequestParams(), $childSpan);
        } finally {
            $scope->detach();
            $childSpan->end();
        }
    }

    /**
     * @param string $claims
     * @param SpanInterface $span
     * @param string|null $redeemedCode
     * @throws ContinuousAccessEvaluationException
     */
    private function handleFailedCAETokenRefresh(string $claims, SpanInterface $span, ?string $redeemedCode): void
    {
        $childSpan = $this->tracer->spanBuilder('handleFailedCAETokenRefresh')
            ->setParent(Context::getCurrent())
            ->addLink($span->getContext())
            ->startSpan();
        try {
            if (!$this->tokenRequestContext->getCAERedirectCallback()) {
                $span->setStatus(StatusCode::STATUS_ERROR);
                $ex = new ContinuousAccessEvaluationException(
                    "Token refresh failed and no redirect callback was provided.
                Use the claims property and redirect your customer to the login page",
                    $claims
                );
                $span->recordException($ex);
                throw $ex;
            }
            $promise = $this->tokenRequestContext->getCAERedirectCallback()($claims);
            if (!$promise instanceof Promise) {
                $span->setStatus(StatusCode::STATUS_ERROR);
                $ex = new ContinuousAccessEvaluationException(
                    "Redirect callback should return a promise that resolves to a valid TokenRequestContext",
                    $claims
                );
                $span->recordException($ex);
                throw $ex;
            }
            $context = null;
            try {
                $context = $promise->wait();
            } catch (Exception $exception) {
                $span->setStatus(StatusCode::STATUS_ERROR);
                $span->recordException($exception);
            }
            if (!$context instanceof TokenRequestContext) {
                $span->setStatus(StatusCode::STATUS_ERROR);
                $ex = new ContinuousAccessEvaluationException(
                    "Redirect callback did not return a valid TokenRequestContext",
                    $claims
                );
                $span->recordException($ex);
                throw $ex;
            }
            if ($redeemedCode !== null && $context->getGrantType() === 'authorization_code'
                && ($context->getParams()['code'] ?? null) === $redeemedCode) {
                $ex = new ContinuousAccessEvaluationException(
                    "Redirect callback must provide a fresh authorization code",
                    $claims
                );
                $childSpan->setStatus(StatusCode::STATUS_ERROR);
                $childSpan->recordException($ex);
                throw $ex;
            }
            if ($context !== $this->tokenRequestContext) {
                $this->tokenRequestContext = $context;
                $this->cacheIdentity = $context->getCacheKey();
            }
        } finally {
            $childSpan->end();
        }
    }

    /**
     * @param array<string, string> $params
     * @param string $claims
     * @param bool $preferIncoming Whether incoming claims replace conflicting configured claims
     * @return array<string, string>
     */
    private function mergeClaims(array $params, string $claims, bool $preferIncoming = false): array
    {
        if ($params['claims'] ?? false) {
            $paramClaims = json_decode($params['claims'], true);
            $newClaims = json_decode($claims, true);
            if (is_array($paramClaims) && is_array($newClaims)) {
                if ($preferIncoming) {
                    $mergedClaims = $paramClaims;
                    foreach ($newClaims as $target => $targetClaims) {
                        $configuredClaims = $paramClaims[$target] ?? null;
                        $mergedClaims[$target] = is_array($configuredClaims) && is_array($targetClaims)
                            ? (object) array_replace($configuredClaims, $targetClaims)
                            : $targetClaims;
                    }
                } else {
                    $mergedClaims = array_merge_recursive($paramClaims, $newClaims);
                }
                $mergedClaimsJson = json_encode($mergedClaims);
                if ($mergedClaimsJson) {
                    $params['claims'] = $mergedClaimsJson;
                    return $params;
                }
            }
        }
        $params['claims'] = $claims;
        return $params;
    }

}
