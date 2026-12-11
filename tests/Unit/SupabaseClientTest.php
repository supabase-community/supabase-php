<?php

declare(strict_types=1);

namespace Supabase\Tests\Unit;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Supabase\Auth\AuthClient;
use Supabase\Functions\FunctionsClient;
use Supabase\Http\SupabaseHttpClient;
use Supabase\Postgrest\PostgrestClient;
use Supabase\Storage\StorageClient;
use Supabase\SupabaseClient;
use Supabase\SupabaseClientOptions;

final class SupabaseClientTest extends TestCase
{
    private ClientRecorder $http;

    private Psr17Factory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->http = new ClientRecorder;
        $this->factory = new Psr17Factory;
    }

    public function test_create_wires_options_and_http_client(): void
    {
        $client = SupabaseClient::create(
            url: 'https://project.supabase.co',
            key: 'anon-key',
            headers: ['X-Custom' => 'value'],
            schema: 'app',
            httpClient: $this->http,
        );

        self::assertSame('https://project.supabase.co', $client->options()->url);
        self::assertSame('anon-key', $client->options()->key);
        self::assertSame('app', $client->options()->schema);
        self::assertSame(['X-Custom' => 'value'], $client->options()->headers);
        self::assertInstanceOf(SupabaseHttpClient::class, $client->httpClient());
    }

    public function test_constructor_wires_services(): void
    {
        $options = new SupabaseClientOptions(
            url: 'https://project.supabase.co',
            key: 'anon-key',
            httpClient: $this->http,
            requestFactory: $this->factory,
            streamFactory: $this->factory,
        );

        $client = new SupabaseClient($options);

        self::assertSame($options, $client->options());
        self::assertInstanceOf(SupabaseHttpClient::class, $client->httpClient());
        self::assertInstanceOf(AuthClient::class, $client->auth());
        self::assertInstanceOf(PostgrestClient::class, $client->postgrest());
        self::assertInstanceOf(FunctionsClient::class, $client->functions());
        self::assertInstanceOf(StorageClient::class, $client->storage());
    }

    public function test_from_select_executes_against_rest_endpoint(): void
    {
        $client = $this->client();

        $this->http->queue(new Response(200, ['Content-Type' => 'application/json'], '[]'));

        $client->from('todos')->select()->execute();

        $request = $this->http->lastRequest();

        self::assertSame('GET', $request->getMethod());
        self::assertSame('/rest/v1/todos', $request->getUri()->getPath());
        self::assertSame('anon-key', $request->getHeaderLine('apikey'));
        self::assertSame('Bearer anon-key', $request->getHeaderLine('Authorization'));
    }

    public function test_rpc_executes_against_rest_rpc_endpoint(): void
    {
        $client = $this->client();

        $this->http->queue(new Response(200, ['Content-Type' => 'application/json'], '{}'));

        $client->rpc('my_fn', ['a' => 1])->execute();

        $request = $this->http->lastRequest();

        self::assertSame('POST', $request->getMethod());
        self::assertSame('/rest/v1/rpc/my_fn', $request->getUri()->getPath());
        self::assertSame('{"a":1}', $request->getBody()->getContents());
        self::assertSame('anon-key', $request->getHeaderLine('apikey'));
        self::assertSame('Bearer anon-key', $request->getHeaderLine('Authorization'));
    }

    public function test_functions_invoke_executes_against_functions_endpoint(): void
    {
        $client = $this->client();

        $this->http->queue(new Response(200, ['Content-Type' => 'application/json'], '{"message":"ok"}'));

        $client->functions()->invoke('hello', ['name' => 'world']);

        $request = $this->http->lastRequest();

        self::assertSame('POST', $request->getMethod());
        self::assertSame('/functions/v1/hello', $request->getUri()->getPath());
        self::assertSame('{"name":"world"}', $request->getBody()->getContents());
        self::assertSame('anon-key', $request->getHeaderLine('apikey'));
        self::assertSame('Bearer anon-key', $request->getHeaderLine('Authorization'));
    }

    public function test_token_refresh_retries_from_requests(): void
    {
        $tokens = ['stale-token', 'fresh-token'];
        $refreshes = 0;

        $tokenProvider = static function () use (&$tokens): ?string {
            return array_shift($tokens);
        };

        $tokenRefresher = static function () use (&$refreshes): void {
            $refreshes++;
        };

        $client = $this->client($tokenProvider, $tokenRefresher);

        $this->http->queue(new Response(401));
        $this->http->queue(new Response(200, ['Content-Type' => 'application/json'], '[]'));

        $client->from('todos')->select()->execute();

        self::assertSame(1, $refreshes);
        self::assertCount(2, $this->http->requests());
        self::assertSame('Bearer stale-token', $this->http->requests()[0]->getHeaderLine('Authorization'));
        self::assertSame('Bearer fresh-token', $this->http->requests()[1]->getHeaderLine('Authorization'));
    }

    public function test_storage_executes_against_storage_endpoint(): void
    {
        $client = $this->client();

        $this->http->queue(new Response(200, ['Content-Type' => 'application/json'], '[]'));

        $buckets = $client->storage()->listBuckets();

        self::assertSame([], $buckets);

        $request = $this->http->lastRequest();

        self::assertSame('GET', $request->getMethod());
        self::assertSame('/storage/v1/bucket', $request->getUri()->getPath());
        self::assertSame('anon-key', $request->getHeaderLine('apikey'));
        self::assertSame('Bearer anon-key', $request->getHeaderLine('Authorization'));
    }

    public function test_auth_session_propagates_jwt_to_postgrest_and_storage_and_refreshes_on_401(): void
    {
        $client = $this->client();

        $loginBody = json_encode([
            'access_token' => 'user-jwt-1',
            'refresh_token' => 'refresh-1',
            'token_type' => 'bearer',
            'expires_in' => 3600,
            'user' => ['id' => 'user-1', 'email' => 'ada@example.com'],
        ], JSON_THROW_ON_ERROR);

        $refreshBody = json_encode([
            'access_token' => 'user-jwt-2',
            'refresh_token' => 'refresh-2',
            'token_type' => 'bearer',
            'expires_in' => 3600,
            'user' => ['id' => 'user-1', 'email' => 'ada@example.com'],
        ], JSON_THROW_ON_ERROR);

        // 1. Auth sign-in
        $this->http->queue(new Response(200, ['Content-Type' => 'application/json'], $loginBody));
        // 2. Storage listBuckets uses user-jwt-1
        $this->http->queue(new Response(200, ['Content-Type' => 'application/json'], '[]'));
        // 3. PostgREST gets 401 -> triggers Auth refreshSession -> retries with user-jwt-2
        $this->http->queue(new Response(401, ['Content-Type' => 'application/json'], '{"message":"JWT expired"}'));
        $this->http->queue(new Response(200, ['Content-Type' => 'application/json'], $refreshBody));
        $this->http->queue(new Response(200, ['Content-Type' => 'application/json'], '[{"id":1}]'));

        $authResponse = $client->auth()->signInWithPassword([
            'email' => 'ada@example.com',
            'password' => 'secret',
        ]);
        self::assertSame('user-jwt-1', $authResponse->session?->accessToken);

        $client->storage()->listBuckets();
        $rows = $client->from('todos')->select()->execute();

        self::assertSame([['id' => 1]], $rows->data);

        $requests = $this->http->requests();
        self::assertCount(5, $requests);
        self::assertSame('/auth/v1/token', $requests[0]->getUri()->getPath());
        self::assertSame('Bearer anon-key', $requests[0]->getHeaderLine('Authorization'));
        self::assertSame('/storage/v1/bucket', $requests[1]->getUri()->getPath());
        self::assertSame('Bearer user-jwt-1', $requests[1]->getHeaderLine('Authorization'));
        self::assertSame('/rest/v1/todos', $requests[2]->getUri()->getPath());
        self::assertSame('Bearer user-jwt-1', $requests[2]->getHeaderLine('Authorization'));
        self::assertSame('/auth/v1/token', $requests[3]->getUri()->getPath());
        self::assertSame('grant_type=refresh_token', $requests[3]->getUri()->getQuery());
        self::assertSame('/rest/v1/todos', $requests[4]->getUri()->getPath());
        self::assertSame('Bearer user-jwt-2', $requests[4]->getHeaderLine('Authorization'));
    }

    public function test_token_refresh_retries_functions_invoke(): void
    {
        $tokens = ['stale-token', 'fresh-token'];
        $refreshes = 0;

        $tokenProvider = static function () use (&$tokens): ?string {
            return array_shift($tokens);
        };

        $tokenRefresher = static function () use (&$refreshes): void {
            $refreshes++;
        };

        $client = $this->client($tokenProvider, $tokenRefresher);

        $this->http->queue(new Response(401));
        $this->http->queue(new Response(200, ['Content-Type' => 'application/json'], '{"message":"ok"}'));

        $client->functions()->invoke('hello', ['name' => 'world']);

        self::assertSame(1, $refreshes);
        self::assertCount(2, $this->http->requests());
        self::assertSame('Bearer stale-token', $this->http->requests()[0]->getHeaderLine('Authorization'));
        self::assertSame('Bearer fresh-token', $this->http->requests()[1]->getHeaderLine('Authorization'));
    }

    /**
     * @param  null|\Closure(): ?string  $tokenProvider
     * @param  null|\Closure(): void  $tokenRefresher
     */
    private function client(?\Closure $tokenProvider = null, ?\Closure $tokenRefresher = null): SupabaseClient
    {
        return new SupabaseClient(
            new SupabaseClientOptions(
                url: 'https://project.supabase.co',
                key: 'anon-key',
                httpClient: $this->http,
                requestFactory: $this->factory,
                streamFactory: $this->factory,
            ),
            $tokenProvider,
            $tokenRefresher,
        );
    }
}

final class ClientRecorder implements ClientInterface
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
