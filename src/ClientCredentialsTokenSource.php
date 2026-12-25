<?php

declare(strict_types=1);

namespace Blueraiz\Integrati;

/**
 * OAuth 2.0 client credentials: the app's own token from noauth, renewed a minute before it expires.
 *
 * PHP requests are short-lived, so pass a cache to share the token between them: any PSR-16 cache
 * (Laravel's `Cache::store()` works), or any object with get($key) and set($key, $value, $ttl).
 */
final class ClientCredentialsTokenSource implements TokenSource
{
    private ?string $token = null;
    private int $renewAt = 0;
    private ?string $tokenEndpoint;
    /** @var callable(): int */
    private $clock;

    /**
     * @param array{authority?: string, tokenEndpoint?: string, clientId: string, clientSecret: string,
     *              resource?: string, scope?: string, clientAuthentication?: 'post'|'basic'} $options
     * @param ?callable(): int $clock Unix seconds, for tests.
     */
    public function __construct(
        private readonly array $options,
        private readonly Transport $transport = new CurlTransport(),
        private readonly ?object $cache = null,
        ?callable $clock = null,
    ) {
        $this->tokenEndpoint = $options['tokenEndpoint'] ?? null;
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function getToken(): string
    {
        $now = ($this->clock)();
        if ($this->token !== null && $now < $this->renewAt) {
            return $this->token;
        }

        $key = 'integrati.token.' . sha1($this->options['clientId'] . '|' . ($this->options['resource'] ?? ''));
        if ($this->cache !== null) {
            $cached = $this->cache->get($key);
            if (is_array($cached) && isset($cached['token'], $cached['renewAt']) && $now < $cached['renewAt']) {
                [$this->token, $this->renewAt] = [$cached['token'], $cached['renewAt']];
                return $this->token;
            }
        }

        $form = ['grant_type' => 'client_credentials'];
        if (!empty($this->options['resource'])) {
            $form['resource'] = $this->options['resource'];
        }
        if (!empty($this->options['scope'])) {
            $form['scope'] = $this->options['scope'];
        }
        $headers = ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'];
        if (($this->options['clientAuthentication'] ?? 'post') === 'basic') {
            $headers['Authorization'] = 'Basic ' . base64_encode(rawurlencode($this->options['clientId']) . ':' . rawurlencode($this->options['clientSecret']));
        } else {
            $form['client_id'] = $this->options['clientId'];
            $form['client_secret'] = $this->options['clientSecret'];
        }

        $response = $this->transport->send('POST', $this->tokenEndpoint(), $headers, http_build_query($form), 30);
        if ($response['status'] < 200 || $response['status'] >= 300) {
            throw new IntegratiException($response['status'], 'Token request failed', substr($response['body'], 0, 500));
        }
        $json = json_decode($response['body'], true);
        if (!is_array($json) || empty($json['access_token'])) {
            throw new IntegratiException($response['status'], 'Token request failed', 'No access_token in the response.');
        }

        $lifetime = (int) ($json['expires_in'] ?? 300);
        $this->token = (string) $json['access_token'];
        $this->renewAt = $now + ($lifetime > 120 ? $lifetime - 60 : intdiv($lifetime, 2));
        $this->cache?->set($key, ['token' => $this->token, 'renewAt' => $this->renewAt], max(1, $this->renewAt - $now));
        return $this->token;
    }

    public function invalidate(): void
    {
        $this->token = null;
        $this->renewAt = 0;
        $this->cache?->set('integrati.token.' . sha1($this->options['clientId'] . '|' . ($this->options['resource'] ?? '')), null, 1);
    }

    private function tokenEndpoint(): string
    {
        if ($this->tokenEndpoint !== null) {
            return $this->tokenEndpoint;
        }
        if (empty($this->options['authority'])) {
            throw new \InvalidArgumentException('Set authority (the OIDC issuer) or tokenEndpoint.');
        }
        $url = rtrim($this->options['authority'], '/') . '/.well-known/openid-configuration';
        $response = $this->transport->send('GET', $url, ['Accept' => 'application/json'], null, 30);
        $json = json_decode($response['body'], true);
        if ($response['status'] !== 200 || !is_array($json) || empty($json['token_endpoint'])) {
            throw new IntegratiException($response['status'], 'OIDC discovery failed', substr($response['body'], 0, 500));
        }
        return $this->tokenEndpoint = (string) $json['token_endpoint'];
    }
}
