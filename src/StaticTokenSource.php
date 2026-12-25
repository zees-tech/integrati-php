<?php

declare(strict_types=1);

namespace Blueraiz\Integrati;

/** A fixed token, for tests or tokens obtained elsewhere. */
final class StaticTokenSource implements TokenSource
{
    public function __construct(private readonly string $token)
    {
    }

    public function getToken(): string
    {
        return $this->token;
    }

    public function invalidate(): void
    {
    }
}
