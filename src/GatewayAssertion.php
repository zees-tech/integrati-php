<?php

declare(strict_types=1);

namespace Blueraiz\Integrati;

/**
 * Verifies the X-Integrati-Assertion header Integrati adds to calls it forwards to your API: a JWT
 * (HS256 keyed with your API's assertion secret as UTF-8) with iss "integrati", aud = your app key,
 * sub = the calling app, htm/htu = the method and path it is valid for, and, for a call made on behalf of
 * a person, user = { sub, tenant, email }.
 */
final class GatewayAssertion
{
    public const HEADER = 'X-Integrati-Assertion';

    /**
     * The header carrying a person's access token (from the identity provider, issued to your app) on a call through
     * Integrati's gateway. Integrati checks it and tells the target who the person is; the token is never forwarded.
     */
    public const USER_TOKEN_HEADER = 'X-Integrati-User-Token';

    /**
     * Headers that make a gateway call on behalf of the person whose access token this is.
     *
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    public static function onBehalfOf(string $userAccessToken, array $headers = []): array
    {
        if ($userAccessToken === '') {
            throw new \InvalidArgumentException("onBehalfOf needs the person's access token.");
        }
        return [self::USER_TOKEN_HEADER => $userAccessToken] + $headers;
    }

    /**
     * @param ?string $method The request method, to check the assertion was issued for it.
     * @param ?string $path   The request path relative to the base URL registered with Integrati, without the query.
     * @param ?ReplayGuard $replayGuard Accepts each assertion once (by its jti), so one captured on the way can't be
     *        sent again. Pass one for every real request; IntegratiApp::caller() does.
     * @return array{appKey: string, method: string, path: string, expiresAt: int, user?: array{sub: string, tenantId: ?string, email: ?string}}
     *         `user` is set when the app called on behalf of a signed-in person, as the identity provider vouched for
     *         them: apply your own rules to that person. Without it, the call is the app's own.
     * @throws VerificationException
     */
    public static function verify(
        ?string $assertion,
        string $secret,
        string $appKey,
        ?string $method = null,
        ?string $path = null,
        ?int $now = null,
        ?ReplayGuard $replayGuard = null,
    ): array
    {
        if ($assertion === null || $assertion === '') {
            throw new VerificationException('Missing X-Integrati-Assertion header.');
        }
        $parts = explode('.', $assertion);
        if (count($parts) !== 3) {
            throw new VerificationException('The assertion is not a JWT.');
        }
        if ((self::json($parts[0])['alg'] ?? null) !== 'HS256') {
            throw new VerificationException('The assertion must be signed with HS256.');
        }
        $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], $secret, true);
        if (!hash_equals($expected, self::base64Url($parts[2]))) {
            throw new VerificationException("The assertion's signature is not valid.");
        }

        $claims = self::json($parts[1]);
        $now ??= time();
        $skew = 30;
        if (($claims['iss'] ?? null) !== 'integrati') {
            throw new VerificationException('The assertion was not issued by Integrati.');
        }
        if (!in_array($appKey, (array) ($claims['aud'] ?? []), true)) {
            throw new VerificationException("The assertion is not for '{$appKey}'.");
        }
        if (!is_int($claims['exp'] ?? null)) {
            throw new VerificationException('The assertion has no expiry.');
        }
        if ($now > $claims['exp'] + $skew) {
            throw new VerificationException('The assertion has expired.');
        }
        if (is_int($claims['nbf'] ?? null) && $now < $claims['nbf'] - $skew) {
            throw new VerificationException('The assertion is not valid yet.');
        }
        if (!is_string($claims['sub'] ?? null)) {
            throw new VerificationException('The assertion names no caller.');
        }

        $htm = (string) ($claims['htm'] ?? '');
        $htu = (string) ($claims['htu'] ?? '');
        if ($method !== null && strcasecmp($method, $htm) !== 0) {
            throw new VerificationException("The assertion is for {$htm}, not {$method}.");
        }
        if ($path !== null && $path !== $htu) {
            throw new VerificationException("The assertion is for {$htu}, not {$path}.");
        }
        if ($replayGuard !== null) {
            if (!is_string($claims['jti'] ?? null) || $claims['jti'] === '') {
                throw new VerificationException('The assertion has no id.');
            }
            if (!$replayGuard->use($claims['jti'], $claims['exp'] + $skew)) {
                throw new VerificationException('The assertion was already used.');
            }
        }
        $caller = ['appKey' => $claims['sub'], 'method' => $htm, 'path' => $htu, 'expiresAt' => $claims['exp']];
        if (is_array($claims['user'] ?? null)) {
            $person = $claims['user'];
            if (!is_string($person['sub'] ?? null) || $person['sub'] === '') {
                throw new VerificationException("The assertion's user has no sub.");
            }
            $caller['user'] = [
                'sub' => $person['sub'],
                'tenantId' => is_string($person['tenant'] ?? null) ? $person['tenant'] : null,
                'email' => is_string($person['email'] ?? null) ? $person['email'] : null,
            ];
        }
        return $caller;
    }

    /** @return array<string, mixed> */
    private static function json(string $part): array
    {
        $json = json_decode(self::base64Url($part), true);
        if (!is_array($json)) {
            throw new VerificationException('The assertion is not valid JSON.');
        }
        return $json;
    }

    private static function base64Url(string $text): string
    {
        $decoded = base64_decode(strtr($text, '-_', '+/') . str_repeat('=', (4 - strlen($text) % 4) % 4), true);
        if ($decoded === false) {
            throw new VerificationException('The assertion is not valid base64url.');
        }
        return $decoded;
    }
}
