<?php

declare(strict_types=1);

namespace Supabase\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Supabase\Exception\InvalidOptionsException;
use Supabase\Service;
use Supabase\SupabaseClientOptions;

final class SupabaseClientOptionsTest extends TestCase
{
    public function test_accepts_valid_options(): void
    {
        $options = new SupabaseClientOptions(
            url: 'https://project.supabase.co',
            key: 'anon-key',
            headers: ['X-Custom' => 'value'],
            schema: 'app',
            serviceUrls: [Service::Rest->value => 'https://api.example.com/rest/v1'],
            maxRedirects: 2,
        );

        self::assertSame('https://project.supabase.co', $options->url);
        self::assertSame('anon-key', $options->key);
        self::assertSame(['X-Custom' => 'value'], $options->headers);
        self::assertSame('app', $options->schema);
        self::assertSame(2, $options->maxRedirects);
    }

    public function test_rejects_invalid_url(): void
    {
        $this->expectException(InvalidOptionsException::class);

        new SupabaseClientOptions(url: 'ftp://project.supabase.co', key: 'anon-key');
    }

    public function test_rejects_empty_key(): void
    {
        $this->expectException(InvalidOptionsException::class);

        new SupabaseClientOptions(url: 'https://project.supabase.co', key: '');
    }

    public function test_rejects_negative_max_redirects(): void
    {
        $this->expectException(InvalidOptionsException::class);

        new SupabaseClientOptions(
            url: 'https://project.supabase.co',
            key: 'anon-key',
            maxRedirects: -1,
        );
    }

    public function test_rejects_invalid_service_urls(): void
    {
        $this->expectException(InvalidOptionsException::class);

        new SupabaseClientOptions(
            url: 'https://project.supabase.co',
            key: 'anon-key',
            serviceUrls: [Service::Rest->value => 'project.supabase.co/rest/v1'],
        );
    }

    public function test_builds_default_service_urls(): void
    {
        $options = new SupabaseClientOptions(
            url: 'https://project.supabase.co/',
            key: 'anon-key',
        );

        self::assertSame('https://project.supabase.co/rest/v1', $options->serviceUrl(Service::Rest));
        self::assertSame('https://project.supabase.co/functions/v1', $options->serviceUrl(Service::Functions));
        self::assertSame('https://project.supabase.co/auth/v1', $options->serviceUrl(Service::Auth));
    }

    public function test_returns_service_url_override(): void
    {
        $options = new SupabaseClientOptions(
            url: 'https://project.supabase.co',
            key: 'anon-key',
            serviceUrls: [Service::Rest->value => 'https://api.example.com/custom/rest/'],
        );

        self::assertSame('https://api.example.com/custom/rest', $options->serviceUrl(Service::Rest));
        self::assertSame('https://project.supabase.co/functions/v1', $options->serviceUrl(Service::Functions));
    }
}
