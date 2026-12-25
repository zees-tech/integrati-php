<?php

declare(strict_types=1);

namespace Blueraiz\Integrati;

/** Sends one HTTP request. Replace it in tests, or to route through another HTTP client. */
interface Transport
{
    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     * @throws IntegratiException with status 0 when the request could not be sent at all
     */
    public function send(string $method, string $url, array $headers, ?string $body, int $timeoutSeconds): array;
}
