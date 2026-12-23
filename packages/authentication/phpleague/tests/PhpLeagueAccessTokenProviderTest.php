<?php

namespace Microsoft\Kiota\Authentication\Test;

use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Http\Promise\FulfilledPromise;
use InvalidArgumentException;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Token\AccessToken;
use Microsoft\Kiota\Authentication\Cache\InMemoryAccessTokenCache;
use Microsoft\Kiota\Authentication\Oauth\AuthorizationCodeCertificateContext;
use Microsoft\Kiota\Authentication\Oauth\AuthorizationCodeContext;
use Microsoft\Kiota\Authentication\Oauth\ClientCredentialCertificateContext;
use Microsoft\Kiota\Authentication\Oauth\ClientCredentialContext;
use Microsoft\Kiota\Authentication\Oauth\ContinuousAccessEvaluationException;
use Microsoft\Kiota\Authentication\Oauth\OnBehalfOfCertificateContext;
use Microsoft\Kiota\Authentication\Oauth\OnBehalfOfContext;
use Microsoft\Kiota\Authentication\Oauth\ProviderFactory;
use Microsoft\Kiota\Authentication\Oauth\TokenRequestContext;
use Microsoft\Kiota\Authentication\PhpLeagueAccessTokenProvider;
use Microsoft\Kiota\Authentication\Test\Stub\StubAccessTokenCache;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use function PHPUnit\Framework\assertEquals;
use function PHPUnit\Framework\assertNotEmpty;
use function PHPUnit\Framework\assertNotNull;

class PhpLeagueAccessTokenProviderTest extends TestCase
{
    private PhpLeagueAccessTokenProvider $defaultTokenProvider;
    private string $testJWT;

    protected function setUp(): void
    {
        $this->defaultTokenProvider = new PhpLeagueAccessTokenProvider(
            new ClientCredentialContext('tenantId', 'clientId', 'clientSecret'),
            ['https://graph.microsoft.com/.default']
        );
        $this->testJWT = "headers.".base64_encode(json_encode(['sub' => '123'])).".signature";
    }

    public function testPassingMultipleScopes(): void
    {
        $tokenProvider = new PhpLeagueAccessTokenProvider(new ClientCredentialContext(
            'tenantId', 'clientId', 'secret'
        ), ['User.Read', 'Calendar.ReadWrite']);
        $mockResponses = [
            function (RequestInterface $request) {
                parse_str($request->getBody()->getContents(), $requestBodyMap);
                $this->assertArrayHasKey('scope', $requestBodyMap);
                $this->assertEquals('User.Read Calendar.ReadWrite', $requestBodyMap['scope']);
                return new Response(200);
            }
        ];
        $tokenProvider->getOauthProvider()->setHttpClient($this->getMockHttpClient($mockResponses));
        $tokenProvider->getAuthorizationTokenAsync('https://example.com');
    }

    public function testGetAuthorizationTokenWithSuccessfulTokenResponse(): void
    {
        $oauthContexts = $this->getOauthContexts();
        foreach ($oauthContexts as $tokenRequestContext) {
            $tokenProvider = new PhpLeagueAccessTokenProvider($tokenRequestContext);
            $mockResponses = [
                function (Request $request) use ($tokenRequestContext) {
                    $expectedUrl = 'https://login.microsoftonline.com/tenantId/oauth2/v2.0/token';
                    $this->assertEquals($expectedUrl, strval($request->getUri()));
                    $expectedBody = array_merge($tokenRequestContext->getParams(), [
                        'scope' => 'https://graph.microsoft.com/.default'
                    ]);
                    parse_str($request->getBody()->getContents(), $requestBodyMap);
                    $this->assertEquals($expectedBody, $requestBodyMap);
                    return new Response(200, [], json_encode(['access_token' => 'abc']));
                }
            ];
            $tokenProvider->getOauthProvider()->setHttpClient($this->getMockHttpClient($mockResponses));
            $this->assertEquals('abc', $tokenProvider->getAuthorizationTokenAsync('https://graph.microsoft.com')->wait());
        }
    }

    public function testGetAuthorizationTokenCachesInMemoryByDefault(): void
    {
        $oauthContexts = $this->getOauthContexts();
        foreach ($oauthContexts as $tokenRequestContext) {
            $tokenProvider = new PhpLeagueAccessTokenProvider($tokenRequestContext);
            $mockResponses = [
                new Response(200, [], json_encode(['access_token' => $this->testJWT, 'expires_in' => 5])),
                new Response(200, [], json_encode(['access_token' => 'xyz', 'expires_in' => 5]))
            ];
            $tokenProvider->getOauthProvider()->setHttpClient($this->getMockHttpClient($mockResponses));
            $this->assertEquals($this->testJWT, $tokenProvider->getAuthorizationTokenAsync('https://graph.microsoft.com')->wait());
            // Second call happens before token expires. We should get the existing access token
            $this->assertEquals($this->testJWT, $tokenProvider->getAuthorizationTokenAsync('https://graph.microsoft.com')->wait());
        }
    }

    public function testGetAuthorizationTokenUsesCachedToken(): void
    {
        $oauthContexts = $this->getOauthContexts();
        /** @var TokenRequestContext $tokenRequestContext */
        foreach ($oauthContexts as $tokenRequestContext) {
            $cache = new InMemoryAccessTokenCache($tokenRequestContext, new AccessToken(['access_token' => $this->testJWT, 'expires' => time() + 5]));
            $tokenProvider = new PhpLeagueAccessTokenProvider($tokenRequestContext, ['https://graph.microsoft.com/.default'], [], null, $cache);
            $cache->persistAccessToken($tokenProvider->getCacheKey(), $cache->getTokenWithContext($tokenRequestContext));
            $mockResponses = [
                new Response(400),
            ];
            $tokenProvider->getOauthProvider()->setHttpClient($this->getMockHttpClient($mockResponses));
            $this->assertEquals($this->testJWT, $tokenProvider->getAuthorizationTokenAsync('https://graph.microsoft.com')->wait());
        }
    }

    public function testNewAccessTokenIsUpdatedToTheCache(): void
    {
        $oauthContexts = $this->getOauthContexts();
        /** @var TokenRequestContext $tokenRequestContext */
        foreach ($oauthContexts as $tokenRequestContext) {
            $cache = new InMemoryAccessTokenCache();
            $tokenProvider = new PhpLeagueAccessTokenProvider($tokenRequestContext, [], [], null, $cache);
            $mockResponses = [
                new Response(200, [], json_encode(['access_token' => $this->testJWT, 'expires_in' => 5])),
            ];
            $tokenProvider->getOauthProvider()->setHttpClient($this->getMockHttpClient($mockResponses));
            $this->assertEquals($this->testJWT, $tokenProvider->getAuthorizationTokenAsync('https://graph.microsoft.com')->wait());
            $this->assertEquals($this->testJWT, $cache->getAccessToken($tokenProvider->getCacheKey())->getToken());
        }
    }

    /**
     * @dataProvider sharedCachePartitions
     */
    public function testSharedCachePartitionsTokens(bool $sharedContext, array $scopesA, array $scopesB, string $authorityB): void
    {
        $contextsB = $this->getOauthContexts();
        foreach ($this->getOauthContexts() as $index => $contextA) {
            $cache = new InMemoryAccessTokenCache();
            $contextB = $sharedContext ? $contextA : $contextsB[$index];
            $providerA = new PhpLeagueAccessTokenProvider($contextA, $scopesA, [], null, $cache);
            $providerB = new PhpLeagueAccessTokenProvider($contextB, $scopesB, [],
                ProviderFactory::create($contextB, [], $authorityB), $cache);
            foreach (['a' => $providerA, 'b' => $providerB] as $token => $provider) {
                $provider->getOauthProvider()->setHttpClient($this->getMockHttpClient([
                    new Response(200, [], json_encode([
                        'access_token' => $token, 'refresh_token' => "refresh-$token", 'expires_in' => 3600
                    ]))
                ]));
            }
            $this->assertSame('a', $providerA->getAuthorizationTokenAsync('https://graph.microsoft.com')->wait());
            $this->assertSame('b', $providerB->getAuthorizationTokenAsync('https://outlook.office.com')->wait());
            $this->assertSame('a', $providerA->getAuthorizationTokenAsync('https://graph.microsoft.com')->wait());
            $this->assertSame('b', $providerB->getAuthorizationTokenAsync('https://outlook.office.com')->wait());
        }
    }

    public function sharedCachePartitions(): array
    {
        $cases = [];
        foreach ([false, true] as $sharedContext) {
            $cases[] = [$sharedContext, ['https://graph.microsoft.com/.default'],
                ['https://outlook.office.com/.default'], 'https://login.microsoftonline.com'];
            $cases[] = [$sharedContext, ['User.Read'], ['Mail.Read'], 'https://login.microsoftonline.com'];
            $cases[] = [$sharedContext, [], [], 'https://login.microsoftonline.com'];
            $cases[] = [$sharedContext, ['User.Read'], ['User.Read'], 'https://login.microsoftonline.us'];
        }
        return $cases;
    }

    public function testSharedCacheSeparatesExplicitClaimsAndCAECapability(): void
    {
        $cache = new InMemoryAccessTokenCache();
        $claims = '{"access_token":{"acrs":{"essential":true,"value":"test"}}}';
        $plain = new ClientCredentialContext('tenant', 'client', 'secret');
        $withClaims = new ClientCredentialContext('tenant', 'client', 'secret', ['claims' => $claims]);
        $withCAE = new ClientCredentialContext('tenant', 'client', 'secret');
        $withCAE->setCAEEnabled(true);
        foreach ([
            ['plain', $plain, null],
            ['claims', $withClaims, $claims],
            ['cae', $withCAE, PhpLeagueAccessTokenProvider::CP1_CLAIM],
        ] as [$token, $context, $expectedClaims]) {
            $provider = new PhpLeagueAccessTokenProvider($context, ['User.Read'], [], null, $cache);
            $provider->getOauthProvider()->setHttpClient($this->getMockHttpClient([
                function (Request $request) use ($token, $expectedClaims) {
                    parse_str($request->getBody()->getContents(), $params);
                    $this->assertSame($expectedClaims, $params['claims'] ?? null);
                    return new Response(200, [], json_encode(['access_token' => $token, 'expires_in' => 3600]));
                }
            ]));

            $this->assertSame($token, $provider->getAuthorizationTokenAsync('https://graph.microsoft.com')->wait());
            $this->assertSame($token, $provider->getAuthorizationTokenAsync('https://graph.microsoft.com')->wait());
        }
    }

    public function testSharedCacheReusesEquivalentScopeSets(): void
    {
        $cache = new InMemoryAccessTokenCache();
        $providerA = new PhpLeagueAccessTokenProvider(
            new ClientCredentialContext('tenant', 'client', 'secret'),
            ['User.Read', 'Mail.Read'], [], null, $cache);
        $providerB = new PhpLeagueAccessTokenProvider(
            new ClientCredentialContext('tenant', 'client', 'secret'),
            ['Mail.Read', 'User.Read', 'Mail.Read'], [], null, $cache);
        $providerA->getOauthProvider()->setHttpClient($this->getMockHttpClient([
            new Response(200, [], json_encode(['access_token' => 'a', 'expires_in' => 3600]))
        ]));
        $providerB->getOauthProvider()->setHttpClient($this->getMockHttpClient([]));
        $this->assertSame('a', $providerA->getAuthorizationTokenAsync('https://graph.microsoft.com')->wait());
        $this->assertSame('a', $providerB->getAuthorizationTokenAsync('https://graph.microsoft.com')->wait());
    }

    public function testSharedCacheReusesTokenForAnInitiallyUninitializedAuthorizationCodeContext(): void
    {
        $context = new AuthorizationCodeContext('tenant', 'client', 'secret', 'code', 'http://localhost');
        $cache = new InMemoryAccessTokenCache();
        $providerA = new PhpLeagueAccessTokenProvider($context, ['User.Read'], [], null, $cache);
        $providerB = new PhpLeagueAccessTokenProvider($context, ['User.Read'], [], null, $cache);
        $providerA->getOauthProvider()->setHttpClient($this->getMockHttpClient([
            new Response(200, [], json_encode(['access_token' => 'a', 'expires_in' => 3600]))
        ]));
        $providerB->getOauthProvider()->setHttpClient($this->getMockHttpClient([]));

        $url = 'https://graph.microsoft.com';
        $this->assertSame('a', $providerA->getAuthorizationTokenAsync($url)->wait());
        $this->assertSame('a', $providerB->getAuthorizationTokenAsync($url)->wait());
    }

    public function testPreloadedRefreshTokenSeedsSessionWithoutOverwritingRotation(): void
    {
        $context = new AuthorizationCodeContext('tenant', 'client', 'secret', 'code', 'http://localhost');
        $cache = new InMemoryAccessTokenCache();
        $preloaded = new AccessToken([
            'access_token' => 'profile', 'refresh_token' => 'preloaded-refresh', 'expires' => time() + 3600
        ]);
        $context->setCacheKey($preloaded);
        $providerA = new PhpLeagueAccessTokenProvider($context, ['User.Read'], [], null, $cache);
        $cache->persistAccessToken($providerA->getCacheKey(), $preloaded);
        $providerA->getOauthProvider()->setHttpClient($this->getMockHttpClient([]));
        $url = 'https://graph.microsoft.com';
        foreach ([
            ['Mail.Read', 'preloaded-refresh', 'mail'],
            ['Calendars.Read', 'rotated-refresh', 'calendar']
        ] as [$scope, $expectedRefreshToken, $accessToken]) {
            $this->assertSame('profile', $providerA->getAuthorizationTokenAsync($url)->wait());
            $provider = new PhpLeagueAccessTokenProvider($context, [$scope], [], null, $cache);
            $provider->getOauthProvider()->setHttpClient($this->getMockHttpClient([
                function (RequestInterface $request) use ($scope, $expectedRefreshToken, $accessToken) {
                    parse_str($request->getBody()->getContents(), $params);
                    $this->assertSame('refresh_token', $params['grant_type']);
                    $this->assertSame($expectedRefreshToken, $params['refresh_token']);
                    $this->assertSame($scope, $params['scope']);
                    return new Response(200, [], json_encode([
                        'access_token' => $accessToken, 'refresh_token' => 'rotated-refresh', 'expires_in' => 3600
                    ]));
                }
            ]));
            $this->assertSame($accessToken, $provider->getAuthorizationTokenAsync($url)->wait());
        }
    }

    public function testRefreshSessionFollowsExternalRotationOnlyFromSynchronizedCachePartition(): void
    {
        $context = new AuthorizationCodeContext('tenant', 'client', 'secret', 'code', 'http://localhost');
        $cache = new InMemoryAccessTokenCache();
        $providerA = new PhpLeagueAccessTokenProvider($context, ['User.Read'], [], null, $cache);
        $providerB = new PhpLeagueAccessTokenProvider($context, ['Mail.Read'], [], null, $cache);
        $client = $this->getMockHttpClient([
            new Response(200, [], json_encode([
                'access_token' => 'profile', 'refresh_token' => 'initial', 'expires_in' => 3600
            ])),
            function (RequestInterface $request) {
                parse_str($request->getBody()->getContents(), $params);
                $this->assertSame('refresh_token', $params['grant_type']);
                $this->assertSame('external', $params['refresh_token']);
                return new Response(200, [], json_encode(['access_token' => 'new-profile', 'expires_in' => 3600]));
            },
            function (RequestInterface $request) {
                parse_str($request->getBody()->getContents(), $params);
                $this->assertSame('external', $params['refresh_token']);
                return new Response(200, [], json_encode([
                    'access_token' => 'mail', 'refresh_token' => 'local-rotation', 'expires_in' => 3600
                ]));
            },
            function (RequestInterface $request) {
                parse_str($request->getBody()->getContents(), $params);
                $this->assertSame('local-rotation', $params['refresh_token']);
                $this->assertSame('{"access_token":{"test":true}}', $params['claims']);
                return new Response(200, [], json_encode(['access_token' => 'challenged-profile', 'expires_in' => 3600]));
            }
        ]);
        $providerA->getOauthProvider()->setHttpClient($client);
        $providerB->getOauthProvider()->setHttpClient($client);

        $url = 'https://graph.microsoft.com';
        $this->assertSame('profile', $providerA->getAuthorizationTokenAsync($url)->wait());
        $cache->persistAccessToken($providerA->getCacheKey(), new AccessToken([
            'access_token' => 'externally-updated-profile', 'refresh_token' => 'external', 'expires' => time() - 1
        ]));
        $this->assertSame('new-profile', $providerA->getAuthorizationTokenAsync($url)->wait());
        $this->assertSame('mail', $providerB->getAuthorizationTokenAsync($url)->wait());

        $cache->persistAccessToken($providerA->getCacheKey(), new AccessToken([
            'access_token' => 'stale-profile', 'refresh_token' => 'initial', 'expires' => time() + 3600
        ]));
        $claims = ['claims' => base64_encode('{"access_token":{"test":true}}')];
        $this->assertSame('challenged-profile', $providerA->getAuthorizationTokenAsync($url, $claims)->wait());
    }

    public function testSharedAuthorizationCodeContextRefreshesForDifferentScopes(): void
    {
        $context = new AuthorizationCodeContext('tenant', 'client', 'secret', 'code', 'http://localhost');
        $cache = new InMemoryAccessTokenCache();
        $providerA = new PhpLeagueAccessTokenProvider($context, ['User.Read'], [], null, $cache);
        $providerB = new PhpLeagueAccessTokenProvider($context, ['Mail.Read'], [], null, $cache);
        $client = $this->getMockHttpClient([
            function (RequestInterface $request) {
                parse_str($request->getBody()->getContents(), $params);
                $this->assertSame('authorization_code', $params['grant_type']);
                $this->assertSame('User.Read', $params['scope']);
                return new Response(200, [], json_encode([
                    'access_token' => 'profile', 'refresh_token' => 'session-refresh', 'expires_in' => 3600
                ]));
            },
            function (RequestInterface $request) {
                parse_str($request->getBody()->getContents(), $params);
                $this->assertSame('refresh_token', $params['grant_type']);
                $this->assertSame('session-refresh', $params['refresh_token']);
                $this->assertSame('Mail.Read', $params['scope']);
                $this->assertArrayNotHasKey('code', $params);
                return new Response(200, [], json_encode([
                    'access_token' => 'mail', 'refresh_token' => 'rotated-refresh', 'expires_in' => 3600
                ]));
            },
            function (RequestInterface $request) {
                parse_str($request->getBody()->getContents(), $params);
                $this->assertSame('refresh_token', $params['grant_type']);
                $this->assertSame('rotated-refresh', $params['refresh_token']);
                $this->assertSame('Calendars.Read', $params['scope']);
                return new Response(200, [], json_encode(['access_token' => 'calendar', 'expires_in' => 3600]));
            },
            function (RequestInterface $request) {
                parse_str($request->getBody()->getContents(), $params);
                $this->assertSame('refresh_token', $params['grant_type']);
                $this->assertSame('rotated-refresh', $params['refresh_token']);
                $this->assertSame('User.Read', $params['scope']);
                return new Response(200, [], json_encode(['access_token' => 'new-profile', 'expires_in' => 3600]));
            },
            function (RequestInterface $request) {
                parse_str($request->getBody()->getContents(), $params);
                $this->assertSame('refresh_token', $params['grant_type']);
                $this->assertSame('rotated-refresh', $params['refresh_token']);
                $this->assertSame('Calendars.Read', $params['scope']);
                return new Response(200, [], json_encode(['access_token' => 'new-calendar', 'expires_in' => 3600]));
            }
        ]);
        $providerA->getOauthProvider()->setHttpClient($client);
        $providerB->getOauthProvider()->setHttpClient($client);

        $url = 'https://graph.microsoft.com';
        $this->assertSame('profile', $providerA->getAuthorizationTokenAsync($url)->wait());
        $this->assertSame('mail', $providerB->getAuthorizationTokenAsync($url)->wait());
        $this->assertSame('profile', $providerA->getAuthorizationTokenAsync($url)->wait());
        $this->assertSame('mail', $providerB->getAuthorizationTokenAsync($url)->wait());

        $providerC = new PhpLeagueAccessTokenProvider($context, ['Calendars.Read'], [], null, $cache);
        $providerC->getOauthProvider()->setHttpClient($client);
        $this->assertSame('calendar', $providerC->getAuthorizationTokenAsync($url)->wait());
        $cache->persistAccessToken($providerA->getCacheKey(), new AccessToken([
            'access_token' => 'profile', 'refresh_token' => 'session-refresh', 'expires' => time() - 1
        ]));
        $cache->persistAccessToken($providerC->getCacheKey(), new AccessToken([
            'access_token' => 'calendar', 'expires' => time() - 1
        ]));
        $this->assertSame('new-profile', $providerA->getAuthorizationTokenAsync($url)->wait());
        $this->assertSame('new-calendar', $providerC->getAuthorizationTokenAsync($url)->wait());

        $providerD = new PhpLeagueAccessTokenProvider($context, ['Files.Read'], [], null, $cache);
        $providerD->getOauthProvider()->setHttpClient($this->getMockHttpClient([
            function (RequestInterface $request) {
                parse_str($request->getBody()->getContents(), $params);
                $this->assertSame('refresh_token', $params['grant_type']);
                return new Response(400, [], json_encode(['error' => 'invalid_grant']));
            }
        ]));
        $this->expectException(IdentityProviderException::class);
        $providerD->getAuthorizationTokenAsync($url)->wait();
    }

    /**
     * @dataProvider requestsWithoutRefreshToken
     */
    public function testRedeemedAuthorizationCodeWithoutRefreshTokenRequiresNewSignIn(
        string $scopes, bool $expireToken
    ): void
    {
        $context = new AuthorizationCodeContext('tenant', 'client', 'secret', 'code', 'http://localhost');
        $cache = new InMemoryAccessTokenCache();
        $providerA = new PhpLeagueAccessTokenProvider($context, ['User.Read'], [], null, $cache);
        $providerB = new PhpLeagueAccessTokenProvider($context, [$scopes], [], null, $cache);
        $providerA->getOauthProvider()->setHttpClient($this->getMockHttpClient([
            new Response(200, [], json_encode(['access_token' => 'profile', 'expires_in' => 3600]))
        ]));
        $providerB->getOauthProvider()->setHttpClient($this->getMockHttpClient([
            function (RequestInterface $request) {
                $this->fail('A spent authorization code must not be sent again.');
            }
        ]));

        $url = 'https://graph.microsoft.com';
        $this->assertSame('profile', $providerA->getAuthorizationTokenAsync($url)->wait());
        $this->assertSame('profile', $providerA->getAuthorizationTokenAsync($url)->wait());
        if ($expireToken) {
            $cache->persistAccessToken($providerA->getCacheKey(), new AccessToken([
                'access_token' => 'profile', 'expires' => time() - 1
            ]));
        }
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Sign in again.');
        $providerB->getAuthorizationTokenAsync($url)->wait();
    }

    public function requestsWithoutRefreshToken(): array
    {
        return [
            'cache miss' => ['Mail.Read', false],
            'expired token' => ['User.Read', true]
        ];
    }

    /**
     * @dataProvider differentRefreshSessions
     */
    public function testAuthorizationCodeContextDoesNotShareRefreshTokensAcrossSessions(
        bool $sharedContext, string $authority
    ): void
    {
        $context = new AuthorizationCodeContext('tenant', 'client', 'secret', 'code', 'http://localhost');
        $cache = new InMemoryAccessTokenCache();
        $providerA = new PhpLeagueAccessTokenProvider($context, ['User.Read'], [], null, $cache);
        $contextB = $sharedContext ? $context :
            new AuthorizationCodeContext('tenant', 'client', 'secret', 'other-code', 'http://localhost');
        if (!$sharedContext) {
            $contextB->setCacheKey(new AccessToken(['access_token' => 'profile']));
        }
        $providerB = new PhpLeagueAccessTokenProvider($contextB, ['Mail.Read'], [],
            ProviderFactory::create($contextB, [], $authority), $cache);
        $providerA->getOauthProvider()->setHttpClient($this->getMockHttpClient([
            new Response(200, [], json_encode([
                'access_token' => 'profile', 'refresh_token' => 'session-refresh', 'expires_in' => 3600
            ]))
        ]));
        $providerB->getOauthProvider()->setHttpClient($this->getMockHttpClient([
            function (RequestInterface $request) {
                parse_str($request->getBody()->getContents(), $params);
                $this->assertSame('authorization_code', $params['grant_type']);
                $this->assertArrayNotHasKey('refresh_token', $params);
                return new Response(200, [], json_encode(['access_token' => 'mail', 'expires_in' => 3600]));
            }
        ]));

        $url = 'https://graph.microsoft.com';
        $this->assertSame('profile', $providerA->getAuthorizationTokenAsync($url)->wait());
        $this->assertSame('mail', $providerB->getAuthorizationTokenAsync($url)->wait());
    }

    public function differentRefreshSessions(): array
    {
        return [
            'different endpoint' => [true, 'https://login.microsoftonline.us'],
            'different sign-in' => [false, 'https://login.microsoftonline.com']
        ];
    }

    public function testPreservesCustomCacheIdentityWhenSharedContextChanges(): void
    {
        $identity = 'caller-supplied-identity';
        $context = $this->createMock(TokenRequestContext::class);
        $context->method('getCacheKey')->willReturnCallback(function () use (&$identity) {
            return $identity;
        });
        $context->method('getTenantId')->willReturn('tenant');
        $context->method('getGrantType')->willReturn('client_credentials');
        $context->method('getParams')->willReturn([]);
        $context->method('getRefreshTokenParams')->willReturnCallback(function (string $refreshToken) {
            return ['refresh_token' => $refreshToken];
        });
        $context->expects($this->never())->method('setCacheKey');
        $cache = new InMemoryAccessTokenCache();
        $provider = new PhpLeagueAccessTokenProvider($context, ['User.Read'], [], null, $cache);
        $key = $provider->getCacheKey();
        $cache->persistAccessToken($key, new AccessToken(['access_token' => 'a', 'expires' => time() + 3600]));
        $identity = 'another-provider-identity';
        $provider->getOauthProvider()->setHttpClient($this->getMockHttpClient([
            new Response(200, [], json_encode(['access_token' => 'refreshed-a', 'expires_in' => 3600])),
            new Response(200, [], json_encode(['access_token' => 'new-a', 'expires_in' => 3600])),
            new Response(200, [], json_encode(['access_token' => 'claims-a', 'expires_in' => 3600]))
        ]));

        $this->assertSame($key, $provider->getCacheKey());
        $this->assertSame('a', $provider->getAuthorizationTokenAsync('https://graph.microsoft.com')->wait());
        $cache->persistAccessToken($key, new AccessToken([
            'access_token' => 'a', 'expires' => time() - 1, 'refresh_token' => 'refresh-a'
        ]));
        $this->assertSame('refreshed-a', $provider->getAuthorizationTokenAsync('https://graph.microsoft.com')->wait());
        $this->assertSame($key, $provider->getCacheKey());
        $this->assertSame('refreshed-a', $cache->getAccessToken($key)->getToken());
        $identity = 'yet-another-provider-identity';
        $cache->persistAccessToken($key, new AccessToken(['access_token' => 'a', 'expires' => time() - 1]));
        $this->assertSame('new-a', $provider->getAuthorizationTokenAsync('https://graph.microsoft.com')->wait());
        $this->assertSame($key, $provider->getCacheKey());
        $this->assertSame('new-a', $cache->getAccessToken($key)->getToken());
        $identity = 'changed-before-claims';
        $cache->persistAccessToken($key, new AccessToken([
            'access_token' => 'new-a', 'expires' => time() + 3600, 'refresh_token' => 'refresh-a'
        ]));
        $this->assertSame('claims-a', $provider->getAuthorizationTokenAsync('https://graph.microsoft.com', [
            'claims' => base64_encode('{"access_token":{}}')
        ])->wait());
        $this->assertSame($key, $provider->getCacheKey());
        $this->assertSame('claims-a', $cache->getAccessToken($key)->getToken());
    }

    public function testSharedCacheDoesNotUseUnpartitionedTokens(): void
    {
        $context = new ClientCredentialContext('tenant', 'client', 'secret');
        $cache = new InMemoryAccessTokenCache($context,
            new AccessToken(['access_token' => 'unscoped', 'expires' => time() + 3600]));
        $provider = new PhpLeagueAccessTokenProvider($context, ['User.Read'], [], null, $cache);
        $provider->getOauthProvider()->setHttpClient($this->getMockHttpClient([
            new Response(200, [], json_encode(['access_token' => 'scoped', 'expires_in' => 3600]))
        ]));
        $this->assertSame('scoped', $provider->getAuthorizationTokenAsync('https://graph.microsoft.com')->wait());
    }

    public function testSharedCachePartitionsIdentitiesAndResources(): void
    {
        $contextA = new ClientCredentialContext('tenant', 'client', 'secret');
        foreach ([
            new ClientCredentialContext('other-tenant', 'client', 'secret'),
            new ClientCredentialContext('tenant', 'other-client', 'secret'),
            new ClientCredentialContext('tenant', 'client', 'secret', ['resource' => 'https://outlook.office.com'])
        ] as $contextB) {
            $cache = new InMemoryAccessTokenCache();
            $providerA = new PhpLeagueAccessTokenProvider($contextA, ['User.Read'], [], null, $cache);
            $providerB = new PhpLeagueAccessTokenProvider($contextB, ['User.Read'], [], null, $cache);
            foreach (['a' => $providerA, 'b' => $providerB] as $token => $provider) {
                $provider->getOauthProvider()->setHttpClient($this->getMockHttpClient([
                    new Response(200, [], json_encode(['access_token' => $token, 'expires_in' => 3600]))
                ]));
            }
            $url = 'https://graph.microsoft.com';
            $this->assertSame('a', $providerA->getAuthorizationTokenAsync($url)->wait());
            $this->assertSame('b', $providerB->getAuthorizationTokenAsync($url)->wait());
            $this->assertSame('a', $providerA->getAuthorizationTokenAsync($url)->wait());
        }
    }

    public function testSharedCachePartitionsRefreshAndClaimsRequests(): void
    {
        foreach ([false, true] as $sharedContext) {
            foreach ([false, true] as $claimsRequest) {
                $contextsB = $this->getOauthContexts();
                foreach ($this->getOauthContexts() as $index => $contextA) {
                    $cache = new InMemoryAccessTokenCache();
                    $contextB = $sharedContext ? $contextA : $contextsB[$index];
                    $providerA = new PhpLeagueAccessTokenProvider($contextA, ['User.Read'], [], null, $cache);
                    $providerB = new PhpLeagueAccessTokenProvider($contextB, ['Mail.Read'], [], null, $cache);
                    $sharedAuthorizationCode = $sharedContext && $contextA->getGrantType() === 'authorization_code';
                    foreach (['a' => $providerA, 'b' => $providerB] as $token => $provider) {
                        $provider->getOauthProvider()->setHttpClient($this->getMockHttpClient([
                            new Response(200, [], json_encode([
                                'access_token' => $token, 'refresh_token' => "refresh-$token",
                                'expires' => $claimsRequest ? time() + 3600 : time() - 1
                            ])),
                            function (Request $request) use ($token, $provider, $claimsRequest, $sharedAuthorizationCode) {
                                parse_str($request->getBody()->getContents(), $params);
                                $this->assertSame($sharedAuthorizationCode ? 'refresh-b' : "refresh-$token", $params['refresh_token']);
                                $this->assertSame(implode(' ', $provider->getScopes()), $params['scope']);
                                if ($claimsRequest) {
                                    $this->assertSame('{"access_token":{}}', $params['claims']);
                                }
                                return new Response(200, [], json_encode([
                                    'access_token' => "refreshed-$token", 'expires_in' => 3600
                                ]));
                            }
                        ]));
                    }
                    $url = 'https://graph.microsoft.com';
                    $this->assertSame('a', $providerA->getAuthorizationTokenAsync($url)->wait());
                    $this->assertSame('b', $providerB->getAuthorizationTokenAsync($url)->wait());
                    $claims = $claimsRequest ? ['claims' => base64_encode('{"access_token":{}}')] : [];
                    $this->assertSame('refreshed-a', $providerA->getAuthorizationTokenAsync($url, $claims)->wait());
                    $this->assertSame('refreshed-b', $providerB->getAuthorizationTokenAsync($url, $claims)->wait());
                }
            }
        }
    }

    public function testRefreshRetainsRequestedResourceAndConfiguredClaims(): void
    {
        foreach ([false, true] as $claimsRequest) {
            $context = new ClientCredentialContext('tenant', 'client', 'secret', [
                'resource' => 'resource-a',
                'claims' => '{"access_token":{"acrs":{"value":"configured"}}}'
            ]);
            $context->setCAEEnabled(true);
            $provider = new PhpLeagueAccessTokenProvider($context, ['User.Read']);
            $provider->getOauthProvider()->setHttpClient($this->getMockHttpClient([
                new Response(200, [], json_encode([
                    'access_token' => 'a', 'refresh_token' => 'refresh-a',
                    'expires' => $claimsRequest ? time() + 3600 : time() - 1
                ])),
                function (Request $request) use ($claimsRequest) {
                    parse_str($request->getBody()->getContents(), $params);
                    $this->assertSame('resource-a', $params['resource']);
                    $this->assertSame('User.Read', $params['scope']);
                    $claims = json_decode($params['claims'], true)['access_token'];
                    $this->assertSame($claimsRequest ? 'challenged' : 'configured', $claims['acrs']['value']);
                    $this->assertSame(['cp1'], $claims['xms_cc']['values']);
                    $this->assertSame($claimsRequest, array_key_exists('auth_time', $claims));
                    return new Response(200, [], json_encode(['access_token' => 'refreshed-a', 'expires_in' => 3600]));
                }
            ]));
            $url = 'https://graph.microsoft.com';
            $this->assertSame('a', $provider->getAuthorizationTokenAsync($url)->wait());
            $claims = $claimsRequest
                ? ['claims' => base64_encode('{"access_token":{"acrs":{"value":"challenged"},"auth_time":null}}')]
                : [];
            $this->assertSame('refreshed-a', $provider->getAuthorizationTokenAsync($url, $claims)->wait());
        }
    }

    public function testGetAuthorizationTokenWhenAllowedHostsNotDefined(): void
    {
        $oauthContexts = $this->getOauthContexts();
        foreach ($oauthContexts as $tokenRequestContext) {
            $tokenProvider = new PhpLeagueAccessTokenProvider($tokenRequestContext);
            $mockResponses = [
                new Response(200, [], json_encode(['access_token' => $this->testJWT, 'expires_in' => 5])),
                new Response(200, [], json_encode(['access_token' => 'xyz', 'expires_in' => 5]))
            ];
            $tokenProvider->getOauthProvider()->setHttpClient($this->getMockHttpClient($mockResponses));
            $this->assertEquals($this->testJWT, $tokenProvider->getAuthorizationTokenAsync('https://example.com')->wait());
            // Second call happens before token expires. We should get the existing access token
            $this->assertEquals($this->testJWT, $tokenProvider->getAuthorizationTokenAsync('https://graph.microsoft.com')->wait());
        }
    }

    public function testGetAuthorizationTokenRefreshesTokenIfExpired(): void
    {
        $oauthContexts = $this->getOauthContexts();
        foreach ($oauthContexts as $tokenRequestContext) {
            $tokenProvider = new PhpLeagueAccessTokenProvider($tokenRequestContext, ['https://graph.microsoft.com/.default']);
            $mockResponses = [
                new Response(200, [], json_encode(['access_token' => $this->testJWT, 'expires_in' => 0.1, 'refresh_token' => 'refresh'])),
                function (Request $request) {
                    parse_str($request->getBody()->getContents(), $requestBodyMap);
                    $this->assertArrayHasKey('refresh_token', $requestBodyMap);
                    $this->assertEquals('refresh', $requestBodyMap['refresh_token']);
                    return new Response(200, [], json_encode(['access_token' => 'xyz', 'expires_in' => 1]));
                },
            ];
            $tokenProvider->getOauthProvider()->setHttpClient($this->getMockHttpClient($mockResponses));
            $this->assertEquals($this->testJWT, $tokenProvider->getAuthorizationTokenAsync('https://graph.microsoft.com')->wait());
            sleep(1);
            // Second call happens when token has already expired
            $this->assertEquals('xyz', $tokenProvider->getAuthorizationTokenAsync('https://graph.microsoft.com')->wait());
        }
    }

    public function testGetAuthorizationTokenFetchesNewTokenForReusableGrantsWithoutRefreshTokens(): void
    {
        $oauthContexts = $this->getOauthContexts();
        foreach ($oauthContexts as $tokenRequestContext) {
            if ($tokenRequestContext->getGrantType() === 'authorization_code') {
                continue;
            }
            $tokenProvider = new PhpLeagueAccessTokenProvider($tokenRequestContext, ['https://graph.microsoft.com/.default']);
            $mockResponses = [
                new Response(200, [], json_encode(['access_token' => $this->testJWT, 'expires_in' => 0.1])),
                function (Request $request) use ($tokenRequestContext) {
                    parse_str($request->getBody()->getContents(), $requestBodyMap);
                    $expectedBody = array_merge($tokenRequestContext->getParams(), [
                        'scope' => 'https://graph.microsoft.com/.default'
                    ]);
                    $this->assertEquals($expectedBody, $requestBodyMap);
                    return new Response(200, [], json_encode(['access_token' => 'xyz', 'expires_in' => 1]));
                },
            ];
            $tokenProvider->getOauthProvider()->setHttpClient($this->getMockHttpClient($mockResponses));
            $this->assertEquals($this->testJWT, $tokenProvider->getAuthorizationTokenAsync('https://graph.microsoft.com')->wait());
            sleep(1);
            // Second call happens when token has already expired
            $this->assertEquals('xyz', $tokenProvider->getAuthorizationTokenAsync('https://graph.microsoft.com')->wait());
        }
    }

    public function testGetAuthTokenWithInsecureUrlDoesntReturnAccessToken(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->defaultTokenProvider->getAuthorizationTokenAsync('http://example.com')->wait();
    }

    public function testGetAccessTokenWithLocalhostStringWithHttpReturnsAccessToken(): void
    {
        $tokenRequestContext  = new ClientCredentialContext('tenant', 'client', 'secret');
        foreach(array_keys(PhpLeagueAccessTokenProvider::LOCALHOST_STRINGS) as $host) {
            $mockResponses = [
                function (Request $request) use ($tokenRequestContext, $host) {
                    parse_str($request->getBody()->getContents(), $requestBodyMap);
                    $expectedBody = array_merge($tokenRequestContext->getParams(), [
                        'scope' => "http://$host/.default"
                    ]);
                    $this->assertEquals($expectedBody, $requestBodyMap);
                    return new Response(200, [], json_encode(['access_token' => 'xyz', 'expires_in' => 1]));
                },
            ];
            $tokenProvider = new PhpLeagueAccessTokenProvider($tokenRequestContext, ["http://$host/.default"]);
            $tokenProvider->getOauthProvider()->setHttpClient($this->getMockHttpClient($mockResponses));
            $token         = $tokenProvider->getAuthorizationTokenAsync("http://$host")->wait();
            assertNotEmpty($token);
        }
    }

    public function testCAEMergingClaims(): void
    {
        $additionalClaims = ['claims' => '{"access_token":{"acrs":{"essential":true,"value":"c25"}}}'];
        $oauthContext = new ClientCredentialContext('tenant', 'client', 'secret', $additionalClaims);
        $oauthContext->setCAEEnabled(true);
        $tokenProvider = new PhpLeagueAccessTokenProvider($oauthContext);
        $mockResponses = [
            function (Request $request) {
                parse_str($request->getBody()->getContents(), $requestBodyMap);
                $this->assertArrayHasKey('claims', $requestBodyMap);
                $expected = '{"access_token":{"acrs":{"essential":true,"value":"c25"},"xms_cc":{"values":["cp1"]}}}';
                $this->assertEquals($expected, $requestBodyMap['claims']);
                return new Response(200, [], json_encode(['access_token' => 'xyz', 'expires_in' => 1]));
            }
        ];
        $tokenProvider->getOauthProvider()->setHttpClient($this->getMockHttpClient($mockResponses));
        $tokenProvider->getAuthorizationTokenAsync('https://graph.microsoft.com/users')->wait();
    }

    public function testCAEEnabledAddsCp1ClaimToTokenRequest(): void
    {
        $oauthContexts = $this->getOauthContexts();
        foreach ($oauthContexts as $context) {
            $context->setCAEEnabled(true);
            $tokenProvider = new PhpLeagueAccessTokenProvider($context);
            $mockResponses = [
                function (Request $request) {
                    parse_str($request->getBody()->getContents(), $requestBodyMap);
                    $this->assertArrayHasKey('claims', $requestBodyMap);
                    $this->assertEquals(PhpLeagueAccessTokenProvider::CP1_CLAIM, $requestBodyMap['claims']);
                    return new Response(200, [], json_encode(['access_token' => 'xyz', 'expires_in' => 1]));
                }
            ];
            $tokenProvider->getOauthProvider()->setHttpClient($this->getMockHttpClient($mockResponses));
            $tokenProvider->getAuthorizationTokenAsync('https://graph.microsoft.com/users')->wait();
        }
    }

    public function testCAETokenRefreshContainsClaims(): void
    {
        $oauthContexts = $this->getOauthContexts();
        foreach ($oauthContexts as $context) {
            $context->setCAEEnabled(true);
            $tokenProvider = new PhpLeagueAccessTokenProvider($context);
            $mockResponses = [
                function (Request $request) {
                    parse_str($request->getBody()->getContents(), $requestBodyMap);
                    $this->assertArrayHasKey('claims', $requestBodyMap);
                    $this->assertEquals(PhpLeagueAccessTokenProvider::CP1_CLAIM, $requestBodyMap['claims']);
                    return new Response(200, [], json_encode(['access_token' => $this->testJWT, 'refresh_token' => 'refresh', 'expires_in' => 5]));
                },
                function (Request $refreshTokenRequest) {
                    parse_str($refreshTokenRequest->getBody()->getContents(), $requestBodyMap);
                    $this->assertArrayHasKey('refresh_token', $requestBodyMap);
                    $this->assertEquals('refresh', $requestBodyMap['refresh_token']);
                    $this->assertArrayHasKey('claims', $requestBodyMap);
                    $claims = json_decode($requestBodyMap['claims'], true)['access_token'];
                    $this->assertSame(['essential' => true, 'value' => 'cp1'], $claims['acrs']);
                    $this->assertSame(['cp1'], $claims['xms_cc']['values']);
                    return new Response(200, [], json_encode(['access_token' => 'abc', 'refresh_token' => 'refresh', 'expires_in' => 5]));
                }
            ];
            $tokenProvider->getOauthProvider()->setHttpClient($this->getMockHttpClient($mockResponses));
            $this->assertEquals($this->testJWT, $tokenProvider->getAuthorizationTokenAsync('https://graph.microsoft.com/users')->wait());
            // while cached token exists, make a claims request
            $this->assertEquals('abc', $tokenProvider->getAuthorizationTokenAsync('https://graph.microsoft.com/users', [
                'claims' => 'eyJhY2Nlc3NfdG9rZW4iOnsiYWNycyI6eyJlc3NlbnRpYWwiOnRydWUsInZhbHVlIjoiY3AxIn19fQ=='
            ])->wait());
        }
    }

    public function testFailedCAETokenRefreshWithoutCallbackThrowsException(): void
    {
        $oauthContexts = $this->getOauthContexts();
        foreach ($oauthContexts as $context) {
            $context->setCAEEnabled(true);
            $tokenProvider = new PhpLeagueAccessTokenProvider($context);
            $mockResponses = [
                new Response(200, [], json_encode(['access_token' => $this->testJWT, 'refresh_token' => 'refresh', 'expires_in' => 5])),
                function (Request $refreshTokenRequest) {
                    throw new Exception("Refresh token failed");
                }
            ];
            $tokenProvider->getOauthProvider()->setHttpClient($this->getMockHttpClient($mockResponses));
            $tokenProvider->getAuthorizationTokenAsync('https://graph.microsoft.com/users')->wait();
            // while cached token exists, make a claims request
            try {
                $claims = 'eyJhY2Nlc3NfdG9rZW4iOnsiYWNycyI6eyJlc3NlbnRpYWwiOnRydWUsInZhbHVlIjoiY3AxIn19fQ==';
                $tokenProvider->getAuthorizationTokenAsync('https://graph.microsoft.com/users', [
                    'claims' => $claims
                ])->wait();
            } catch (\Exception $ex) {
                $this->assertInstanceOf(ContinuousAccessEvaluationException::class, $ex);
                $this->assertEquals(base64_decode($claims), $ex->getClaims());
            }
        }
    }

    public function testFailedCAETokenRefreshCallsRedirectCallback(): void
    {
        $oauthContexts = $this->getOauthContexts();
        foreach ($oauthContexts as $context) {
            $context->setCAEEnabled(true);
            $callbackExecuted = false;
            $context->setCAERedirectCallback(function () use (&$callbackExecuted, $context) {
                $callbackExecuted = true;
                return new FulfilledPromise($context);
            });
            $tokenProvider = new PhpLeagueAccessTokenProvider($context);
            $mockResponses = [
                new Response(200, [], json_encode(['access_token' => $this->testJWT, 'refresh_token' => 'refresh', 'expires_in' => 5])),
                function (Request $refreshTokenRequest) {
                    throw new Exception("Refresh token failed");
                }
            ];
            $tokenProvider->getOauthProvider()->setHttpClient($this->getMockHttpClient($mockResponses));
            $tokenProvider->getAuthorizationTokenAsync('https://graph.microsoft.com/users')->wait();
            // while cached token exists, make a claims request
            try {
                $tokenProvider->getAuthorizationTokenAsync('https://graph.microsoft.com/users', [
                    'claims' => 'eyJhY2Nlc3NfdG9rZW4iOnsiYWNycyI6eyJlc3NlbnRpYWwiOnRydWUsInZhbHVlIjoiY3AxIn19fQ=='
                ])->wait();
            } catch (\Exception $ex) {
                $this->assertTrue($callbackExecuted);
            }
        }
    }

    public function testFailedCAERefreshUsingCallbackWithWrongResponseTypeThrowsException(): void
    {
        $oauthContexts = $this->getOauthContexts();
        foreach ($oauthContexts as $context) {
            $context->setCAEEnabled(true);
            $callbackExecuted = false;
            $context->setCAERedirectCallback(function () use (&$callbackExecuted) {
                $callbackExecuted = true;
                return new FulfilledPromise(null);
            });
            $tokenProvider = new PhpLeagueAccessTokenProvider($context);
            $mockResponses = [
                new Response(200, [], json_encode(['access_token' => $this->testJWT, 'refresh_token' => 'refresh', 'expires_in' => 5])),
                function (Request $refreshTokenRequest) {
                    throw new Exception("Refresh token failed");
                }
            ];
            $tokenProvider->getOauthProvider()->setHttpClient($this->getMockHttpClient($mockResponses));
            $tokenProvider->getAuthorizationTokenAsync('https://graph.microsoft.com/users')->wait();
            // while cached token exists, make a claims request
            try {
                $claims = 'eyJhY2Nlc3NfdG9rZW4iOnsiYWNycyI6eyJlc3NlbnRpYWwiOnRydWUsInZhbHVlIjoiY3AxIn19fQ==';
                $tokenProvider->getAuthorizationTokenAsync('https://graph.microsoft.com/users', [
                    'claims' => $claims
                ])->wait();
            } catch (\Exception $ex) {
                $this->assertInstanceOf(ContinuousAccessEvaluationException::class, $ex);
                $this->assertEquals(base64_decode($claims), $ex->getClaims());
            }
        }
    }

    public function testTryCAERefreshWithoutRefreshTokenFails(): void
    {
        $oauthContexts = $this->getOauthContexts();
        foreach ($oauthContexts as $context) {
            $context->setCAEEnabled(true);
            $tokenProvider = new PhpLeagueAccessTokenProvider($context);
            $mockResponses = [
                function (Request $request) {
                    parse_str($request->getBody()->getContents(), $requestBodyMap);
                    $this->assertArrayHasKey('claims', $requestBodyMap);
                    $this->assertEquals(PhpLeagueAccessTokenProvider::CP1_CLAIM, $requestBodyMap['claims']);
                    return new Response(200, [], json_encode(['access_token' => $this->testJWT, 'expires_in' => 5]));
                },
                function (Request $refreshTokenRequest) {
                    parse_str($refreshTokenRequest->getBody()->getContents(), $requestBodyMap);
                    $this->assertArrayHasKey('refresh_token', $requestBodyMap);
                    $this->assertEquals('refresh', $requestBodyMap['refresh_token']);
                    $this->assertArrayHasKey('claims', $requestBodyMap);
                    $this->assertEquals(
                        'eyJhY2Nlc3NfdG9rZW4iOnsiYWNycyI6eyJlc3NlbnRpYWwiOnRydWUsInZhbHVlIjoiY3AxIn19fQ==',
                        base64_encode($requestBodyMap['claims'])
                    );
                    return new Response(200, [], json_encode(['access_token' => 'abc', 'refresh_token' => 'refresh', 'expires_in' => 5]));
                }
            ];
            $tokenProvider->getOauthProvider()->setHttpClient($this->getMockHttpClient($mockResponses));
            $this->assertEquals($this->testJWT, $tokenProvider->getAuthorizationTokenAsync('https://graph.microsoft.com/users')->wait());
            // while cached token exists, make a claims request
            $this->expectException(ContinuousAccessEvaluationException::class);
            $this->assertEquals('abc', $tokenProvider->getAuthorizationTokenAsync('https://graph.microsoft.com/users', [
                'claims' => 'eyJhY2Nlc3NfdG9rZW4iOnsiYWNycyI6eyJlc3NlbnRpYWwiOnRydWUsInZhbHVlIjoiY3AxIn19fQ=='
            ])->wait());
        }
    }

    public function testAuthenticationContinuesAfterCAETokenRefreshSuccess(): void
    {
        $oauthContexts = $this->getOauthContexts();
        $replacementContexts = $this->getOauthContexts('tenantId', 'fresh-code');
        foreach ($oauthContexts as $index => $context) {
            $context->setCAEEnabled(true);
            $replacement = $replacementContexts[$index];
            $callbackExecuted = false;
            $context->setCAERedirectCallback(function () use (&$callbackExecuted, $replacement) {
                $callbackExecuted = true;
                return new FulfilledPromise($replacement);
            });
            $tokenProvider = new PhpLeagueAccessTokenProvider($context);
            $mockResponses = [
                new Response(200, [], json_encode(['access_token' => $this->testJWT, 'refresh_token' => 'refresh', 'expires_in' => 5])),
                function (Request $refreshTokenRequest) {
                    throw new Exception("Refresh token failed");
                },
                new Response(200, [], json_encode(['access_token' => 'xyz', 'refresh_token' => 'refresh', 'expires_in' => 5])),
            ];
            $tokenProvider->getOauthProvider()->setHttpClient($this->getMockHttpClient($mockResponses));
            $this->assertEquals($this->testJWT, $tokenProvider->getAuthorizationTokenAsync('https://graph.microsoft.com/users')->wait());
            // while cached token exists, make a claims request
            $claims = 'eyJhY2Nlc3NfdG9rZW4iOnsiYWNycyI6eyJlc3NlbnRpYWwiOnRydWUsInZhbHVlIjoiY3AxIn19fQ==';
            $this->assertEquals('xyz', $tokenProvider->getAuthorizationTokenAsync('https://graph.microsoft.com/users', [
                'claims' => $claims
            ])->wait());
            $this->assertTrue($callbackExecuted);
        }
    }

    /**
     * @dataProvider caeFallbackCases
     */
    public function testCAEFallbackRequestsAndCachesTokenUsingReplacementContext(
        bool $hasCachedAccessToken, ?string $refreshToken
    ): void
    {
        $context = new AuthorizationCodeContext('tenant', 'client', 'secret', 'initial-code',
            'http://localhost', ['resource' => 'resource-a']);
        $replacement = new AuthorizationCodeContext('tenant', 'client', 'secret', 'replacement-code',
            'http://localhost', ['resource' => 'resource-b']);
        $context->setCAERedirectCallback(fn () => new FulfilledPromise($replacement));
        $cache = new InMemoryAccessTokenCache();
        $provider = new PhpLeagueAccessTokenProvider($context, ['User.Read'], [], null, $cache);
        $scopes = $hasCachedAccessToken ? ['User.Read'] : ['Mail.Read'];
        $challengedProvider = $hasCachedAccessToken ? $provider :
            new PhpLeagueAccessTokenProvider($context, $scopes, [], null, $cache);
        $replacement->setCacheKey(new AccessToken(['access_token' => 'previous-replacement-token']));
        $replacementProvider = new PhpLeagueAccessTokenProvider($replacement, $scopes, [], null, $cache);
        $response = ['access_token' => 'initial-token', 'expires_in' => 3600];
        $mockResponses = [];
        if ($refreshToken !== null) {
            $response['refresh_token'] = $refreshToken;
            $mockResponses[] = function (RequestInterface $request) use ($refreshToken) {
                parse_str($request->getBody()->getContents(), $params);
                $this->assertSame('refresh_token', $params['grant_type']);
                $this->assertSame($refreshToken, $params['refresh_token']);
                return new Response(400, [], json_encode(['error' => 'invalid_grant']));
            };
        }
        array_unshift($mockResponses, new Response(200, [], json_encode($response)));
        $mockResponses[] = function (Request $request) use ($scopes) {
            parse_str($request->getBody()->getContents(), $params);
            $this->assertSame('replacement-code', $params['code']);
            $this->assertSame('resource-b', $params['resource']);
            $this->assertSame(implode(' ', $scopes), $params['scope']);
            return new Response(200, [], json_encode(['access_token' => 'replacement-token', 'expires_in' => 3600]));
        };
        $client = $this->getMockHttpClient($mockResponses);
        $provider->getOauthProvider()->setHttpClient($client);
        $challengedProvider->getOauthProvider()->setHttpClient($client);

        $url = 'https://graph.microsoft.com';
        $this->assertSame('initial-token', $provider->getAuthorizationTokenAsync($url)->wait());
        $initialKey = $provider->getCacheKey();
        $this->assertSame('replacement-token', $challengedProvider->getAuthorizationTokenAsync($url, [
            'claims' => base64_encode('{"access_token":{}}')
        ])->wait());
        $this->assertSame('initial-token', $cache->getAccessToken($initialKey)->getToken());
        $this->assertSame('replacement-token', $cache->getAccessToken($replacementProvider->getCacheKey())->getToken());
    }

    public function caeFallbackCases(): array
    {
        return [
            'cached access token, no refresh token' => [true, null],
            'cached access token, rejected refresh token' => [true, 'refresh-token'],
            'cache miss, no refresh token' => [false, null],
            'cache miss, rejected refresh token' => [false, 'refresh-token']
        ];
    }

    public function testCAEFallbackRejectsPreviouslyRedeemedAuthorizationCode(): void
    {
        $context = new AuthorizationCodeContext('tenant', 'client', 'secret', 'spent-code', 'http://localhost');
        $context->setCAERedirectCallback(fn () => new FulfilledPromise(
            new AuthorizationCodeContext('tenant', 'client', 'secret', 'spent-code', 'http://localhost')
        ));
        $cache = new InMemoryAccessTokenCache();
        $initialProvider = new PhpLeagueAccessTokenProvider($context, ['User.Read'], [], null, $cache);
        $challengedProvider = new PhpLeagueAccessTokenProvider($context, ['Mail.Read'], [], null, $cache);
        $initialProvider->getOauthProvider()->setHttpClient($this->getMockHttpClient([
            new Response(200, [], json_encode(['access_token' => 'profile', 'expires_in' => 3600]))
        ]));
        $challengedProvider->getOauthProvider()->setHttpClient($this->getMockHttpClient([]));
        $url = 'https://graph.microsoft.com';
        $this->assertSame('profile', $initialProvider->getAuthorizationTokenAsync($url)->wait());

        $this->expectException(ContinuousAccessEvaluationException::class);
        $this->expectExceptionMessage('Redirect callback must provide a fresh authorization code');
        $challengedProvider->getAuthorizationTokenAsync($url, [
            'claims' => base64_encode('{"access_token":{}}')
        ])->wait();
    }

    private function getMockHttpClient(array $mockResponses): Client
    {
        return new Client(['handler' => new MockHandler($mockResponses)]);
    }

    /**
     * @param string $tenantId
     * @param string $authCode
     * @return array<TokenRequestContext>
     */
    private function getOauthContexts(string $tenantId = 'tenantId', string $authCode = '123'): array
    {
        $clientId = 'clientId';
        $clientSecret = 'clientSecret';
        $certificatePath = __DIR__. DIRECTORY_SEPARATOR .'sample_cert.pem';
        $privateKeyPath = __DIR__ . DIRECTORY_SEPARATOR . 'sample_private_key.pem';
        $privateKeyPassphrase = 'pass';
        $redirectUri = 'http://localhost:1234';
        $assertion = 'jwtToken';

        return [
            new ClientCredentialContext($tenantId, $clientId, $clientSecret),
            new ClientCredentialCertificateContext($tenantId, $clientId, $certificatePath, $privateKeyPath, $privateKeyPassphrase),
            new AuthorizationCodeContext($tenantId, $clientId, $clientSecret, $authCode, $redirectUri),
            new AuthorizationCodeCertificateContext($tenantId, $clientId, $authCode, $redirectUri, $certificatePath, $privateKeyPath, $privateKeyPassphrase),
            new OnBehalfOfContext($tenantId, $clientId, $tenantId, $assertion),
            new OnBehalfOfCertificateContext($tenantId, $clientId, $assertion, $certificatePath, $privateKeyPath, $privateKeyPassphrase),
        ];
    }
}
