<?php
/**
 * Copyright (c) Microsoft Corporation.  All Rights Reserved.
 * Licensed under the MIT License.  See License in the project root
 * for license information.
 */

namespace Microsoft\Kiota\Http\Middleware;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Cookie\CookieJarInterface;
use GuzzleHttp\Cookie\SetCookie;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\RedirectMiddleware;
use Microsoft\Kiota\Http\Middleware\Options\RedirectOption;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;

/**
 * Applies Kiota's redirect options while retaining Guzzle's redirect behavior.
 */
class RedirectHandler
{
    public const HANDLER_NAME = 'kiotaRedirectHandler';

    /**
     * @var callable(RequestInterface, array<string, mixed>): PromiseInterface
     */
    private $nextHandler;

    private RedirectOption $redirectOption;

    public function __construct(callable $nextHandler, ?RedirectOption $redirectOption = null)
    {
        $this->nextHandler = $nextHandler;
        $this->redirectOption = $redirectOption ?? new RedirectOption();
    }

    /**
     * @param array<string, mixed> $options
     */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $redirectOption = $this->redirectOption;
        if (isset($options[RedirectOption::class]) && $options[RedirectOption::class] instanceof RedirectOption) {
            $redirectOption = $options[RedirectOption::class];
        }
        $allowSchemeChange = $redirectOption->getAllowRedirectOnSchemeChange();
        $scrubSensitiveHeaders = $redirectOption->getScrubSensitiveHeaders();
        $sensitiveHeaders = array_merge(
            ['Authorization', 'Cookie'],
            $scrubSensitiveHeaders === null ? $redirectOption->getAdditionalSensitiveHeaders() : []
        );
        $sensitiveHeaders = array_values(array_filter(
            $sensitiveHeaders,
            static fn(string $header): bool => strcasecmp($header, 'Proxy-Authorization') !== 0
        ));
        $nextHandler = $this->nextHandler;
        $previousUri = $request->getUri();
        $initialRequest = true;
        $stripSensitiveHeaders = false;
        $stripProxyCredentials = false;
        $previousProxy = self::getProxyIdentity($previousUri, $options);
        $removedHeaders = [];
        $modifiedHeaders = [];

        // Keep redirect state local to this invocation so concurrent requests cannot share it.
        $redirectHandler = new RedirectMiddleware(
            /**
             * @param array<string, mixed> $options
             */
            static function (RequestInterface $request, array $options) use (
                $nextHandler,
                &$previousUri,
                &$initialRequest,
                &$stripSensitiveHeaders,
                &$stripProxyCredentials,
                &$previousProxy,
                &$removedHeaders,
                &$modifiedHeaders,
                $scrubSensitiveHeaders,
                $allowSchemeChange,
                $sensitiveHeaders
            ): PromiseInterface {
                $options = self::withoutNativeRedirects($options);
                $proxy = self::getProxyIdentity($request->getUri(), $options);
                if (!$initialRequest) {
                    self::validateScheme($previousUri, $request->getUri(), $allowSchemeChange, $request);
                    foreach ($modifiedHeaders as [$header, $values]) {
                        $request = $request->withHeader($header, $values);
                    }
                    foreach ($removedHeaders as $header) {
                        $request = $request->withoutHeader($header);
                    }
                    $stripSensitiveHeaders = $stripSensitiveHeaders || self::isOriginChange($previousUri, $request->getUri());
                    $stripProxyCredentials = $stripProxyCredentials || $proxy === null || $proxy !== $previousProxy;
                    $stripProxyAuthorization = $stripProxyCredentials
                        || ($proxy !== null && !str_starts_with($proxy, 'http://') && !str_starts_with($proxy, 'https://'));
                    // Strip before the callback so it only sees credentials that can still be sent.
                    $request = self::withoutCredentialHeaders(
                        $request,
                        $stripSensitiveHeaders ? $sensitiveHeaders : [],
                        $stripProxyAuthorization
                    );
                    if ($scrubSensitiveHeaders !== null) {
                        $unscrubbedRequest = $request;
                        $request = self::scrubCustomHeaders($scrubSensitiveHeaders, $request, $previousUri);
                        foreach (array_keys($unscrubbedRequest->getHeaders()) as $header) {
                            if (!$request->hasHeader($header)) {
                                $removedHeaders[strtolower($header)] = $header;
                                unset($modifiedHeaders[strtolower($header)]);
                            }
                        }
                        foreach ($request->getHeaders() as $header => $values) {
                            // Guzzle manages destination, referrer and body-framing headers on each hop.
                            if (!in_array(strtolower($header), ['host', 'referer', 'content-length', 'transfer-encoding'], true)
                                && $values !== $unscrubbedRequest->getHeader($header)
                            ) {
                                $modifiedHeaders[strtolower($header)] = [$header, $values];
                            }
                        }
                        foreach ($removedHeaders as $header) {
                            $request = $request->withoutHeader($header);
                        }
                    }
                    // Strip again so the callback cannot restore credentials.
                    $request = self::withoutCredentialHeaders(
                        $request,
                        $stripSensitiveHeaders ? $sensitiveHeaders : [],
                        $stripProxyAuthorization
                    );
                    if ($stripSensitiveHeaders) {
                        unset($options['auth'], $options['cert'], $options['ssl_key']);
                        $options = self::withoutCurlOptions($options, [
                            'CURLOPT_HTTPAUTH',
                            'CURLOPT_USERPWD',
                            'CURLOPT_USERNAME',
                            'CURLOPT_PASSWORD',
                            'CURLOPT_XOAUTH2_BEARER',
                            'CURLOPT_COOKIE',
                            'CURLOPT_HTTPHEADER',
                            'CURLOPT_SSLCERT',
                            'CURLOPT_SSLCERT_BLOB',
                            'CURLOPT_SSLCERTPASSWD',
                            'CURLOPT_SSLKEY',
                            'CURLOPT_SSLKEY_BLOB',
                            'CURLOPT_SSLKEYPASSWD',
                            'CURLOPT_KEYPASSWD',
                            'CURLOPT_TLSAUTH_USERNAME',
                            'CURLOPT_TLSAUTH_PASSWORD',
                            'CURLOPT_LOGIN_OPTIONS',
                            'CURLOPT_SASL_AUTHZID',
                            'CURLOPT_AWS_SIGV4',
                            'CURLOPT_GSSAPI_DELEGATION',
                            // A .netrc "default" entry matches every host.
                            'CURLOPT_NETRC',
                            'CURLOPT_NETRC_FILE',
                        ]);
                        $options = self::resetNativeCookieOptions($options, ClientInterface::MAJOR_VERSION);
                        if (($options['cookies'] ?? null) instanceof CookieJarInterface) {
                            $options['cookies'] = self::withoutOutgoingCookies($options['cookies']);
                        }
                        // Guzzle 7 stream handlers send raw stream-context headers instead of request headers.
                        $streamContext = $options['stream_context'] ?? null;
                        if (is_array($streamContext)) {
                            if (is_array($streamContext['http'] ?? null)) {
                                unset($streamContext['http']['header']);
                            }
                            if (is_array($streamContext['ssl'] ?? null)) {
                                unset($streamContext['ssl']['local_cert'], $streamContext['ssl']['local_pk'], $streamContext['ssl']['passphrase']);
                            }
                            $options['stream_context'] = $streamContext;
                        }
                    }
                    if ($stripProxyCredentials) {
                        $options = self::withoutCurlOptions($options, [
                            'CURLOPT_PROXYUSERPWD',
                            'CURLOPT_PROXYUSERNAME',
                            'CURLOPT_PROXYPASSWORD',
                            'CURLOPT_PROXY_SSLCERT',
                            'CURLOPT_PROXY_SSLCERT_BLOB',
                            'CURLOPT_PROXY_SSLKEY',
                            'CURLOPT_PROXY_SSLKEY_BLOB',
                            'CURLOPT_PROXY_KEYPASSWD',
                            'CURLOPT_PROXY_TLSAUTH_USERNAME',
                            'CURLOPT_PROXY_TLSAUTH_PASSWORD',
                        ]);
                    }
                    if ($stripProxyAuthorization) {
                        $options = self::withoutCurlOptions($options, ['CURLOPT_PROXYHEADER']);
                        $curlOptions = $options['curl'] ?? null;
                        if (defined('CURLOPT_HTTPHEADER') && is_array($curlOptions)
                            && is_array($curlOptions[\CURLOPT_HTTPHEADER] ?? null)
                        ) {
                            $curlOptions[\CURLOPT_HTTPHEADER] = self::withoutProxyAuthorizationLines(
                                $curlOptions[\CURLOPT_HTTPHEADER]
                            );
                            $options['curl'] = $curlOptions;
                        }
                        $streamContext = $options['stream_context'] ?? null;
                        if (is_array($streamContext) && is_array($streamContext['http'] ?? null)) {
                            $streamHeaders = $streamContext['http']['header'] ?? null;
                            if (is_array($streamHeaders)) {
                                $streamContext['http']['header'] = self::withoutProxyAuthorizationLines($streamHeaders);
                            } elseif (is_string($streamHeaders)) {
                                $streamContext['http']['header'] = implode(
                                    "\r\n",
                                    self::withoutProxyAuthorizationLines([$streamHeaders])
                                );
                            }
                            $options['stream_context'] = $streamContext;
                        }
                    }
                }
                $initialRequest = false;
                $previousUri = $request->getUri();
                $previousProxy = $proxy;

                return $nextHandler($request, $options)->then(
                    static function (ResponseInterface $response) use ($request, $options, $allowSchemeChange): ResponseInterface {
                        $redirects = $options['allow_redirects'] ?? false;
                        $statusCode = $response->getStatusCode();
                        if (!is_array($redirects) || empty($redirects['max'])
                            || !self::isRedirectStatusCode($statusCode, ClientInterface::MAJOR_VERSION)
                            || !$response->hasHeader('Location')
                        ) {
                            return $response;
                        }
                        $location = $response->getHeaderLine('Location');
                        if (str_contains($location, '\\') || preg_match('/[\x00-\x1F\x7F]/', $location) === 1) {
                            throw new BadResponseException('Redirect Location contains a backslash or control character.', $request, $response);
                        }
                        try {
                            $uri = UriResolver::resolve($request->getUri(), new Uri($location));
                        } catch (\InvalidArgumentException $exception) {
                            throw new BadResponseException('Redirect Location is invalid.', $request, $response, $exception);
                        }
                        self::validateScheme($request->getUri(), $uri, $allowSchemeChange, $request, $response);
                        return $response;
                    }
                );
            }
        );
        return $redirectHandler($request, $options);
    }

    /**
     * Native transport redirects would bypass this middleware's validation and scrubbing.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private static function withoutNativeRedirects(array $options): array
    {
        $options = self::withoutCurlOptions($options, ['CURLOPT_FOLLOWLOCATION', 'CURLOPT_UNRESTRICTED_AUTH']);
        $streamContext = $options['stream_context'] ?? null;
        if (is_array($streamContext) && is_array($streamContext['http'] ?? null)) {
            unset($streamContext['http']['follow_location'], $streamContext['http']['max_redirects']);
            $options['stream_context'] = $streamContext;
        }
        return $options;
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string> $names
     * @return array<string, mixed>
     */
    private static function withoutCurlOptions(array $options, array $names): array
    {
        $curlOptions = $options['curl'] ?? null;
        if (!is_array($curlOptions)) {
            return $options;
        }
        foreach ($names as $name) {
            if (defined($name)) {
                unset($curlOptions[constant($name)]);
            }
        }
        $options['curl'] = $curlOptions;
        return $options;
    }

    /**
     * @param array<string> $headers
     */
    private static function withoutCredentialHeaders(
        RequestInterface $request,
        array $headers,
        bool $stripProxyAuthorization
    ): RequestInterface {
        if ($stripProxyAuthorization) {
            $headers[] = 'Proxy-Authorization';
        }
        foreach ($headers as $header) {
            $request = $request->withoutHeader($header);
        }
        return $request;
    }

    /**
     * @param array<mixed> $headers
     * @return array<mixed>
     */
    private static function withoutProxyAuthorizationLines(array $headers): array
    {
        $filtered = [];
        foreach ($headers as $header) {
            if (!is_string($header) && !$header instanceof \Stringable) {
                $filtered[] = $header;
                continue;
            }
            // A single entry can contain several CRLF-separated header lines.
            $lines = preg_split('/\r\n|\r|\n/', (string) $header) ?: [];
            $lines = array_filter(
                $lines,
                static fn(string $line): bool => preg_match('/^\s*Proxy-Authorization\s*[:;]/i', $line) !== 1
            );
            if ($lines !== []) {
                $filtered[] = implode("\r\n", $lines);
            }
        }
        return $filtered;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private static function resetNativeCookieOptions(array $options, int $guzzleMajorVersion): array
    {
        $curlOptions = $options['curl'] ?? [];
        if (!is_array($curlOptions)) {
            throw new \InvalidArgumentException('cURL options must be an array.');
        }
        foreach ([
            'CURLOPT_COOKIELIST',
            'CURLOPT_COOKIEFILE',
            'CURLOPT_COOKIEJAR',
            'CURLOPT_COOKIESESSION',
            'CURLOPT_SHARE',
        ] as $name) {
            if (defined($name)) {
                unset($curlOptions[constant($name)]);
            }
        }
        // Guzzle 8 rejects native cookie-engine options.
        if ($guzzleMajorVersion < 8 && defined('CURLOPT_COOKIELIST')) {
            if (defined('CURLOPT_SHARE')) {
                // Detach shared cookies before clearing the handle's private cookie store.
                $curlOptions[\CURLOPT_SHARE] = curl_share_init();
            }
            $curlOptions[\CURLOPT_COOKIELIST] = 'ALL';
        }
        $options['curl'] = $curlOptions;
        return $options;
    }

    /**
     * Keeps storing response cookies in the caller's jar without sending its cookies.
     */
    private static function withoutOutgoingCookies(CookieJarInterface $cookieJar): CookieJarInterface
    {
        return new class($cookieJar) implements CookieJarInterface {
            public function __construct(private CookieJarInterface $cookieJar)
            {
            }

            public function withCookieHeader(RequestInterface $request): RequestInterface
            {
                return $request;
            }

            public function extractCookies(RequestInterface $request, ResponseInterface $response): void
            {
                $this->cookieJar->extractCookies($request, $response);
            }

            public function setCookie(SetCookie $cookie): bool
            {
                return $this->cookieJar->setCookie($cookie);
            }

            public function clear(?string $domain = null, ?string $path = null, ?string $name = null): void
            {
                $this->cookieJar->clear($domain, $path, $name);
            }

            public function clearSessionCookies(): void
            {
                $this->cookieJar->clearSessionCookies();
            }

            /**
             * @return array<mixed>
             */
            public function toArray(): array
            {
                return $this->cookieJar->toArray();
            }

            public function getIterator(): \Traversable
            {
                return $this->cookieJar->getIterator();
            }

            public function count(): int
            {
                return $this->cookieJar->count();
            }
        };
    }

    private static function isRedirectStatusCode(int $statusCode, int $guzzleMajorVersion): bool
    {
        return $guzzleMajorVersion >= 8
            ? in_array($statusCode, [301, 302, 303, 307, 308], true)
            : $statusCode >= 300 && $statusCode < 400;
    }

    /**
     * @param callable(RequestInterface, UriInterface, UriInterface): RequestInterface $callback
     */
    private static function scrubCustomHeaders(
        callable $callback,
        RequestInterface $request,
        UriInterface $previousUri
    ): RequestInterface {
        $uri = $request->getUri();
        $scrubbedRequest = $callback($request, $previousUri, $uri);
        if ((string) $scrubbedRequest->getUri() !== (string) $uri) {
            throw new RequestException('The redirect header callback must not change the request URI.', $request);
        }
        return $scrubbedRequest;
    }

    private static function validateScheme(
        UriInterface $previousUri,
        UriInterface $uri,
        bool $allowSchemeChange,
        RequestInterface $request,
        ?ResponseInterface $response = null
    ): void {
        $scheme = strtolower($uri->getScheme());
        $error = null;
        if (!in_array($scheme, ['http', 'https'], true)) {
            $error = 'Redirect URI must use HTTP or HTTPS.';
        } elseif (!$allowSchemeChange && strtolower($previousUri->getScheme()) !== $scheme) {
            $error = 'Redirecting to a different URI scheme is not allowed.';
        }
        if ($error !== null) {
            if ($response !== null) {
                throw new BadResponseException($error, $request, $response);
            }
            throw new RequestException($error, $request);
        }
    }

    private static function isOriginChange(UriInterface $previousUri, UriInterface $uri): bool
    {
        return strtolower($previousUri->getScheme()) !== strtolower($uri->getScheme())
            || strtolower($previousUri->getHost()) !== strtolower($uri->getHost())
            || self::getEffectivePort($previousUri) !== self::getEffectivePort($uri);
    }

    private static function getEffectivePort(UriInterface $uri): int
    {
        return $uri->getPort() ?? (strtolower($uri->getScheme()) === 'https' ? 443 : 80);
    }

    /**
     * Conservatively mirrors libcurl's environment no_proxy matching.
     */
    private static function isHostInEnvironmentNoProxy(string $host, int $guzzleMajorVersion): bool
    {
        // Guzzle 8 always pins CURLOPT_NOPROXY.
        if ($guzzleMajorVersion >= 8) {
            return false;
        }
        $noProxy = getenv('no_proxy');
        if (!is_string($noProxy) || $noProxy === '') {
            $noProxy = getenv('NO_PROXY');
        }
        if (!is_string($noProxy) || trim($noProxy) === '') {
            return false;
        }
        $host = rtrim(strtolower(trim($host, '[]')), '.');
        $hostIsIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
        foreach (preg_split('/[\s,]+/', $noProxy) ?: [] as $entry) {
            $entry = rtrim(strtolower(trim($entry, '[]')), '.');
            if ($entry === '') {
                continue;
            }
            if ($entry === '*') {
                return true;
            }
            if (str_contains($entry, '/')) {
                if ($hostIsIp) {
                    return true;
                }
                continue;
            }
            $entry = ltrim($entry, '.');
            if ($host === $entry || str_ends_with($host, '.' . $entry)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function getProxyIdentity(UriInterface $uri, array $options): ?string
    {
        // Low-level cURL overrides can change routing independently of Guzzle's proxy option.
        $curlOptions = $options['curl'] ?? [];
        if (!is_array($curlOptions)) {
            return null;
        }
        foreach (['CURLOPT_PROXY', 'CURLOPT_NOPROXY', 'CURLOPT_PRE_PROXY'] as $name) {
            if (defined($name) && isset($curlOptions[constant($name)])) {
                return null;
            }
        }
        $streamContext = $options['stream_context'] ?? null;
        if (is_array($streamContext) && is_array($streamContext['http'] ?? null) && isset($streamContext['http']['proxy'])) {
            return null;
        }
        $proxy = $options['proxy'] ?? null;
        if (is_array($proxy)) {
            $noProxy = $proxy['no'] ?? [];
            if (is_string($noProxy)) {
                $noProxy = preg_split('/[\s,]+/', $noProxy);
            }
            if (!is_array($noProxy)) {
                return null;
            }
            foreach ($noProxy as $excluded) {
                if (!is_string($excluded)) {
                    return null;
                }
            }
            if ($noProxy !== []) {
                $uriMatcher = self::getProxyMatcher('GuzzleHttp\\ProxyOptions', 'isUriInNoProxy');
                $hostMatcher = self::getProxyMatcher('GuzzleHttp\\Utils', 'isHostInNoProxy');
                if ($uriMatcher !== null) {
                    if ($uriMatcher($uri, $noProxy)) {
                        return null;
                    }
                } elseif ($hostMatcher !== null) {
                    if ($hostMatcher($uri->getHost(), $noProxy)) {
                        return null;
                    }
                } else {
                    return null;
                }
            }
            $proxy = $proxy[strtolower($uri->getScheme())] ?? null;
        }
        if (!is_string($proxy) || $proxy === '') {
            return null;
        }
        // Guzzle 7 can leave CURLOPT_NOPROXY unset, letting libcurl bypass the proxy via the environment.
        if (self::isHostInEnvironmentNoProxy($uri->getHost(), ClientInterface::MAJOR_VERSION)) {
            return null;
        }
        try {
            $proxyUri = new Uri(str_contains($proxy, '://') ? $proxy : 'http://' . $proxy);
        } catch (\InvalidArgumentException $exception) {
            return null;
        }
        if ($proxyUri->getHost() === ''
            || !in_array(strtolower($proxyUri->getScheme()), ['http', 'https', 'socks4', 'socks4a', 'socks5', 'socks5h'], true)
        ) {
            return null;
        }
        $proxyParts = parse_url(str_contains($proxy, '://') ? $proxy : 'http://' . $proxy);
        if ($proxyParts === false) {
            return null;
        }
        $proxyScheme = strtolower($proxyUri->getScheme());
        if ($proxyScheme === 'http' && defined('CURLOPT_PROXYTYPE') && array_key_exists(\CURLOPT_PROXYTYPE, $curlOptions)) {
            $proxyType = $curlOptions[\CURLOPT_PROXYTYPE];
            if (!is_scalar($proxyType) && $proxyType !== null) {
                return null;
            }
            $nativeScheme = null;
            foreach ([
                'CURLPROXY_HTTP' => 'http',
                'CURLPROXY_HTTP_1_0' => 'http',
                'CURLPROXY_HTTPS' => 'https',
                'CURLPROXY_HTTPS2' => 'https',
                'CURLPROXY_HTTPS3' => 'https',
                'CURLPROXY_SOCKS4' => 'socks4',
                'CURLPROXY_SOCKS4A' => 'socks4a',
                'CURLPROXY_SOCKS5' => 'socks5',
                'CURLPROXY_SOCKS5_HOSTNAME' => 'socks5h',
            ] as $name => $scheme) {
                if (defined($name) && (int) $proxyType === constant($name)) {
                    $nativeScheme = $scheme;
                    break;
                }
            }
            if ($nativeScheme === null) {
                return null;
            }
            // HTTP/native SOCKS precedence differs between libcurl versions.
            if (!str_contains($proxy, '://') || str_starts_with($nativeScheme, 'socks')) {
                $proxyScheme = $nativeScheme;
            }
        }
        return $proxyScheme . '://' . strtolower($proxyUri->getHost())
            . ':' . ($proxyParts['port'] ?? 'default')
            . '/' . $proxyUri->getUserInfo();
    }

    private static function getProxyMatcher(string $className, string $method): ?callable
    {
        $matcher = [$className, $method];
        return is_callable($matcher) ? $matcher : null;
    }
}
