<?php

declare(strict_types=1);

namespace Supabase\Exception;

use Psr\Http\Client\ClientExceptionInterface;

final class TransportException extends SupabaseException implements ClientExceptionInterface {}
