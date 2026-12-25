<?php

declare(strict_types=1);

namespace Blueraiz\Integrati;

/**
 * Verifies webhook deliveries from Integrati, signed per the Standard Webhooks spec:
 * webhook-signature = "v1," . base64(HMAC-SHA256(key, "{webhook-id}.{webhook-timestamp}.{body}")),
 * keyed with the base64-decoded part of the subscription's "whsec_..." secret.
 */
final class Webhook
{
    /**
     * Checks the delivery and returns its CloudEvent as an array. Pass the raw body exactly as
     * received (e.g. `$request->getContent()` in Laravel) and the request headers.
     *
     * @param array<string, string|list<string>> $headers
     * @return array<string, mixed>
     * @throws VerificationException
     */
    public static function verify(string $secret, array $headers, string $body, ?int $now = null, int $toleranceSeconds = 300): array
    {
        $id = self::header($headers, 'webhook-id');
        $timestamp = self::header($headers, 'webhook-timestamp');
        $signatures = self::header($headers, 'webhook-signature');
        if ($id === null || $timestamp === null || $signatures === null) {
            throw new VerificationException('Missing webhook-id, webhook-timestamp or webhook-signature header.');
        }
        if (!ctype_digit($timestamp)) {
            throw new VerificationException('webhook-timestamp is not a number.');
        }
        if (abs(($now ?? time()) - (int) $timestamp) > $toleranceSeconds) {
            throw new VerificationException('webhook-timestamp is too far from now.');
        }

        $expected = self::sign($secret, $id, (int) $timestamp, $body);
        foreach (explode(' ', $signatures) as $candidate) {
            if ($candidate !== '' && hash_equals($expected, $candidate)) {
                $event = json_decode($body, true);
                if (!is_array($event)) {
                    throw new VerificationException('The body is not a JSON object.');
                }
                return $event;
            }
        }
        throw new VerificationException('No valid signature.');
    }

    /** The signature Integrati sends for a delivery. */
    public static function sign(string $secret, string $webhookId, int $timestamp, string $body): string
    {
        $key = base64_decode(str_starts_with($secret, 'whsec_') ? substr($secret, 6) : $secret, true);
        if ($key === false) {
            throw new \InvalidArgumentException('The secret is not a whsec_ secret.');
        }
        return 'v1,' . base64_encode(hash_hmac('sha256', "{$webhookId}.{$timestamp}.{$body}", $key, true));
    }

    /** @param array<string, string|list<string>> $headers */
    private static function header(array $headers, string $name): ?string
    {
        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) === $name) {
                $value = is_array($value) ? ($value[0] ?? null) : $value;
                return $value === null || $value === '' ? null : (string) $value;
            }
        }
        return null;
    }
}
