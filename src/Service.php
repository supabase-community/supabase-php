<?php

declare(strict_types=1);

namespace Supabase;

enum Service: string
{
    case Auth = '/auth/v1';
    case Rest = '/rest/v1';
    case Storage = '/storage/v1';
    case Functions = '/functions/v1';
    case Realtime = '/realtime/v1';

    public function path(): string
    {
        return $this->value;
    }
}
