<?php

declare(strict_types=1);

namespace Supabase\Exception;

final class HttpException extends SupabaseException
{
    public function __construct(
        public readonly int $status,
        public readonly string $responseBody,
        ?string $message = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message ?? "Supabase request failed with status {$status}", $status, $previous);
    }
}
