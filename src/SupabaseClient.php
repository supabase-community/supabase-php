<?php

declare(strict_types=1);

namespace Supabase;

use Psr\Http\Client\ClientInterface;
use Supabase\Auth\AuthClient;
use Supabase\Auth\Storage\SessionStorageInterface;
use Supabase\Functions\FunctionsClient;
use Supabase\Http\SupabaseHttpClient;
use Supabase\Postgrest\PostgrestClient;
use Supabase\Postgrest\PostgrestFilterBuilder;
use Supabase\Postgrest\PostgrestQueryBuilder;
use Supabase\Storage\StorageClient;

final class SupabaseClient
{
    private readonly SupabaseClientOptions $options;

    private readonly SupabaseHttpClient $httpClient;

    private readonly SupabaseHttpClient $authHttpClient;

    private readonly ?SessionStorageInterface $authStorage;

    private ?AuthClient $auth = null;

    private ?PostgrestClient $postgrest = null;

    private ?FunctionsClient $functions = null;

    private ?StorageClient $storage = null;

    /**
     * @param  null|\Closure(): ?string  $tokenProvider
     * @param  null|\Closure(): void  $tokenRefresher
     */
    public function __construct(
        SupabaseClientOptions $options,
        ?\Closure $tokenProvider = null,
        ?\Closure $tokenRefresher = null,
        ?SessionStorageInterface $authStorage = null,
    ) {
        $this->options = $options;
        $this->authStorage = $authStorage;
        $this->authHttpClient = new SupabaseHttpClient($options);
        $this->httpClient = new SupabaseHttpClient(
            $options,
            $tokenProvider ?? fn (): ?string => $this->auth?->getAccessToken(),
            $tokenRefresher ?? function (): void {
                $this->refreshAuthSessionIfPresent();
            },
        );
    }

    /**
     * @param  array<string, string>  $headers
     * @param  null|\Closure(): ?string  $tokenProvider
     * @param  null|\Closure(): void  $tokenRefresher
     */
    public static function create(
        string $url,
        string $key,
        array $headers = [],
        string $schema = 'public',
        ?ClientInterface $httpClient = null,
        ?\Closure $tokenProvider = null,
        ?\Closure $tokenRefresher = null,
        ?SessionStorageInterface $authStorage = null,
    ): self {
        return new self(
            new SupabaseClientOptions(
                url: $url,
                key: $key,
                httpClient: $httpClient,
                headers: $headers,
                schema: $schema,
            ),
            $tokenProvider,
            $tokenRefresher,
            $authStorage,
        );
    }

    public function auth(): AuthClient
    {
        return $this->auth ??= new AuthClient(
            url: $this->options->serviceUrl(Service::Auth),
            httpClient: $this->authHttpClient,
            requestFactory: $this->options->requestFactory,
            streamFactory: $this->options->streamFactory,
            storage: $this->authStorage,
        );
    }

    public function postgrest(): PostgrestClient
    {
        return $this->postgrest ??= new PostgrestClient(
            url: $this->options->serviceUrl(Service::Rest),
            schema: $this->options->schema,
            httpClient: $this->httpClient,
            requestFactory: $this->options->requestFactory,
            streamFactory: $this->options->streamFactory,
        );
    }

    public function functions(): FunctionsClient
    {
        return $this->functions ??= new FunctionsClient(
            url: $this->options->serviceUrl(Service::Functions),
            httpClient: $this->httpClient,
            requestFactory: $this->options->requestFactory,
            streamFactory: $this->options->streamFactory,
        );
    }

    public function storage(): StorageClient
    {
        return $this->storage ??= new StorageClient(
            url: $this->options->serviceUrl(Service::Storage),
            httpClient: $this->httpClient,
            requestFactory: $this->options->requestFactory,
            streamFactory: $this->options->streamFactory,
        );
    }

    public function from(string $relation): PostgrestQueryBuilder
    {
        return $this->postgrest()->from($relation);
    }

    public function schema(string $schema): PostgrestClient
    {
        return $this->postgrest()->schema($schema);
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  'estimated'|'exact'|'planned'|null  $count
     */
    public function rpc(
        string $fn,
        array $params = [],
        bool $head = false,
        ?string $count = null,
        bool $get = false,
    ): PostgrestFilterBuilder {
        return $this->postgrest()->rpc($fn, $params, $head, $count, $get);
    }

    public function httpClient(): SupabaseHttpClient
    {
        return $this->httpClient;
    }

    public function options(): SupabaseClientOptions
    {
        return $this->options;
    }

    private function refreshAuthSessionIfPresent(): void
    {
        if ($this->auth === null || $this->auth->getSession() === null) {
            return;
        }

        $this->auth->refreshSession();
    }
}
