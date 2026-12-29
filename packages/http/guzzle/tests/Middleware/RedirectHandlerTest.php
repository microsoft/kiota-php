<?php

namespace Microsoft\Kiota\Http\Test\Middleware;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TooManyRedirectsException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\ProxyOptions;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Utils;
use Microsoft\Kiota\Http\Middleware\KiotaMiddleware;
use Microsoft\Kiota\Http\Middleware\Options\RedirectOption;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;

class RedirectHandlerTest extends TestCase
{
    /**
     * @dataProvider callbackDestinations
     */
    public function testCustomCallbackKeepsApiKeyOnlyForTrustedOrigin(string $destination, bool $keepKey): void
    {
        $history = [];
        $calls = [];
        $stack = new HandlerStack(new MockHandler([
            new Response(302, ['Location' => $destination]),
            new Response(200),
        ]));
        $option = new RedirectOption(
            scrubSensitiveHeaders: static function (
                RequestInterface $request,
                UriInterface $previousUri,
                UriInterface $redirectUri
            ) use (&$calls): RequestInterface {
                $calls[] = [(string) $previousUri, (string) $redirectUri];
                $trusted = $redirectUri->getScheme() === 'https'
                    && strcasecmp($redirectUri->getHost(), 'trusted.example') === 0
                    && ($redirectUri->getPort() ?? 443) === 443;
                return $trusted ? $request : $request->withoutHeader('X-API-Key');
            }
        );
        $stack->push(KiotaMiddleware::redirect($option));
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'proxy' => '']);

        $response = $client->get('https://example.com/start', [
            'headers' => [
                'X-API-Key' => 'test-key',
                'Authorization' => 'Bearer test-token',
                'Cookie' => 'session=test-session',
                'Proxy-Authorization' => 'Basic test-proxy-token',
                'Accept' => 'application/json',
            ],
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([['https://example.com/start', $destination]], $calls);
        $this->assertSame($keepKey ? 'test-key' : '', $history[1]['request']->getHeaderLine('X-API-Key'));
        $this->assertFalse($history[1]['request']->hasHeader('Authorization'));
        $this->assertFalse($history[1]['request']->hasHeader('Cookie'));
        $this->assertFalse($history[1]['request']->hasHeader('Proxy-Authorization'));
        $this->assertSame('application/json', $history[1]['request']->getHeaderLine('Accept'));
    }

    public static function callbackDestinations(): array
    {
        return [
            'trusted origin' => ['https://trusted.example/end', true],
            'untrusted host' => ['https://untrusted.example/end', false],
            'different port' => ['https://trusted.example:8443/end', false],
            'deceptive host suffix' => ['https://trusted.example.evil.invalid/end', false],
        ];
    }

    public function testCustomCallbackCannotRestorePreviouslyRemovedApiKey(): void
    {
        $history = [];
        $calls = [];
        $stack = new HandlerStack(new MockHandler([
            new Response(302, ['Location' => 'https://untrusted.example/first']),
            new Response(302, ['Location' => 'https://trusted.example/end']),
            new Response(200),
        ]));
        $option = new RedirectOption();
        $option->setScrubSensitiveHeaders(static function (
            RequestInterface $request,
            UriInterface $previousUri,
            UriInterface $redirectUri
        ) use (&$calls): RequestInterface {
            $calls[] = [(string) $previousUri, $request->hasHeader('X-API-Key')];
            return $redirectUri->getHost() === 'trusted.example'
                ? $request->withHeader('X-API-Key', 'test-key')
                : $request->withoutHeader('X-API-Key');
        });
        $stack->push(KiotaMiddleware::redirect($option));
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);

        $client->get('https://example.com/start', ['headers' => ['X-API-Key' => 'test-key']]);

        $this->assertSame([
            ['https://example.com/start', true],
            ['https://untrusted.example/first', false],
        ], $calls);
        $this->assertFalse($history[1]['request']->hasHeader('X-API-Key'));
        $this->assertFalse($history[2]['request']->hasHeader('X-API-Key'));
    }

    /**
     * @dataProvider callbackHeaderChanges
     */
    public function testCallbackHeaderChangesPersistAcrossRedirectHops(array $headers): void
    {
        $history = [];
        $calls = [];
        $stack = new HandlerStack(new MockHandler([
            new Response(302, ['Location' => 'https://trusted.example/first']),
            new Response(302, ['Location' => '/second']),
            new Response(302, ['Location' => 'https://untrusted.example/end']),
            new Response(200),
        ]));
        $option = new RedirectOption(scrubSensitiveHeaders: static function (
            RequestInterface $request,
            UriInterface $previousUri,
            UriInterface $redirectUri
        ) use (&$calls): RequestInterface {
            $calls[] = $request->getHeader('X-API-Key');
            if ($redirectUri->getHost() !== 'trusted.example') {
                return $request->withoutHeader('X-API-Key');
            }
            return $previousUri->getHost() !== 'trusted.example'
                ? $request->withHeader('X-API-Key', ['trusted-key', 'second-key-value'])
                : $request;
        });
        $stack->push(KiotaMiddleware::redirect($option));
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);

        $this->assertSame(200, $client->get('https://source.example/start', ['headers' => $headers])->getStatusCode());

        $this->assertSame([
            $headers['X-API-Key'] ?? [],
            ['trusted-key', 'second-key-value'],
            ['trusted-key', 'second-key-value'],
        ], $calls);
        $this->assertSame(['trusted-key', 'second-key-value'], $history[1]['request']->getHeader('X-API-Key'));
        $this->assertSame(['trusted-key', 'second-key-value'], $history[2]['request']->getHeader('X-API-Key'));
        $this->assertFalse($history[3]['request']->hasHeader('X-API-Key'));
    }

    public static function callbackHeaderChanges(): array
    {
        return [
            'replace existing header' => [['X-API-Key' => ['source-only-key']]],
            'add new header' => [[]],
        ];
    }

    public function testPersistedCallbackHeadersRespectGuzzleManagedHeaders(): void
    {
        $history = [];
        $stack = new HandlerStack(new MockHandler([
            new Response(307, ['Location' => 'https://trusted.example/first']),
            new Response(303, ['Location' => '/second']),
            new Response(200),
        ]));
        $option = new RedirectOption(scrubSensitiveHeaders: static function (
            RequestInterface $request,
            UriInterface $previousUri
        ): RequestInterface {
            return $previousUri->getHost() === 'source.example'
                ? $request->withHeader('X-API-Key', 'trusted-key')
                    ->withHeader('Content-Length', '3')
                    ->withHeader('Referer', 'https://source.example/private')
                    ->withHeader('Host', 'custom.example')
                : $request;
        });
        $stack->push(KiotaMiddleware::redirect($option));
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);

        $client->post('https://source.example/start', ['body' => 'abc']);

        $this->assertSame('3', $history[1]['request']->getHeaderLine('Content-Length'));
        $this->assertSame('https://source.example/private', $history[1]['request']->getHeaderLine('Referer'));
        $this->assertSame('custom.example', $history[1]['request']->getHeaderLine('Host'));
        $this->assertSame('GET', $history[2]['request']->getMethod());
        $this->assertSame('', (string) $history[2]['request']->getBody());
        $this->assertFalse($history[2]['request']->hasHeader('Content-Length'));
        $this->assertFalse($history[2]['request']->hasHeader('Referer'));
        $this->assertSame('trusted.example', $history[2]['request']->getHeaderLine('Host'));
        $this->assertSame('trusted-key', $history[2]['request']->getHeaderLine('X-API-Key'));
    }

    /**
     * @dataProvider nonRedirectStatusCodes
     */
    public function testNonRedirectStatusCodesUseGuzzleRules(int $statusCode): void
    {
        $mockHandler = new MockHandler([
            new Response($statusCode, ['Location' => 'http://example.com/unused']),
            new Response(200),
        ]);
        $stack = new HandlerStack($mockHandler);
        $stack->push(KiotaMiddleware::redirect());
        $client = new Client(['handler' => $stack]);

        if (ClientInterface::MAJOR_VERSION < 8) {
            // Guzzle 7 follows all 3xx responses with Location.
            $this->expectException(BadResponseException::class);
            try {
                $client->get('https://example.com/start');
            } finally {
                $this->assertCount(1, $mockHandler);
            }
        } else {
            $response = $client->get('https://example.com/start');
            $this->assertSame($statusCode, $response->getStatusCode());
            $this->assertCount(1, $mockHandler);
        }
    }

    public static function nonRedirectStatusCodes(): array
    {
        return [
            '300' => [300],
            '304' => [304],
            '305' => [305],
            '306' => [306],
            '309' => [309],
        ];
    }

    public function testRequestCallbackOverridesGlobalPolicyWithoutLeaking(): void
    {
        $history = [];
        $stack = new HandlerStack(new MockHandler([
            new Response(302, ['Location' => 'https://trusted.example/end']),
            new Response(200),
            new Response(302, ['Location' => 'https://trusted.example/end']),
            new Response(200),
        ]));
        $stack->push(KiotaMiddleware::redirect());
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);
        $option = new RedirectOption();
        $option->setScrubSensitiveHeaders(static fn(RequestInterface $request): RequestInterface => $request);
        $options = ['headers' => ['X-API-Key' => 'test-key']];

        $client->get('https://example.com/start', $options + [RedirectOption::class => $option]);
        $client->get('https://example.com/start', $options);

        $this->assertSame('test-key', $history[1]['request']->getHeaderLine('X-API-Key'));
        $this->assertFalse($history[3]['request']->hasHeader('X-API-Key'));
    }

    public function testClearingCallbackRestoresDefaultScrubbing(): void
    {
        $history = [];
        $stack = new HandlerStack(new MockHandler([
            new Response(302, ['Location' => 'https://trusted.example/end']),
            new Response(200),
        ]));
        $option = new RedirectOption(scrubSensitiveHeaders: static fn(RequestInterface $request): RequestInterface => $request);
        $option->setScrubSensitiveHeaders(null);
        $stack->push(KiotaMiddleware::redirect($option));
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);

        $client->get('https://example.com/start', ['headers' => ['X-API-Key' => 'test-key']]);

        $this->assertFalse($history[1]['request']->hasHeader('X-API-Key'));
    }

    public function testCallbackDoesNotRunForBlockedDowngrade(): void
    {
        $called = false;
        $mockHandler = new MockHandler([
            new Response(307, ['Location' => 'http://trusted.example/end']),
            new Response(200),
        ]);
        $stack = new HandlerStack($mockHandler);
        $stack->push(KiotaMiddleware::redirect(new RedirectOption(
            scrubSensitiveHeaders: static function (RequestInterface $request) use (&$called): RequestInterface {
                $called = true;
                return $request;
            }
        )));
        $client = new Client(['handler' => $stack]);

        $this->expectException(BadResponseException::class);
        try {
            $client->get('https://example.com/start');
        } finally {
            $this->assertFalse($called);
            $this->assertCount(1, $mockHandler);
        }
    }

    public function testCallbackCannotChangeRedirectDestination(): void
    {
        $mockHandler = new MockHandler([
            new Response(302, ['Location' => 'https://trusted.example/end']),
            new Response(200),
        ]);
        $stack = new HandlerStack($mockHandler);
        $stack->push(KiotaMiddleware::redirect(new RedirectOption(
            scrubSensitiveHeaders: static fn(RequestInterface $request): RequestInterface =>
                $request->withUri(new \GuzzleHttp\Psr7\Uri('http://untrusted.example/end'))
        )));
        $client = new Client(['handler' => $stack]);

        $this->expectException(RequestException::class);
        try {
            $client->get('https://example.com/start');
        } finally {
            $this->assertCount(1, $mockHandler);
        }
    }

    public function testCallbackCannotRestoreMandatoryCredentials(): void
    {
        $history = [];
        $stack = new HandlerStack(new MockHandler([
            new Response(302, ['Location' => 'https://trusted.example/end']),
            new Response(200),
        ]));
        $stack->push(KiotaMiddleware::redirect(new RedirectOption(
            scrubSensitiveHeaders: static fn(RequestInterface $request): RequestInterface =>
                $request->withHeader('Authorization', 'Bearer test-token')
                    ->withHeader('Cookie', 'session=test-session')
                    ->withHeader('Proxy-Authorization', 'Basic test-proxy-token')
        )));
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'proxy' => '']);

        $client->get('https://example.com/start');

        foreach (['Authorization', 'Cookie', 'Proxy-Authorization'] as $header) {
            $this->assertFalse($history[1]['request']->hasHeader($header));
        }
    }

    /**
     * @dataProvider callbackCredentialViews
     * @param array<string> $locations
     * @param array<array<string, bool>> $expectedViews
     */
    public function testCallbackOnlySeesCredentialsThatCanBeSent(array $locations, string $proxy, array $expectedViews): void
    {
        $views = [];
        $responses = array_map(static fn(string $location): Response => new Response(302, ['Location' => $location]), $locations);
        $responses[] = new Response(200);
        $stack = new HandlerStack(new MockHandler($responses));
        $stack->push(KiotaMiddleware::redirect(new RedirectOption(
            allowRedirectOnSchemeChange: true,
            scrubSensitiveHeaders: static function (RequestInterface $request) use (&$views): RequestInterface {
                $view = [];
                foreach (['Authorization', 'Cookie', 'Proxy-Authorization'] as $header) {
                    $view[$header] = $request->hasHeader($header);
                }
                $views[] = $view;
                return $request;
            }
        )));
        $client = new Client(['handler' => $stack, 'proxy' => $proxy]);

        $client->get('http://example.com/start', ['headers' => [
            'Authorization' => 'Bearer test-token',
            'Cookie' => 'session=test-session',
            'Proxy-Authorization' => 'Basic test-proxy-token',
        ]]);

        $this->assertSame($expectedViews, $views);
    }

    public static function callbackCredentialViews(): array
    {
        $all = ['Authorization' => true, 'Cookie' => true, 'Proxy-Authorization' => true];
        $proxyOnly = ['Authorization' => false, 'Cookie' => false, 'Proxy-Authorization' => true];
        $originOnly = ['Authorization' => true, 'Cookie' => true, 'Proxy-Authorization' => false];
        return [
            'same origin' => [['http://example.com/next'], 'http://proxy.example:8080', [$all]],
            'scheme upgrade' => [['https://example.com/next'], 'http://proxy.example:8080', [$proxyOnly]],
            'later same-origin hop' => [
                ['https://example.com/next', 'https://example.com/end'],
                'http://proxy.example:8080',
                [$proxyOnly, $proxyOnly],
            ],
            'without proxy' => [['http://example.com/next'], '', [$originOnly]],
        ];
    }

    /**
     * @dataProvider originChanges
     */
    public function testOriginChangeRemovesSensitiveHeaders(string $uri, string $location, bool $allowSchemeChange): void
    {
        $history = [];
        $headers = [
            'Authorization' => 'Bearer test-token',
            'Cookie' => 'session=test-session',
            'Proxy-Authorization' => 'Basic test-proxy-token',
            'X-API-Key' => 'test-api-key',
            'x-CUSTOM-auth' => 'test-custom-token',
        ];
        $stack = new HandlerStack(new MockHandler([
            new Response(307, ['Location' => $location]),
            new Response(200),
        ]));
        $stack->push(KiotaMiddleware::redirect(new RedirectOption($allowSchemeChange, ['X-API-Key', 'X-Custom-Auth'])));
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'proxy' => '']);

        $response = $client->post($uri, [
            'headers' => $headers + ['Accept' => 'application/json'],
            'body' => '{"value":"test-payload"}',
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertCount(2, $history);
        foreach ($headers as $name => $value) {
            $this->assertSame($value, $history[0]['request']->getHeaderLine($name));
            $this->assertFalse($history[1]['request']->hasHeader($name));
        }
        $this->assertSame('POST', $history[1]['request']->getMethod());
        $this->assertSame('{"value":"test-payload"}', (string) $history[1]['request']->getBody());
        $this->assertSame('application/json', $history[1]['request']->getHeaderLine('Accept'));
    }

    public static function originChanges(): array
    {
        return [
            'host' => ['https://example.com/start', 'https://other.example/end', false],
            'port' => ['https://example.com/start', 'https://example.com:8443/end', false],
            'explicit downgrade with same port' => ['https://example.com:80/start', 'http://example.com/end', true],
            'explicit upgrade with same port' => ['http://example.com:443/start', 'https://example.com/end', true],
        ];
    }

    /**
     * @dataProvider sameOrigins
     */
    public function testSameOriginPreservesCredentials(string $uri, string $location): void
    {
        $history = [];
        $headers = [
            'Authorization' => 'Bearer test-token',
            'Cookie' => 'session=test-session',
            'X-API-Key' => 'test-api-key',
        ];
        $stack = new HandlerStack(new MockHandler([
            new Response(302, ['Location' => $location]),
            new Response(200),
        ]));
        $stack->push(KiotaMiddleware::redirect());
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);

        $this->assertSame(200, $client->get($uri, ['headers' => $headers])->getStatusCode());
        foreach ($headers as $name => $value) {
            $this->assertSame($value, $history[1]['request']->getHeaderLine($name));
        }
    }

    public static function sameOrigins(): array
    {
        return [
            'https default port and host case' => ['https://EXAMPLE.com:443/start', 'https://example.com/end'],
            'http default port and host case' => ['http://EXAMPLE.com:80/start', 'http://example.com/end'],
            'same nondefault port' => ['https://example.com:8443/start', 'https://example.com:8443/end'],
        ];
    }

    /**
     * @dataProvider curlOriginRedirects
     */
    public function testCurlCredentialsFollowOrigin(string $location, bool $keepCredentials): void
    {
        if (!defined('CURLOPT_COOKIE')) {
            $this->markTestSkipped('The cURL extension is required for this test.');
        }
        $history = [];
        $stack = new HandlerStack(new MockHandler([
            new Response(307, ['Location' => $location]),
            new Response(307, ['Location' => '/final']),
            new Response(200),
        ]));
        $stack->push(KiotaMiddleware::redirect(new RedirectOption(true)));
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'proxy' => '']);
        $credentials = [
            CURLOPT_COOKIE => 'session=test-session',
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => 'test-user:test-password',
            CURLOPT_USERNAME => 'test-user',
            CURLOPT_PASSWORD => 'test-password',
            CURLOPT_HTTPHEADER => ['X-API-Key: test-key'],
        ];
        if (defined('CURLOPT_XOAUTH2_BEARER')) {
            $credentials[CURLOPT_XOAUTH2_BEARER] = 'test-token';
        }
        foreach ([
            'CURLOPT_LOGIN_OPTIONS' => 'AUTH=*',
            'CURLOPT_SASL_AUTHZID' => 'test-identity',
            'CURLOPT_AWS_SIGV4' => 'aws:amz:us-east-1:execute-api',
            'CURLOPT_GSSAPI_DELEGATION' => defined('CURLGSSAPI_DELEGATION_FLAG') ? CURLGSSAPI_DELEGATION_FLAG : 2,
            'CURLOPT_NETRC' => defined('CURL_NETRC_REQUIRED') ? CURL_NETRC_REQUIRED : 2,
            'CURLOPT_NETRC_FILE' => 'test-netrc',
        ] as $name => $value) {
            if (defined($name)) {
                $credentials[constant($name)] = $value;
            }
        }
        $curlOptions = $credentials + [CURLOPT_CONNECTTIMEOUT => 3];

        $client->get('https://example.com/start', ['curl' => $curlOptions]);

        $this->assertSame($curlOptions, $history[0]['options']['curl']);
        foreach (array_slice($history, 1) as $hop) {
            foreach ($credentials as $option => $value) {
                $this->assertSame($keepCredentials, array_key_exists($option, $hop['options']['curl']));
                if ($keepCredentials) {
                    $this->assertSame($value, $hop['options']['curl'][$option]);
                }
            }
            $this->assertSame(3, $hop['options']['curl'][CURLOPT_CONNECTTIMEOUT]);
        }
    }

    public static function curlOriginRedirects(): array
    {
        return [
            'same origin' => ['https://example.com/next', true],
            'different host' => ['https://other.example/next', false],
            'different port' => ['https://example.com:8443/next', false],
            'different scheme' => ['http://example.com:443/next', false],
        ];
    }

    /**
     * @dataProvider nativeCookieRedirects
     */
    public function testNativeCookieStateFollowsOrigin(
        string $location,
        bool $keepCookies,
        bool $configureCookies = true
    ): void {
        if (!defined('CURLOPT_COOKIELIST')) {
            $this->markTestSkipped('The cURL extension is required for this test.');
        }
        $history = [];
        $stack = new HandlerStack(new MockHandler([
            new Response(307, ['Location' => $location]),
            new Response(307, ['Location' => '/final']),
            new Response(200),
        ]));
        $stack->push(KiotaMiddleware::redirect());
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'proxy' => '']);
        $cookieOptions = $configureCookies ? [
            CURLOPT_COOKIELIST => 'Set-Cookie: session=test-session; path=/',
            CURLOPT_COOKIEFILE => 'test-cookies.txt',
            CURLOPT_COOKIEJAR => 'test-cookie-jar.txt',
            CURLOPT_COOKIESESSION => true,
            CURLOPT_SHARE => curl_share_init(),
        ] : [];
        $curlOptions = $cookieOptions + [CURLOPT_CONNECTTIMEOUT => 3];

        $client->get('https://example.com/start', ['curl' => $curlOptions]);

        $this->assertSame($curlOptions, $history[0]['options']['curl']);
        foreach (array_slice($history, 1) as $hop) {
            $forwarded = $hop['options']['curl'];
            $this->assertSame(3, $forwarded[CURLOPT_CONNECTTIMEOUT]);
            if ($keepCookies) {
                $this->assertSame($curlOptions, $forwarded);
                continue;
            }
            foreach ([CURLOPT_COOKIEFILE, CURLOPT_COOKIEJAR, CURLOPT_COOKIESESSION] as $option) {
                $this->assertArrayNotHasKey($option, $forwarded);
            }
            if (ClientInterface::MAJOR_VERSION < 8) {
                $this->assertSame('ALL', $forwarded[CURLOPT_COOKIELIST]);
                $this->assertArrayHasKey(CURLOPT_SHARE, $forwarded);
                $this->assertNotNull($forwarded[CURLOPT_SHARE]);
                $this->assertNotSame($cookieOptions[CURLOPT_SHARE] ?? null, $forwarded[CURLOPT_SHARE]);
                $this->assertLessThan(
                    array_search(CURLOPT_COOKIELIST, array_keys($forwarded), true),
                    array_search(CURLOPT_SHARE, array_keys($forwarded), true)
                );
                $share = curl_share_init();
                curl_share_setopt($share, CURLSHOPT_SHARE, CURL_LOCK_DATA_COOKIE);
                $pooled = curl_init();
                $observer = curl_init();
                curl_setopt($pooled, CURLOPT_SHARE, $share);
                curl_setopt($observer, CURLOPT_SHARE, $share);
                curl_setopt($pooled, CURLOPT_COOKIELIST, "example.com\tFALSE\t/\tFALSE\t0\tsession\ttest-session");
                $this->assertCount(1, curl_getinfo($observer, CURLINFO_COOKIELIST));

                curl_reset($pooled);
                curl_setopt_array($pooled, $forwarded);

                $this->assertSame([], curl_getinfo($pooled, CURLINFO_COOKIELIST));
                $this->assertCount(1, curl_getinfo($observer, CURLINFO_COOKIELIST));
            } else {
                $this->assertArrayNotHasKey(CURLOPT_COOKIELIST, $forwarded);
                $this->assertArrayNotHasKey(CURLOPT_SHARE, $forwarded);
            }
        }
    }

    public static function nativeCookieRedirects(): array
    {
        return [
            'same origin' => ['https://example.com/next', true],
            'different host' => ['https://other.example/next', false],
            'different port' => ['https://example.com:8443/next', false],
            'pooled state without cookie options' => ['https://other.example/next', false, false],
        ];
    }

    /**
     * @dataProvider cookieJarRedirects
     */
    public function testCookieJarFollowsOrigin(string $location, array $expectedCookies): void
    {
        $history = [];
        $stack = new HandlerStack(new MockHandler([
            new Response(307, ['Location' => $location, 'Set-Cookie' => 'redirected=test-value; Path=/']),
            new Response(307, ['Location' => '/final']),
            new Response(200),
        ]));
        $stack->push(KiotaMiddleware::redirect());
        $stack->push(Middleware::cookies());
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'proxy' => '']);
        $jar = CookieJar::fromArray(['session' => 'test-session'], 'example.com');

        $client->get('https://example.com/start', ['cookies' => $jar]);

        $this->assertSame(
            $expectedCookies,
            array_map(static fn(array $hop): string => $hop['request']->getHeaderLine('Cookie'), $history)
        );
        $this->assertSame($jar, $history[0]['options']['cookies']);
        $this->assertSame('test-value', $jar->getCookieByName('redirected')?->getValue());
        $this->assertSame('test-session', $jar->getCookieByName('session')?->getValue());
    }

    public static function cookieJarRedirects(): array
    {
        return [
            'same origin' => [
                'https://example.com/next',
                ['session=test-session', 'session=test-session; redirected=test-value', 'session=test-session; redirected=test-value'],
            ],
            'different port' => ['https://example.com:8443/next', ['session=test-session', '', '']],
            'different host' => ['https://other.example/next', ['session=test-session', '', '']],
        ];
    }

    /**
     * @dataProvider curlProxyRedirects
     */
    public function testCurlCredentialsFollowProxyIdentity(
        string $location,
        array $proxy,
        bool $keepCredentials,
        bool $keepProxyHeaders = true
    ): void
    {
        if (!defined('CURLOPT_PROXYUSERPWD')) {
            $this->markTestSkipped('The cURL extension is required for this test.');
        }
        $history = [];
        $stack = new HandlerStack(new MockHandler([
            new Response(307, ['Location' => $location]),
            new Response(307, ['Location' => '/final']),
            new Response(200),
        ]));
        $stack->push(KiotaMiddleware::redirect(new RedirectOption(true)));
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'proxy' => $proxy]);
        $credentials = [
            CURLOPT_PROXYUSERPWD => 'test-user:test-password',
            CURLOPT_PROXYUSERNAME => 'test-user',
            CURLOPT_PROXYPASSWORD => 'test-password',
        ];
        foreach ([
            'CURLOPT_PROXY_SSLCERT' => 'proxy-client.pem',
            'CURLOPT_PROXY_SSLCERT_BLOB' => 'proxy-client-cert',
            'CURLOPT_PROXY_SSLKEY' => 'proxy-client.key',
            'CURLOPT_PROXY_SSLKEY_BLOB' => 'proxy-client-key',
            'CURLOPT_PROXY_KEYPASSWD' => 'test-key-password',
            'CURLOPT_PROXY_TLSAUTH_USERNAME' => 'test-tls-user',
            'CURLOPT_PROXY_TLSAUTH_PASSWORD' => 'test-tls-password',
        ] as $name => $value) {
            if (defined($name)) {
                $credentials[constant($name)] = $value;
            }
        }
        if (defined('CURLOPT_PROXYHEADER')) {
            $credentials[CURLOPT_PROXYHEADER] = ['Proxy-Authorization: Basic test-proxy-token'];
        }
        $curlOptions = $credentials + [CURLOPT_CONNECTTIMEOUT => 3];

        $client->get('https://example.com/start', ['curl' => $curlOptions]);

        $this->assertSame($curlOptions, $history[0]['options']['curl']);
        foreach (array_slice($history, 1) as $hop) {
            foreach ($credentials as $option => $value) {
                $keepOption = $keepCredentials
                    && ($keepProxyHeaders || !defined('CURLOPT_PROXYHEADER') || $option !== CURLOPT_PROXYHEADER);
                $this->assertSame($keepOption, array_key_exists($option, $hop['options']['curl']));
                if ($keepOption) {
                    $this->assertSame($value, $hop['options']['curl'][$option]);
                }
            }
            $this->assertSame(3, $hop['options']['curl'][CURLOPT_CONNECTTIMEOUT]);
        }
    }

    public static function curlProxyRedirects(): array
    {
        $cases = [
            'same proxy across origins' => [
                'https://other.example/next',
                ['https' => 'http://proxy.example:8080'],
                true,
            ],
            'different proxy' => [
                'http://other.example/next',
                ['https' => 'http://proxy.example:8080', 'http' => 'http://second-proxy.example:8080'],
                false,
            ],
            'bypassed proxy' => [
                'https://other.example/next',
                ['https' => 'http://proxy.example:8080', 'no' => ['other.example']],
                false,
            ],
            'no proxy' => ['https://example.com/next', [], false],
        ];
        foreach (['socks4', 'socks4a', 'socks5', 'socks5h'] as $scheme) {
            $cases[$scheme . ' unchanged'] = [
                'https://other.example/next',
                ['https' => $scheme . '://proxy.example:1080'],
                true,
                false,
            ];
            $cases[$scheme . ' changed'] = [
                'http://other.example/next',
                ['https' => $scheme . '://proxy.example:1080', 'http' => $scheme . '://second-proxy.example:1080'],
                false,
            ];
        }
        return $cases;
    }

    /**
     * @dataProvider proxyRedirects
     */
    public function testProxyCredentialsFollowProxyIdentity(
        string $uri,
        string $location,
        $proxy,
        bool $keepCredentials
    ): void {
        $history = [];
        $stack = new HandlerStack(new MockHandler([
            new Response(307, ['Location' => $location]),
            new Response(200),
        ]));
        $stack->push(KiotaMiddleware::redirect(new RedirectOption(true)));
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'proxy' => $proxy]);

        $response = $client->get($uri, [
            'headers' => [
                'Proxy-Authorization' => 'Basic test-proxy-token',
                'X-API-Key' => 'test-api-key',
            ],
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Basic test-proxy-token', $history[0]['request']->getHeaderLine('Proxy-Authorization'));
        $this->assertSame($keepCredentials, $history[1]['request']->hasHeader('Proxy-Authorization'));
        if ($keepCredentials) {
            $this->assertSame('Basic test-proxy-token', $history[1]['request']->getHeaderLine('Proxy-Authorization'));
        }
        if ($uri !== $location && str_contains($location, 'other.example')) {
            $this->assertFalse($history[1]['request']->hasHeader('X-API-Key'));
        }
    }

    public static function proxyRedirects(): array
    {
        $same = 'https://example.com/start';
        $other = 'https://other.example/end';
        $proxy = 'http://proxy.example:8080';
        $matchesNoProxy = method_exists(ProxyOptions::class, 'isUriInNoProxy')
            ? [ProxyOptions::class, 'isUriInNoProxy']
            : static fn(UriInterface $uri, array $noProxy): bool => Utils::isHostInNoProxy($uri->getHost(), $noProxy);
        $cases = [
            'same proxy across origins' => [$same, $other, $proxy, true],
            'same proxy same origin' => [$same, 'https://example.com/end', $proxy, true],
            'no proxy same origin' => [$same, 'https://example.com/end', '', false],
            'no proxy cross origin' => [$same, $other, '', false],
            'bypassed target' => [$same, $other, ['https' => $proxy, 'no' => ['other.example']], false],
            'bypassed source' => [$same, $other, ['https' => $proxy, 'no' => ['example.com']], false],
            'domain suffix bypass' => [$same, 'https://api.other.example/end', ['https' => $proxy, 'no' => ['.other.example']], false],
            'all bypassed' => [$same, $other, ['https' => $proxy, 'no' => ['*']], false],
            'different scheme proxies' => [$same, 'http://other.example/end', ['https' => $proxy, 'http' => 'http://second-proxy.example:8080'], false],
            'same scheme proxies' => [$same, 'http://other.example/end', ['https' => $proxy, 'http' => $proxy], true],
            'proxy host case' => [$same, 'http://other.example/end', ['https' => $proxy, 'http' => 'http://PROXY.example:8080'], true],
            'different proxy ports' => [$same, 'http://other.example/end', ['https' => $proxy, 'http' => 'http://proxy.example:9090'], false],
            'no proxy for target scheme' => [$same, 'http://other.example/end', ['https' => $proxy], false],
            'unmatched bypass' => [$same, $other, ['https' => $proxy, 'no' => ['unrelated.example']], true],
            'port-qualified bypass follows transport rules' => [
                $same,
                $other,
                ['https' => $proxy, 'no' => ['other.example:443']],
                !$matchesNoProxy(new Uri($other), ['other.example:443']),
            ],
            'CIDR bypass' => [
                $same,
                'https://192.168.1.10/end',
                ['https' => $proxy, 'no' => ['192.168.0.0/16']],
                !$matchesNoProxy(new Uri('https://192.168.1.10/end'), ['192.168.0.0/16']),
            ],
            'IPv6 bypass' => [
                $same,
                'https://[::1]/end',
                ['https' => $proxy, 'no' => ['::1']],
                !$matchesNoProxy(new Uri('https://[::1]/end'), ['::1']),
            ],
            'same proxy without scheme' => [$same, 'http://other.example/end', ['https' => 'proxy.example:8080', 'http' => $proxy], true],
        ];
        foreach (['socks4', 'socks4a', 'socks5', 'socks5h'] as $scheme) {
            $cases[$scheme . ' omits HTTP proxy header'] = [$same, $other, $scheme . '://proxy.example:1080', false];
            $cases[$scheme . ' changed'] = [
                $same,
                'http://other.example/end',
                ['https' => $scheme . '://proxy.example:1080', 'http' => $scheme . '://second-proxy.example:1080'],
                false,
            ];
        }
        $cases['unsupported proxy scheme'] = [$same, $other, 'unsupported://proxy.example:1080', false];
        return $cases;
    }

    /**
     * @dataProvider nonHttpProxyRoutes
     */
    public function testNonHttpProxyRoutesRemoveRawProxyAuthorization(string $proxy): void
    {
        if (!defined('CURLOPT_HTTPHEADER')) {
            $this->markTestSkipped('The cURL extension is required for this test.');
        }
        $history = [];
        $stack = new HandlerStack(new MockHandler([
            new Response(307, ['Location' => '/next']),
            new Response(200),
        ]));
        $stack->push(KiotaMiddleware::redirect());
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'proxy' => $proxy]);
        $rawHeaders = [
            'pRoXy-Authorization: Basic test-proxy-token',
            'Proxy-Authorization;',
            'X-Custom: example',
        ];

        $client->get('https://example.com/start', ['curl' => [CURLOPT_HTTPHEADER => $rawHeaders]]);

        $this->assertSame($rawHeaders, $history[0]['options']['curl'][CURLOPT_HTTPHEADER]);
        $this->assertSame(['X-Custom: example'], $history[1]['options']['curl'][CURLOPT_HTTPHEADER]);
    }

    public static function nonHttpProxyRoutes(): array
    {
        return [
            'direct' => [''],
            'SOCKS' => ['socks5://proxy.example:1080'],
        ];
    }

    /**
     * @dataProvider streamContextHeaderRedirects
     * @param string|array<string> $headers
     * @param string|array<string>|null $expectedHeaders
     */
    public function testStreamContextHeadersFollowRedirectPolicy(
        string $location,
        string $proxy,
        $headers,
        $expectedHeaders
    ): void {
        $history = [];
        $stack = new HandlerStack(new MockHandler([
            new Response(307, ['Location' => $location]),
            new Response(200),
        ]));
        $stack->push(KiotaMiddleware::redirect());
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'proxy' => $proxy]);

        $client->get('https://example.com/start', [
            'stream_context' => ['http' => ['header' => $headers], 'ssl' => ['verify_peer' => true]],
        ]);

        $this->assertSame($headers, $history[0]['options']['stream_context']['http']['header']);
        $this->assertTrue($history[1]['options']['stream_context']['ssl']['verify_peer']);
        if ($expectedHeaders === null) {
            $this->assertArrayNotHasKey('header', $history[1]['options']['stream_context']['http']);
        } else {
            $this->assertSame($expectedHeaders, $history[1]['options']['stream_context']['http']['header']);
        }
    }

    public static function streamContextHeaderRedirects(): array
    {
        $headers = "Authorization: Bearer test-token\r\nproxy-authorization: Basic test-proxy-token\r\nX-Custom: example";
        $proxy = 'http://proxy.example:8080';
        return [
            'cross origin' => ['https://other.example/next', $proxy, $headers, null],
            'same origin and proxy' => ['/next', $proxy, $headers, $headers],
            'same origin without proxy' => ['/next', '', $headers, "Authorization: Bearer test-token\r\nX-Custom: example"],
            'header list without proxy' => [
                '/next',
                '',
                ['Proxy-Authorization: Basic test-proxy-token', 'X-Custom: example'],
                ['X-Custom: example'],
            ],
        ];
    }

    /**
     * @dataProvider clientCertificateRedirects
     * @param array<string> $locations
     * @param array<bool> $expectedKept
     */
    public function testClientCertificatesFollowOrigin(array $locations, array $expectedKept): void
    {
        if (!defined('CURLOPT_CONNECTTIMEOUT')) {
            $this->markTestSkipped('The cURL extension is required for this test.');
        }
        $history = [];
        $responses = array_map(static fn(string $location): Response => new Response(307, ['Location' => $location]), $locations);
        $responses[] = new Response(200);
        $stack = new HandlerStack(new MockHandler($responses));
        $stack->push(KiotaMiddleware::redirect());
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'proxy' => '']);
        $curl = [CURLOPT_CONNECTTIMEOUT => 3];
        foreach ([
            'CURLOPT_SSLCERT' => 'client.pem',
            'CURLOPT_SSLCERT_BLOB' => 'client-cert',
            'CURLOPT_SSLKEY' => 'client.key',
            'CURLOPT_SSLKEY_BLOB' => 'client-key',
            'CURLOPT_KEYPASSWD' => 'test-key-password',
            'CURLOPT_TLSAUTH_USERNAME' => 'test-tls-user',
            'CURLOPT_TLSAUTH_PASSWORD' => 'test-tls-password',
        ] as $name => $value) {
            if (defined($name)) {
                $curl[constant($name)] = $value;
            }
        }
        $ssl = ['local_cert' => 'client.pem', 'local_pk' => 'client.key', 'passphrase' => 'test-key-password', 'verify_peer' => true];
        $options = [
            'cert' => ['client.pem', 'test-cert-password'],
            'ssl_key' => ['client.key', 'test-key-password'],
            'curl' => $curl,
            'stream_context' => ['ssl' => $ssl],
        ];

        $client->get('https://example.com/start', $options);

        foreach ($expectedKept as $index => $kept) {
            $hop = $history[$index + 1]['options'];
            foreach (['cert', 'ssl_key'] as $option) {
                $this->assertSame($kept, array_key_exists($option, $hop), $option);
            }
            foreach ($curl as $option => $value) {
                $keepOption = $kept || $option === CURLOPT_CONNECTTIMEOUT;
                $this->assertSame($keepOption, array_key_exists($option, $hop['curl']));
                if ($keepOption) {
                    $this->assertSame($value, $hop['curl'][$option]);
                }
            }
            $this->assertSame($kept ? $ssl : ['verify_peer' => true], $hop['stream_context']['ssl']);
        }
    }

    public static function clientCertificateRedirects(): array
    {
        return [
            'same origin' => [['/next'], [true]],
            'different host' => [['https://other.example/next'], [false]],
            'different port' => [['https://example.com:8443/next'], [false]],
            'later hop back to origin' => [
                ['https://other.example/next', 'https://example.com/end'],
                [false, false],
            ],
        ];
    }

    public function testNativeTransportRedirectsAreDisabled(): void
    {
        $history = [];
        $stack = new HandlerStack(new MockHandler([
            new Response(307, ['Location' => 'https://other.example/next']),
            new Response(200),
        ]));
        $stack->push(KiotaMiddleware::redirect());
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'proxy' => '']);
        $options = ['stream_context' => ['http' => ['follow_location' => 1, 'max_redirects' => 5, 'timeout' => 3]]];
        if (defined('CURLOPT_FOLLOWLOCATION')) {
            $options['curl'] = [CURLOPT_FOLLOWLOCATION => true, CURLOPT_UNRESTRICTED_AUTH => true, CURLOPT_CONNECTTIMEOUT => 3];
        }

        $client->get('https://example.com/start', $options);

        foreach ($history as $hop) {
            $this->assertSame(['timeout' => 3], $hop['options']['stream_context']['http']);
            if (defined('CURLOPT_FOLLOWLOCATION')) {
                $this->assertSame([CURLOPT_CONNECTTIMEOUT => 3], array_intersect_key(
                    $hop['options']['curl'],
                    [CURLOPT_FOLLOWLOCATION => true, CURLOPT_UNRESTRICTED_AUTH => true, CURLOPT_CONNECTTIMEOUT => true]
                ));
            }
        }
    }

    public function testEnvironmentNoProxyBypassDoesNotKeepProxyAuthorization(): void
    {
        $previous = ['no_proxy' => getenv('no_proxy'), 'NO_PROXY' => getenv('NO_PROXY')];
        putenv('no_proxy');
        putenv('NO_PROXY=.internal.example');
        try {
            foreach ([
                'https://other.example/next' => true,
                'https://api.internal.example/next' => ClientInterface::MAJOR_VERSION >= 8,
            ] as $location => $keepProxyAuthorization) {
                $history = [];
                $stack = new HandlerStack(new MockHandler([
                    new Response(307, ['Location' => $location]),
                    new Response(200),
                ]));
                $stack->push(KiotaMiddleware::redirect());
                $stack->push(Middleware::history($history));
                $client = new Client(['handler' => $stack, 'proxy' => 'http://proxy.example:8080']);

                $client->get('https://example.com/start', [
                    'headers' => ['Proxy-Authorization' => 'Basic test-proxy-token'],
                ]);

                $this->assertSame('Basic test-proxy-token', $history[0]['request']->getHeaderLine('Proxy-Authorization'));
                $this->assertSame($keepProxyAuthorization, $history[1]['request']->hasHeader('Proxy-Authorization'), $location);
            }
        } finally {
            foreach ($previous as $name => $value) {
                putenv($value === false ? $name : "$name=$value");
            }
        }
    }

    public function testStreamContextProxyOverrideDoesNotKeepProxyAuthorization(): void
    {
        $history = [];
        $stack = new HandlerStack(new MockHandler([
            new Response(307, ['Location' => 'https://other.example/next']),
            new Response(200),
        ]));
        $stack->push(KiotaMiddleware::redirect());
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'proxy' => 'http://proxy.example:8080']);

        $client->get('https://example.com/start', [
            'headers' => ['Proxy-Authorization' => 'Basic test-proxy-token'],
            'stream_context' => ['http' => ['proxy' => 'tcp://other-proxy.example:8080']],
        ]);

        $this->assertSame('Basic test-proxy-token', $history[0]['request']->getHeaderLine('Proxy-Authorization'));
        $this->assertFalse($history[1]['request']->hasHeader('Proxy-Authorization'));
    }

    /**
     * @dataProvider nativeProxyTypes
     */
    public function testNativeProxyTypeControlsHttpProxyHeaders(
        string $proxy,
        string $proxyTypeName,
        bool $keepHttpHeaders,
        bool $stringType = false
    ): void {
        if (!defined('CURLOPT_PROXYTYPE') || !defined($proxyTypeName)) {
            $this->markTestSkipped('The configured cURL proxy type is required for this test.');
        }
        $history = [];
        $stack = new HandlerStack(new MockHandler([
            new Response(307, ['Location' => '/next']),
            new Response(307, ['Location' => '/final']),
            new Response(200),
        ]));
        $stack->push(KiotaMiddleware::redirect());
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'proxy' => $proxy]);
        $proxyType = $stringType ? (string) constant($proxyTypeName) : constant($proxyTypeName);
        $rawHeaders = ['Proxy-Authorization: Basic test-proxy-token', 'X-Custom: example'];
        $curlOptions = [
            CURLOPT_PROXYTYPE => $proxyType,
            CURLOPT_PROXYUSERPWD => 'test-user:test-password',
            CURLOPT_HTTPHEADER => $rawHeaders,
        ];
        if (defined('CURLOPT_PROXYHEADER')) {
            $curlOptions[CURLOPT_PROXYHEADER] = ['Proxy-Authorization: Basic test-proxy-token'];
        }

        $client->get('https://example.com/start', [
            'headers' => ['Proxy-Authorization' => 'Basic test-proxy-token'],
            'curl' => $curlOptions,
        ]);

        $this->assertSame($curlOptions, $history[0]['options']['curl']);
        foreach (array_slice($history, 1) as $hop) {
            $this->assertSame($keepHttpHeaders, $hop['request']->hasHeader('Proxy-Authorization'));
            $this->assertSame(
                $keepHttpHeaders ? $rawHeaders : ['X-Custom: example'],
                $hop['options']['curl'][CURLOPT_HTTPHEADER]
            );
            $this->assertSame('test-user:test-password', $hop['options']['curl'][CURLOPT_PROXYUSERPWD]);
            $this->assertSame($proxyType, $hop['options']['curl'][CURLOPT_PROXYTYPE]);
            if (defined('CURLOPT_PROXYHEADER')) {
                $this->assertSame($keepHttpHeaders, array_key_exists(CURLOPT_PROXYHEADER, $hop['options']['curl']));
            }
        }
    }

    public static function nativeProxyTypes(): array
    {
        $cases = [
            'native HTTP' => ['proxy.example:1080', 'CURLPROXY_HTTP', true],
            'native HTTP 1.0' => ['proxy.example:1080', 'CURLPROXY_HTTP_1_0', true],
            'native HTTPS' => ['proxy.example:1080', 'CURLPROXY_HTTPS', true],
            'explicit HTTP with native SOCKS' => ['http://proxy.example:1080', 'CURLPROXY_SOCKS5', false],
            'explicit HTTPS overrides native SOCKS' => ['https://proxy.example:1080', 'CURLPROXY_SOCKS5', true],
            'explicit SOCKS overrides native HTTP' => ['socks5h://proxy.example:1080', 'CURLPROXY_HTTP', false],
        ];
        foreach (['CURLPROXY_SOCKS4', 'CURLPROXY_SOCKS4A', 'CURLPROXY_SOCKS5', 'CURLPROXY_SOCKS5_HOSTNAME'] as $name) {
            $cases[$name] = ['proxy.example:1080', $name, false];
            $cases[$name . ' numeric string'] = ['proxy.example:1080', $name, false, true];
        }
        return $cases;
    }

    public function testRequestProxyOverrideDoesNotLeakToSubsequentRequests(): void
    {
        $history = [];
        $stack = new HandlerStack(new MockHandler([
            new Response(302, ['Location' => '/first']),
            new Response(200),
            new Response(302, ['Location' => '/second']),
            new Response(200),
        ]));
        $stack->push(KiotaMiddleware::redirect());
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'proxy' => 'http://proxy.example:8080']);
        $options = ['headers' => ['Proxy-Authorization' => 'Basic test-token']];

        $client->get('https://example.com/start', $options + ['proxy' => '']);
        $client->get('https://example.com/start', $options);

        $this->assertFalse($history[1]['request']->hasHeader('Proxy-Authorization'));
        $this->assertSame('Basic test-token', $history[3]['request']->getHeaderLine('Proxy-Authorization'));
    }

    public function testUnresolvedCurlProxyOverrideDoesNotForwardProxyCredentials(): void
    {
        if (!defined('CURLOPT_PROXY')) {
            $this->markTestSkipped('The cURL extension is required for this test.');
        }
        $history = [];
        $stack = new HandlerStack(new MockHandler([
            new Response(302, ['Location' => '/end']),
            new Response(200),
        ]));
        $stack->push(KiotaMiddleware::redirect());
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'proxy' => 'http://proxy.example:8080']);

        $client->get('https://example.com/start', [
            'headers' => ['Proxy-Authorization' => 'Basic test-token'],
            'curl' => [CURLOPT_PROXY => 'http://different-proxy.example:8080'],
        ]);

        $this->assertFalse($history[1]['request']->hasHeader('Proxy-Authorization'));
    }

    public function testProxyCredentialsStayRemovedAfterBypassedHop(): void
    {
        $history = [];
        $stack = new HandlerStack(new MockHandler([
            new Response(302, ['Location' => 'https://internal.example/first']),
            new Response(302, ['Location' => 'https://example.com/end']),
            new Response(200),
        ]));
        $stack->push(KiotaMiddleware::redirect());
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'proxy' => [
            'https' => 'http://proxy.example:8080',
            'no' => ['internal.example'],
        ]]);

        $client->get('https://example.com/start', ['headers' => ['Proxy-Authorization' => 'Basic test-token']]);

        $this->assertFalse($history[1]['request']->hasHeader('Proxy-Authorization'));
        $this->assertFalse($history[2]['request']->hasHeader('Proxy-Authorization'));
    }

    /**
     * @dataProvider invalidLocations
     */
    public function testRejectsMalformedOrDisallowedLocation(string $location): void
    {
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(307);
        $response->method('hasHeader')->with('Location')->willReturn(true);
        $response->method('getHeaderLine')->with('Location')->willReturn($location);
        $mockHandler = new MockHandler([$response, new Response(200)]);
        $stack = new HandlerStack($mockHandler);
        $stack->push(KiotaMiddleware::redirect(new RedirectOption(true)));
        $handler = $stack->resolve();

        $this->expectException(BadResponseException::class);
        try {
            $handler(new Request('GET', 'https://example.com/start'), [
                'allow_redirects' => ['protocols' => ['http', 'https', 'ftp', 'file', 'javascript']],
            ])->wait();
        } finally {
            $this->assertCount(1, $mockHandler);
        }
    }

    public static function invalidLocations(): array
    {
        return [
            'backslash authority' => ['https://example.com\\@other.example/end'],
            'backslash path' => ['https://example.com/a\\b'],
            'embedded tab' => ["https://example.com/a\tb"],
            'null character' => ["https://example.com/a\0b"],
            'line break' => ["https://example.com/a\r\nb"],
            'delete character' => ["https://example.com/a\x7Fb"],
            'ftp' => ['ftp://example.com/end'],
            'file' => ['file:///private.txt'],
            'javascript' => ['javascript:alert(1)'],
        ];
    }

    public function testSchemePinnedByDefaultAndPerRequestOverrideDoesNotLeak(): void
    {
        $mockHandler = new MockHandler([
            new Response(307, ['Location' => 'https://example.com/end']),
            new Response(200),
            new Response(307, ['Location' => 'https://example.com/end']),
            new Response(200),
        ]);
        $stack = new HandlerStack($mockHandler);
        $stack->push(KiotaMiddleware::redirect());
        $client = new Client(['handler' => $stack]);
        $requestOption = new RedirectOption();
        $requestOption->setAllowRedirectOnSchemeChange(true);

        $this->assertSame(200, $client->get('http://example.com/start', [
            RedirectOption::class => $requestOption,
        ])->getStatusCode());

        $this->expectException(BadResponseException::class);
        try {
            $client->get('http://example.com/start');
        } finally {
            $this->assertCount(1, $mockHandler);
        }
    }

    public function testPerRequestSensitiveHeadersDoNotLeak(): void
    {
        $history = [];
        $stack = new HandlerStack(new MockHandler([
            new Response(302, ['Location' => 'https://other.example/end']),
            new Response(200),
            new Response(302, ['Location' => 'https://other.example/end']),
            new Response(200),
        ]));
        $stack->push(KiotaMiddleware::redirect(new RedirectOption(false, [])));
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);
        $requestOption = new RedirectOption();
        $requestOption->setAdditionalSensitiveHeaders(['X-Custom-Auth']);
        $options = ['headers' => ['X-Custom-Auth' => 'test-token']];

        $client->get('https://example.com/start', $options + [RedirectOption::class => $requestOption]);
        $client->get('https://example.com/start', $options);

        $this->assertFalse($history[1]['request']->hasHeader('X-Custom-Auth'));
        $this->assertSame('test-token', $history[3]['request']->getHeaderLine('X-Custom-Auth'));
    }

    public function testCredentialsAreNotRestoredWhenRedirectReturnsToOriginalOrigin(): void
    {
        $history = [];
        $stack = new HandlerStack(new MockHandler([
            new Response(302, ['Location' => 'https://other.example/end']),
            new Response(302, ['Location' => 'https://example.com/end']),
            new Response(200),
        ]));
        $stack->push(KiotaMiddleware::redirect());
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);

        $client->get('https://example.com/start', ['headers' => ['X-API-Key' => 'test-key']]);

        $this->assertFalse($history[1]['request']->hasHeader('X-API-Key'));
        $this->assertFalse($history[2]['request']->hasHeader('X-API-Key'));
    }

    public function testCredentialsAreNotRestoredOnLaterSameOriginHop(): void
    {
        $history = [];
        $headers = [
            'Authorization' => 'Bearer test-token',
            'Cookie' => 'session=test-session',
            'Proxy-Authorization' => 'Basic test-proxy-token',
            'X-API-Key' => 'test-api-key',
        ];
        $stack = new HandlerStack(new MockHandler([
            new Response(302, ['Location' => 'https://other.example/first']),
            new Response(302, ['Location' => 'https://other.example/second']),
            new Response(200),
        ]));
        $stack->push(KiotaMiddleware::redirect());
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'proxy' => '']);

        $client->get('https://example.com/start', ['headers' => $headers]);

        foreach (array_keys($headers) as $name) {
            $this->assertFalse($history[1]['request']->hasHeader($name));
            $this->assertFalse($history[2]['request']->hasHeader($name));
        }
    }

    public function testRedirectLimitIsPreserved(): void
    {
        $mockHandler = new MockHandler([
            new Response(302, ['Location' => '/first']),
            new Response(302, ['Location' => '/second']),
            new Response(200),
        ]);
        $stack = new HandlerStack($mockHandler);
        $stack->push(KiotaMiddleware::redirect());
        $client = new Client(['handler' => $stack]);

        $this->expectException(TooManyRedirectsException::class);
        try {
            $client->get('https://example.com/start', ['allow_redirects' => ['max' => 1]]);
        } finally {
            $this->assertCount(1, $mockHandler);
        }
    }

    public function testConcurrentRedirectsKeepIndependentOrigins(): void
    {
        $first = new Promise();
        $second = new Promise();
        $requests = [];
        $stack = new HandlerStack(static function (RequestInterface $request) use ($first, $second, &$requests) {
            $uri = (string) $request->getUri();
            $requests[$uri] = $request;
            if ($uri === 'https://first.example/start') {
                return $first;
            }
            if ($uri === 'https://second.example/start') {
                return $second;
            }
            return Create::promiseFor(new Response(200));
        });
        $stack->push(KiotaMiddleware::redirect());
        $client = new Client(['handler' => $stack]);
        $firstRequest = $client->getAsync('https://first.example/start', ['headers' => ['X-API-Key' => 'first-key']]);
        $secondRequest = $client->getAsync('https://second.example/start', ['headers' => ['X-API-Key' => 'second-key']]);

        $first->resolve(new Response(302, ['Location' => '/end']));
        $second->resolve(new Response(302, ['Location' => '/end']));

        $this->assertSame(200, $firstRequest->wait()->getStatusCode());
        $this->assertSame(200, $secondRequest->wait()->getStatusCode());
        $this->assertSame('first-key', $requests['https://first.example/end']->getHeaderLine('X-API-Key'));
        $this->assertSame('second-key', $requests['https://second.example/end']->getHeaderLine('X-API-Key'));
    }
}
