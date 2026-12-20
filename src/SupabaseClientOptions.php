<?php

declare(strict_types=1);

namespace Supabase;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Supabase\Exception\InvalidOptionsException;

final readonly class SupabaseClientOptions
{
    /**
     * @param  array<string, string>  $headers  Extra headers sent on every request
     * @param  array<string, string>  $serviceUrls  Optional per-service base URL overrides keyed by Service::value
     */
    public function __construct(
        public string $url,
        public string $key,
        public ?ClientInterface $httpClient = null,
        public ?RequestFactoryInterface $requestFactory = null,
        public ?StreamFactoryInterface $streamFactory = null,
        public array $headers = [],
        public string $schema = 'public',
        public array $serviceUrls = [],
        public int $maxRedirects = 5,
    ) {
        if (! str_starts_with($this->url, 'http://') && ! str_starts_with($this->url, 'https://')) {
            throw new InvalidOptionsException('The Supabase URL must start with http:// or https://.');
        }

        if ($this->key === '') {
            throw new InvalidOptionsException('The Supabase key must not be empty.');
        }

        if ($this->maxRedirects < 0) {
            throw new InvalidOptionsException('The maximum number of redirects must be greater than or equal to zero.');
        }

        foreach ($this->serviceUrls as $serviceUrl) {
            if (! str_starts_with($serviceUrl, 'http://') && ! str_starts_with($serviceUrl, 'https://')) {
                throw new InvalidOptionsException('Every service URL must start with http:// or https://.');
            }
        }
    }

    public function serviceUrl(Service $service): string
    {
        if (isset($this->serviceUrls[$service->value])) {
            return rtrim($this->serviceUrls[$service->value], '/');
        }

        return rtrim($this->url, '/').$service->path();
    }
}
