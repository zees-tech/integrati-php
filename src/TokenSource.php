<?php

declare(strict_types=1);

namespace Blueraiz\Integrati;

/** Supplies the bearer token sent to Integrati. */
interface TokenSource
{
    public function getToken(): string;

    /** Drops a cached token (Integrati answered 401 with it). */
    public function invalidate(): void;
}
