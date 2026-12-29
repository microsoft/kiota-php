<?php

namespace Microsoft\Kiota\Http\Test;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Microsoft\Kiota\Http\Constants;
use Microsoft\Kiota\Http\KiotaClientFactory;
use Microsoft\Kiota\Http\Middleware\Options\RetryOption;
use Microsoft\Kiota\Http\Middleware\Options\UrlReplaceOption;
use Microsoft\Kiota\Http\Middleware\Options\UserAgentHandlerOption;
use Microsoft\Kiota\Http\Middleware\UrlReplaceHandler;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;

class KiotaClientFactoryTest extends TestCase
{
    public function testCreateReturnsClient()
    {
        $this->assertInstanceOf(\GuzzleHttp\Client::class, KiotaClientFactory::create());
    }

    public function testCreateWithMiddleware()
    {
        $handlerStack = new HandlerStack();
        $this->assertInstanceOf(\GuzzleHttp\Client::class, KiotaClientFactory::createWithMiddleware($handlerStack));
    }

    public function testGetDefaultHandlerStack()
    {
        $this->assertInstanceOf(HandlerStack::class, KiotaClientFactory::getDefaultHandlerStack());
    }

    /**
     * @dataProvider insecureRedirects
     */
    public function testDefaultStackRejectsHttpsToHttpRedirect(
        int $statusCode,
        string $uri,
        string $redirectUri,
        $redirectOptions,
        bool $async
    ): void {
        $history = [];
        $mockHandler = new MockHandler([
            new Response($statusCode, ['Location' => $redirectUri]),
            new Response(200),
        ]);
        $stack = KiotaClientFactory::getDefaultHandlerStack();
        $stack->setHandler($mockHandler);
        $stack->push(Middleware::history($history));
        $client = KiotaClientFactory::createWithMiddleware($stack);
        $callbackInvoked = false;
        if (is_array($redirectOptions)) {
            $redirectOptions['on_redirect'] = static function () use (&$callbackInvoked): void {
                $callbackInvoked = true;
            };
        }
        $options = [
            'allow_redirects' => $redirectOptions,
            'headers' => [
                'Authorization' => 'Bearer test-token',
                'Proxy-Authorization' => 'Basic test-proxy-token',
                'Cookie' => 'session=test-session',
                'X-Api-Key' => 'test-api-key',
            ],
            'body' => '{"secret":"test-payload"}',
        ];

        $this->expectException(BadResponseException::class);
        try {
            if ($async) {
                $client->requestAsync('POST', $uri, $options)->wait();
            } else {
                $client->post($uri, $options);
            }
        } finally {
            $this->assertCount(1, $history);
            $this->assertSame($uri, (string) $history[0]['request']->getUri());
            $this->assertCount(1, $mockHandler);
            $this->assertFalse($callbackInvoked);
        }
    }

    public static function insecureRedirects(): array
    {
        return [
            '301 default options' => [301, 'https://example.com/start', 'http://example.com/end', true, false],
            '302 same effective port' => [302, 'https://example.com:80/start', 'http://example.com/end', true, false],
            '303 cross host' => [303, 'https://example.com/start', 'http://other.example/end', true, false],
            '307 explicit protocols' => [307, 'https://example.com/start', 'http://example.com/end', ['protocols' => ['http', 'https']], false],
            '308 async' => [308, 'https://example.com/start', 'http://example.com/end', true, true],
        ];
    }

    public function testDefaultStackRejectsDowngradeAfterHttpsRedirect(): void
    {
        $history = [];
        $mockHandler = new MockHandler([
            new Response(302, ['Location' => 'https://example.com/secure']),
            new Response(302, ['Location' => 'http://example.com/end']),
            new Response(200),
        ]);
        $stack = KiotaClientFactory::getDefaultHandlerStack();
        $stack->setHandler($mockHandler);
        $stack->push(Middleware::history($history));
        $client = KiotaClientFactory::createWithMiddleware($stack);

        $this->expectException(BadResponseException::class);
        try {
            $client->get('https://example.com/start');
        } finally {
            $this->assertCount(2, $history);
            $this->assertSame('https://example.com/secure', (string) $history[1]['request']->getUri());
            $this->assertCount(1, $mockHandler);
        }
    }

    /**
     * @dataProvider allowedRedirects
     */
    public function testDefaultStackPreservesAllowedRedirects(
        string $uri,
        string $location,
        string $redirectUri
    ): void {
        $history = [];
        $callbacks = [];
        $mockHandler = new MockHandler([
            new Response(302, ['Location' => $location]),
            new Response(200),
        ]);
        $stack = KiotaClientFactory::getDefaultHandlerStack();
        $stack->setHandler($mockHandler);
        $stack->push(Middleware::history($history));
        $client = KiotaClientFactory::createWithMiddleware($stack);

        $response = $client->get($uri, [
            'allow_redirects' => [
                'track_redirects' => true,
                'on_redirect' => static function (
                    RequestInterface $request,
                    ResponseInterface $response,
                    UriInterface $uri
                ) use (&$callbacks): void {
                    $callbacks[] = [(string) $request->getUri(), $response->getStatusCode(), (string) $uri];
                },
            ],
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertCount(2, $history);
        $this->assertSame($redirectUri, (string) $history[1]['request']->getUri());
        $this->assertSame([[$uri, 302, $redirectUri]], $callbacks);
        $this->assertSame($redirectUri, $response->getHeaderLine('X-Guzzle-Redirect-History'));
    }

    public static function allowedRedirects(): array
    {
        return [
            'https' => ['https://example.com/start', 'https://example.com/end', 'https://example.com/end'],
            'relative' => ['https://example.com/start', '/end', 'https://example.com/end'],
            'http' => ['http://example.com/start', 'http://example.com/end', 'http://example.com/end'],
        ];
    }

    public function testDefaultStackScrubsSensitiveHeadersOnCrossOriginRedirect(): void
    {
        $history = [];
        $headers = [
            'Authorization' => 'Bearer test-token',
            'Cookie' => 'session=test-session',
            'Proxy-Authorization' => 'Basic test-proxy-token',
            'X-API-Key' => 'test-api-key',
            'Ocp-Apim-Subscription-Key' => 'test-subscription-key',
        ];
        $mockHandler = new MockHandler([
            new Response(302, ['Location' => 'https://untrusted.invalid/resource']),
            new Response(200),
        ]);
        $stack = KiotaClientFactory::getDefaultHandlerStack();
        $stack->setHandler($mockHandler);
        $stack->push(Middleware::history($history));
        $client = KiotaClientFactory::createWithMiddleware($stack);

        $response = $client->get('https://graph.microsoft.com/v1.0/me', [
            'proxy' => '',
            'headers' => $headers + ['Accept' => 'application/json'],
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertCount(2, $history);
        foreach ($headers as $name => $value) {
            $this->assertSame($value, $history[0]['request']->getHeaderLine($name));
            $this->assertFalse($history[1]['request']->hasHeader($name));
        }
        $this->assertSame('application/json', $history[1]['request']->getHeaderLine('Accept'));
    }

    /**
     * @dataProvider disabledRedirects
     */
    public function testDefaultStackPreservesDisabledRedirects($redirectOptions): void
    {
        $mockHandler = new MockHandler([
            new Response(302, ['Location' => 'http://example.com/end']),
            new Response(200),
        ]);
        $stack = KiotaClientFactory::getDefaultHandlerStack();
        $stack->setHandler($mockHandler);
        $client = KiotaClientFactory::createWithMiddleware($stack);

        $response = $client->get('https://example.com/start', ['allow_redirects' => $redirectOptions]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertCount(1, $mockHandler);
    }

    public static function disabledRedirects(): array
    {
        return [
            'disabled' => [false],
            'empty options' => [[]],
            'zero max redirects' => [['max' => 0]],
        ];
    }

    public function testDefaultHandlerStackIncludesUrlReplaceHandler(): void
    {
        $uri = 'https://graph.microsoft.com/users/test-user-id/messages';
        $replacedUri = 'https://graph.microsoft.com/me/messages';
        $mockHandler = new MockHandler([
            function (RequestInterface $request) use ($replacedUri) {
                $this->assertSame($replacedUri, (string) $request->getUri());
                return new Response(200);
            },
            function (RequestInterface $request) use ($uri) {
                $this->assertSame($uri, (string) $request->getUri());
                return new Response(200);
            }
        ]);
        $middlewareStack = KiotaClientFactory::getDefaultHandlerStack();
        $middlewareStack->setHandler($mockHandler);
        $client = KiotaClientFactory::createWithMiddleware($middlewareStack);

        // First request with UrlReplaceOption enabled replaces URL segment
        $response1 = $client->get($uri, [
            UrlReplaceOption::class => new UrlReplaceOption(true, ['/users/test-user-id' => '/me'])
        ]);
        $this->assertSame(200, $response1->getStatusCode());

        // Subsequent request without UrlReplaceOption retains original URL without leaking options
        $response2 = $client->get($uri);
        $this->assertSame(200, $response2->getStatusCode());
        $this->assertCount(0, $mockHandler);
    }

    public function testDefaultStackPreparesOnlyTheInitialRequest(): void
    {
        $uri = 'https://graph.microsoft.com/users?%24top=5';
        $redirectUri = 'https://graph.microsoft.com/users?%24top=10';
        $mockHandler = new MockHandler([
            new Response(302, ['Location' => $redirectUri]),
            new Response(200),
        ]);
        $afterUrlReplacement = [];
        $atTransport = [];
        $middlewareStack = KiotaClientFactory::getDefaultHandlerStack();
        $middlewareStack->setHandler($mockHandler);
        $middlewareStack->after(UrlReplaceHandler::HANDLER_NAME, Middleware::history($afterUrlReplacement));
        $middlewareStack->push(Middleware::history($atTransport));
        $client = KiotaClientFactory::createWithMiddleware($middlewareStack);

        $response = $client->get($uri, [
            UrlReplaceOption::class => new UrlReplaceOption(true, ['/users' => '/me']),
            UserAgentHandlerOption::class => new UserAgentHandlerOption(
                static fn(RequestInterface $request): RequestInterface =>
                    $request->withAddedHeader('User-Agent', 'test-client/1')
            ),
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertCount(1, $afterUrlReplacement);
        $this->assertSame('https://graph.microsoft.com/me?%24top=5', (string) $afterUrlReplacement[0]['request']->getUri());
        $this->assertCount(2, $atTransport);
        $this->assertSame('https://graph.microsoft.com/me?$top=5', (string) $atTransport[0]['request']->getUri());
        $this->assertSame($redirectUri, (string) $atTransport[1]['request']->getUri());
        $this->assertSame($atTransport[0]['request']->getHeader('User-Agent'), $atTransport[1]['request']->getHeader('User-Agent'));
        $this->assertContains('test-client/1', $atTransport[1]['request']->getHeader('User-Agent'));
    }

    /**
     * @dataProvider queryRedirectStatusCodes
     */
    public function testQueryRequestRedirect(int $statusCode, string $expectedMethod): void
    {
        $uri = 'https://graph.microsoft.com/users';
        $redirectUri = 'https://graph.microsoft.com/redirected-users';
        $body = '{"displayName":"Ada"}';
        $mockHandler = new MockHandler([
            function (RequestInterface $request) use ($statusCode, $uri, $redirectUri, $body) {
                $this->assertSame('QUERY', $request->getMethod());
                $this->assertSame($uri, (string) $request->getUri());
                // Consume the body to verify it is rewound before resending.
                $this->assertSame($body, $request->getBody()->getContents());
                return new Response($statusCode, ['Location' => $redirectUri]);
            },
            function (RequestInterface $request) use ($expectedMethod, $redirectUri, $body) {
                $this->assertSame($expectedMethod, $request->getMethod());
                $this->assertSame($redirectUri, (string) $request->getUri());
                $this->assertSame($expectedMethod === 'GET' ? '' : $body, $request->getBody()->getContents());
                return new Response(200);
            }
        ]);
        $middlewareStack = KiotaClientFactory::getDefaultHandlerStack();
        $middlewareStack->setHandler($mockHandler);
        $client = KiotaClientFactory::createWithMiddleware($middlewareStack);

        $response = $client->request('QUERY', $uri, ['body' => $body]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertCount(0, $mockHandler);
    }

    public static function queryRedirectStatusCodes(): array
    {
        return [
            '301 redirect' => [301, 'QUERY'],
            '302 redirect' => [302, 'QUERY'],
            '303 redirect to GET' => [303, 'GET'],
            '307 redirect' => [307, 'QUERY'],
            '308 redirect' => [308, 'QUERY']
        ];
    }

    /**
     * @dataProvider queryRetryStatusCodes
     */
    public function testQueryRequestRetry(int $statusCode): void
    {
        $uri = 'https://graph.microsoft.com/users';
        $body = '{"displayName":"Ada"}';
        $mockHandler = new MockHandler([
            function (RequestInterface $request) use ($statusCode, $uri, $body) {
                $this->assertSame('QUERY', $request->getMethod());
                $this->assertSame($uri, (string) $request->getUri());
                // Consume the body to verify it is rewound before retrying.
                $this->assertSame($body, $request->getBody()->getContents());
                return new Response($statusCode);
            },
            function (RequestInterface $request) use ($uri, $body) {
                $this->assertSame('QUERY', $request->getMethod());
                $this->assertSame($uri, (string) $request->getUri());
                $this->assertSame($body, $request->getBody()->getContents());
                $this->assertSame('1', $request->getHeaderLine('Retry-Attempt'));
                return new Response(200);
            }
        ]);
        $middlewareStack = KiotaClientFactory::getDefaultHandlerStack();
        $middlewareStack->setHandler($mockHandler);
        $client = KiotaClientFactory::createWithMiddleware($middlewareStack);

        $response = $client->request('QUERY', $uri, [
            'body' => $body,
            RetryOption::class => new RetryOption(1, 0)
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertCount(0, $mockHandler);
    }

    public static function queryRetryStatusCodes(): array
    {
        return [
            '429 retry' => [429],
            '503 retry' => [503],
            '504 retry' => [504]
        ];
    }

    public function testMiddlewareProcessing()
    {
        $guzzleVersion = ClientInterface::MAJOR_VERSION;
        $kiotaVersion = Constants::KIOTA_HTTP_CLIENT_VERSION;
        $userAgentHeaderValue = "GuzzleHttp/$guzzleVersion kiota-php/$kiotaVersion";
        $mockResponses = [
            function (RequestInterface $request) use ($userAgentHeaderValue) {
                // test parameter name decoding
                $this->assertEquals('https://graph.microsoft.com/users?$top=5', (string) $request->getUri());
                $this->assertTrue($request->hasHeader('User-Agent'));
                $this->assertEquals($userAgentHeaderValue, $request->getHeaderLine('User-Agent'));
                // trigger retry
                return new Response(429, ['Retry-After' => '1']);
            },
            function (RequestInterface $retriedRequest) use ($userAgentHeaderValue) {
                $this->assertEquals('https://graph.microsoft.com/users?$top=5', (string) $retriedRequest->getUri());
                $this->assertTrue($retriedRequest->hasHeader('User-Agent'));
                $this->assertEquals($userAgentHeaderValue, $retriedRequest->getHeaderLine('User-Agent'));
                $this->assertTrue($retriedRequest->hasHeader('Retry-Attempt'));
                $this->assertEquals('1', $retriedRequest->getHeaderLine('Retry-Attempt'));
                // trigger redirect
                return new Response(302, ['Location' => 'https://graph.microsoft.com/users?%24top=5']);
            },
            function (RequestInterface $request) use ($userAgentHeaderValue) {
                // test no parameter name decoding. Redirect happens as is
                $this->assertEquals('https://graph.microsoft.com/users?%24top=5', (string) $request->getUri());
                $this->assertTrue($request->hasHeader('User-Agent'));
                $this->assertEquals($userAgentHeaderValue, $request->getHeaderLine('User-Agent'));
                return new Response(200);
            }
        ];
        $middlewareStack = KiotaClientFactory::getDefaultHandlerStack();
        $middlewareStack->setHandler(new MockHandler($mockResponses));
        $mockClient = new Client(['handler' => $middlewareStack]);
        $mockClient->get('https://graph.microsoft.com/users?%24top=5');
    }
}
