<?php

declare(strict_types=1);

namespace Supabase\Http;

use Http\Discovery\Psr17FactoryDiscovery;
use Http\Discovery\Psr18ClientDiscovery;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Message\UriInterface;
use Supabase\Exception\TransportException;
use Supabase\SupabaseClientOptions;

final class SupabaseHttpClient implements ClientInterface
{
    private readonly ClientInterface $http;

    private readonly UriFactoryInterface $uriFactory;

    private readonly StreamFactoryInterface $streamFactory;

    /**
     * @param  null|\Closure(): ?string  $tokenProvider  Returns the current access token, if any
     * @param  null|\Closure(): void  $tokenRefresher  Refreshes an expired access token on 401
     */
    public function __construct(
        private readonly SupabaseClientOptions $options,
        private readonly ?\Closure $tokenProvider = null,
        private readonly ?\Closure $tokenRefresher = null,
    ) {
        $this->http = $options->httpClient ?? Psr18ClientDiscovery::find();
        $this->uriFactory = Psr17FactoryDiscovery::findUriFactory();
        $this->streamFactory = $options->streamFactory ?? Psr17FactoryDiscovery::findStreamFactory();
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $usedDefaultAuth = ! $request->hasHeader('Authorization');

        $response = $this->sendWithRedirects($this->prepareRequest($request));

        if ($response->getStatusCode() !== 401 || $this->tokenRefresher === null || ! $usedDefaultAuth) {
            return $response;
        }

        ($this->tokenRefresher)();

        $body = $request->getBody();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        return $this->sendWithRedirects($this->prepareRequest($request));
    }

    private function prepareRequest(RequestInterface $request): RequestInterface
    {
        if (! $request->hasHeader('apikey')) {
            $request = $request->withHeader('apikey', $this->options->key);
        }

        foreach ($this->options->headers as $name => $value) {
            if (! $request->hasHeader($name)) {
                $request = $request->withHeader($name, $value);
            }
        }

        if (! $request->hasHeader('Authorization')) {
            $token = $this->currentToken();

            $request = $request->withHeader('Authorization', 'Bearer '.($token ?? $this->options->key));
        }

        return $request;
    }

    private function currentToken(): ?string
    {
        if ($this->tokenProvider === null) {
            return null;
        }

        $token = ($this->tokenProvider)();

        return is_string($token) ? $token : null;
    }

    private function sendWithRedirects(RequestInterface $request): ResponseInterface
    {
        $redirects = 0;

        while (true) {
            try {
                $response = $this->http->sendRequest($request);
            } catch (ClientExceptionInterface $exception) {
                throw new TransportException($exception->getMessage(), (int) $exception->getCode(), $exception);
            }

            $status = $response->getStatusCode();

            if (! in_array($status, [301, 302, 303, 307, 308], true) || ! $response->hasHeader('Location')) {
                return $response;
            }

            if ($redirects >= $this->options->maxRedirects) {
                throw new TransportException('Maximum redirect limit exceeded');
            }

            $redirects++;

            $request = $this->redirectRequest($request, $response, $status);
        }
    }

    private function redirectRequest(RequestInterface $request, ResponseInterface $response, int $status): RequestInterface
    {
        $location = $this->resolveUri($request->getUri(), $response->getHeaderLine('Location'));

        $redirect = $request->withUri($location);

        if (! $this->isSameOrigin($request->getUri(), $location)) {
            $redirect = $redirect->withoutHeader('apikey')->withoutHeader('Authorization');
        }

        $method = strtoupper($request->getMethod());

        if ($status === 303 || (($status === 301 || $status === 302) && $method === 'POST')) {
            return $redirect
                ->withMethod('GET')
                ->withBody($this->streamFactory->createStream(''))
                ->withoutHeader('Content-Type')
                ->withoutHeader('Content-Length');
        }

        $body = $request->getBody();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        return $redirect->withBody($body);
    }

    private function resolveUri(UriInterface $base, string $location): UriInterface
    {
        $parts = parse_url($location);

        if ($parts === false) {
            throw new TransportException('Invalid redirect location');
        }

        if (isset($parts['scheme'])) {
            return $this->uriFactory->createUri($location);
        }

        if (isset($parts['host'])) {
            return $this->uriFactory->createUri($base->getScheme().':'.$location);
        }

        $path = isset($parts['path']) ? (string) $parts['path'] : '';
        $query = isset($parts['query']) ? (string) $parts['query'] : '';
        $fragment = isset($parts['fragment']) ? (string) $parts['fragment'] : '';

        if ($path === '') {
            return $base->withQuery($query)->withFragment($fragment);
        }

        if (! str_starts_with($path, '/')) {
            $basePath = $base->getPath();
            $lastSlash = strrpos($basePath, '/');
            $directory = $lastSlash === false ? '/' : substr($basePath, 0, $lastSlash + 1);
            $path = $directory.$path;
        }

        return $base
            ->withPath($this->normalizePath($path))
            ->withQuery($query)
            ->withFragment($fragment);
    }

    private function normalizePath(string $path): string
    {
        $isAbsolute = str_starts_with($path, '/');
        $segments = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '.') {
                continue;
            }

            if ($segment === '..') {
                array_pop($segments);

                continue;
            }

            $segments[] = $segment;
        }

        $normalized = implode('/', $segments);

        if ($isAbsolute && ! str_starts_with($normalized, '/')) {
            $normalized = '/'.$normalized;
        }

        return $normalized;
    }

    private function isSameOrigin(UriInterface $left, UriInterface $right): bool
    {
        return strtolower($left->getScheme()) === strtolower($right->getScheme())
            && strtolower($left->getHost()) === strtolower($right->getHost())
            && $this->normalizedPort($left) === $this->normalizedPort($right);
    }

    private function normalizedPort(UriInterface $uri): ?int
    {
        if ($uri->getPort() !== null) {
            return $uri->getPort();
        }

        return match (strtolower($uri->getScheme())) {
            'http' => 80,
            'https' => 443,
            default => null,
        };
    }
}
