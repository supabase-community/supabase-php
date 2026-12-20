<?php

declare(strict_types=1);

namespace Supabase\Tests\Unit;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Supabase\Exception\TransportException;
use Supabase\Http\SupabaseHttpClient;
use Supabase\SupabaseClientOptions;

final class SupabaseHttpClientTest extends TestCase
{
    private RecordingHttpClient $http;

    private Psr17Factory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->http = new RecordingHttpClient;
        $this->factory = new Psr17Factory;
    }

    public function test_injects_api_key_default_headers_and_bearer_token(): void
    {
        $client = $this->client(
            token: 'user-token',
            headers: ['X-Custom' => 'yes', 'apikey' => 'ignored-default'],
        );

        $this->http->queue(new Response(200));

        $client->sendRequest(new Request('GET', 'https://project.supabase.co/rest/v1/todos'));

        $request = $this->http->lastRequest();

        self::assertSame('anon-key', $request->getHeaderLine('apikey'));
        self::assertSame('yes', $request->getHeaderLine('X-Custom'));
        self::assertSame('Bearer user-token', $request->getHeaderLine('Authorization'));
    }

    public function test_falls_back_to_api_key_when_token_provider_returns_null(): void
    {
        $client = $this->client();

        $this->http->queue(new Response(200));

        $client->sendRequest(new Request('GET', 'https://project.supabase.co/rest/v1/todos'));

        self::assertSame('Bearer anon-key', $this->http->lastRequest()->getHeaderLine('Authorization'));
    }

    public function test_preserves_explicit_authorization_header(): void
    {
        $client = $this->client(token: 'user-token');

        $this->http->queue(new Response(200));

        $client->sendRequest(new Request('GET', 'https://project.supabase.co/rest/v1/todos', [
            'Authorization' => 'Bearer explicit-token',
        ]));

        self::assertSame('Bearer explicit-token', $this->http->lastRequest()->getHeaderLine('Authorization'));
    }

    public function test_refreshes_token_once_and_rewinds_body_before_retrying(): void
    {
        $tokens = ['stale-token', 'fresh-token'];
        $refreshes = 0;

        $tokenProvider = static function () use (&$tokens): ?string {
            return array_shift($tokens);
        };

        $tokenRefresher = static function () use (&$refreshes): void {
            $refreshes++;
        };

        $client = $this->client(tokenProvider: $tokenProvider, tokenRefresher: $tokenRefresher);

        $this->http->queue(new Response(401));
        $this->http->queue(new Response(200));

        $body = $this->factory->createStream('payload');
        $body->getContents();

        $response = $client->sendRequest(new Request(
            'POST',
            'https://project.supabase.co/rest/v1/todos',
            ['Content-Type' => 'application/json'],
            $body,
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, $refreshes);
        self::assertCount(2, $this->http->requests());
        self::assertSame('Bearer stale-token', $this->http->requests()[0]->getHeaderLine('Authorization'));
        self::assertSame('Bearer fresh-token', $this->http->requests()[1]->getHeaderLine('Authorization'));
        self::assertSame('payload', $this->http->requests()[1]->getBody()->getContents());
    }

    public function test_does_not_refresh_token_when_authorization_header_is_explicit(): void
    {
        $refreshes = 0;

        $tokenRefresher = static function () use (&$refreshes): void {
            $refreshes++;
        };

        $client = $this->client(token: 'user-token', tokenRefresher: $tokenRefresher);

        $this->http->queue(new Response(401));

        $response = $client->sendRequest(new Request('GET', 'https://project.supabase.co/rest/v1/todos', [
            'Authorization' => 'Bearer explicit-token',
        ]));

        self::assertSame(401, $response->getStatusCode());
        self::assertSame(0, $refreshes);
        self::assertCount(1, $this->http->requests());
    }

    public function test_same_origin_redirect_preserves_credentials(): void
    {
        $client = $this->client(token: 'user-token');

        $this->http->queue(new Response(302, ['Location' => '/rest/v1/other']));
        $this->http->queue(new Response(200));

        $client->sendRequest(new Request('GET', 'https://project.supabase.co/rest/v1/todos'));

        $redirect = $this->http->requests()[1];

        self::assertSame('https://project.supabase.co/rest/v1/other', (string) $redirect->getUri());
        self::assertSame('anon-key', $redirect->getHeaderLine('apikey'));
        self::assertSame('Bearer user-token', $redirect->getHeaderLine('Authorization'));
    }

    public function test_same_origin_redirect_resolves_relative_location(): void
    {
        $client = $this->client();

        $this->http->queue(new Response(307, ['Location' => 'other?page=2']));
        $this->http->queue(new Response(200));

        $client->sendRequest(new Request('GET', 'https://project.supabase.co/rest/v1/todos'));

        self::assertSame(
            'https://project.supabase.co/rest/v1/other?page=2',
            (string) $this->http->requests()[1]->getUri(),
        );
    }

    public function test_cross_origin_redirect_to_different_host_strips_credentials(): void
    {
        $client = $this->client(token: 'user-token');

        $this->http->queue(new Response(302, ['Location' => 'https://evil.example.com/rest/v1/todos']));
        $this->http->queue(new Response(200));

        $client->sendRequest(new Request('GET', 'https://project.supabase.co/rest/v1/todos'));

        $redirect = $this->http->requests()[1];

        self::assertSame('', $redirect->getHeaderLine('apikey'));
        self::assertSame('', $redirect->getHeaderLine('Authorization'));
    }

    public function test_cross_origin_redirect_to_different_scheme_strips_credentials(): void
    {
        $client = $this->client(token: 'user-token');

        $this->http->queue(new Response(302, ['Location' => 'http://project.supabase.co/rest/v1/todos']));
        $this->http->queue(new Response(200));

        $client->sendRequest(new Request('GET', 'https://project.supabase.co/rest/v1/todos'));

        $redirect = $this->http->requests()[1];

        self::assertSame('', $redirect->getHeaderLine('apikey'));
        self::assertSame('', $redirect->getHeaderLine('Authorization'));
    }

    public function test_cross_origin_redirect_to_different_port_strips_credentials(): void
    {
        $client = $this->client(token: 'user-token');

        $this->http->queue(new Response(302, ['Location' => 'https://project.supabase.co:9443/rest/v1/todos']));
        $this->http->queue(new Response(200));

        $client->sendRequest(new Request('GET', 'https://project.supabase.co:8443/rest/v1/todos'));

        $redirect = $this->http->requests()[1];

        self::assertSame('', $redirect->getHeaderLine('apikey'));
        self::assertSame('', $redirect->getHeaderLine('Authorization'));
    }

    public function test_see_other_redirect_switches_post_to_get_with_empty_body(): void
    {
        $client = $this->client();

        $this->http->queue(new Response(303, ['Location' => '/rest/v1/other']));
        $this->http->queue(new Response(200));

        $client->sendRequest(new Request(
            'POST',
            'https://project.supabase.co/rest/v1/todos',
            ['Content-Type' => 'application/json', 'Content-Length' => '7'],
            $this->factory->createStream('payload'),
        ));

        $redirect = $this->http->requests()[1];

        self::assertSame('GET', $redirect->getMethod());
        self::assertSame('', $redirect->getBody()->getContents());
        self::assertFalse($redirect->hasHeader('Content-Type'));
        self::assertFalse($redirect->hasHeader('Content-Length'));
    }

    public function test_temporary_redirect_preserves_post_method_and_body(): void
    {
        $client = $this->client();

        $this->http->queue(new Response(307, ['Location' => '/rest/v1/other']));
        $this->http->queue(new Response(200));

        $body = $this->factory->createStream('payload');
        $body->getContents();

        $client->sendRequest(new Request(
            'POST',
            'https://project.supabase.co/rest/v1/todos',
            ['Content-Type' => 'application/json'],
            $body,
        ));

        $redirect = $this->http->requests()[1];

        self::assertSame('POST', $redirect->getMethod());
        self::assertSame('application/json', $redirect->getHeaderLine('Content-Type'));
        self::assertSame('payload', $redirect->getBody()->getContents());
    }

    public function test_throws_when_maximum_redirects_are_exceeded(): void
    {
        $client = $this->client(maxRedirects: 1);

        $this->http->queue(new Response(302, ['Location' => '/one']));
        $this->http->queue(new Response(302, ['Location' => '/two']));
        $this->http->queue(new Response(200));

        try {
            $client->sendRequest(new Request('GET', 'https://project.supabase.co/start'));
            self::fail('Expected a TransportException to be thrown.');
        } catch (TransportException $exception) {
            self::assertSame('Maximum redirect limit exceeded', $exception->getMessage());
        }

        self::assertCount(2, $this->http->requests());
    }

    public function test_wraps_underlying_client_exceptions_in_transport_exception(): void
    {
        $client = $this->client();

        $this->http->queue(new FakeClientException('connection failed', 503));

        try {
            $client->sendRequest(new Request('GET', 'https://project.supabase.co/rest/v1/todos'));
            self::fail('Expected a TransportException to be thrown.');
        } catch (TransportException $exception) {
            self::assertSame('connection failed', $exception->getMessage());
            self::assertSame(503, $exception->getCode());
            self::assertInstanceOf(FakeClientException::class, $exception->getPrevious());
        }
    }

    /**
     * @param  array<string, string>  $headers
     * @param  null|\Closure(): ?string  $tokenProvider
     * @param  null|\Closure(): void  $tokenRefresher
     */
    private function client(
        ?string $token = null,
        ?\Closure $tokenProvider = null,
        ?\Closure $tokenRefresher = null,
        array $headers = [],
        int $maxRedirects = 5,
    ): SupabaseHttpClient {
        $options = new SupabaseClientOptions(
            url: 'https://project.supabase.co',
            key: 'anon-key',
            httpClient: $this->http,
            requestFactory: $this->factory,
            streamFactory: $this->factory,
            headers: $headers,
            maxRedirects: $maxRedirects,
        );

        if ($tokenProvider === null && $token !== null) {
            $tokenProvider = static fn (): string => $token;
        }

        return new SupabaseHttpClient($options, $tokenProvider, $tokenRefresher);
    }
}

final class RecordingHttpClient implements ClientInterface
{
    /** @var list<RequestInterface> */
    private array $requests = [];

    /** @var list<ResponseInterface|\Throwable> */
    private array $queue = [];

    public function queue(ResponseInterface|\Throwable $item): void
    {
        $this->queue[] = $item;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;

        $next = array_shift($this->queue);

        if ($next === null) {
            return new Response(200);
        }

        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }

    /**
     * @return list<RequestInterface>
     */
    public function requests(): array
    {
        return $this->requests;
    }

    public function lastRequest(): RequestInterface
    {
        $request = end($this->requests);

        if ($request === false) {
            throw new \RuntimeException('No request has been recorded.');
        }

        return $request;
    }
}

final class FakeClientException extends \RuntimeException implements ClientExceptionInterface {}
