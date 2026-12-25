<?php

declare(strict_types=1);

namespace Blueraiz\Integrati\Manifest;

use Blueraiz\Integrati\FileReplayGuard;
use Blueraiz\Integrati\GatewayAssertion;
use Blueraiz\Integrati\IntegratiClient;
use Blueraiz\Integrati\ReplayGuard;
use Blueraiz\Integrati\VerificationException;
use Blueraiz\Integrati\Webhook;

/**
 * An app described to Integrati from its code. PHP serves one request per process, so the app's
 * status (its secrets) is kept in a cache file and fetched again after $ttlSeconds, or when a
 * delivery arrives for a webhook with no secret yet. Send the manifest with push() at deploy time
 * (e.g. from an artisan or console command).
 */
final class IntegratiApp
{
    private ?array $status = null;
    private readonly string $cacheFile;
    private readonly ReplayGuard $replayGuard;

    /** @var array<string, array> Callers already verified in this request, by assertion. */
    private array $callers = [];

    /**
     * @param ?ReplayGuard $replayGuard Remembers gateway assertions already accepted, so each is accepted once
     *        (default: files in the temp directory, shared by this machine's PHP processes).
     */
    public function __construct(
        private readonly IntegratiClient $client,
        private readonly ManifestBuilder $manifest,
        ?string $cacheFile = null,
        private readonly int $ttlSeconds = 300,
        ?ReplayGuard $replayGuard = null,
    ) {
        $this->cacheFile = $cacheFile ?? sys_get_temp_dir() . '/integrati-' . $manifest->key . '-status.json';
        $this->replayGuard = $replayGuard ?? new FileReplayGuard(sys_get_temp_dir() . '/integrati-' . $manifest->key . '-assertions');
    }

    /** @return array<string, mixed> */
    public function manifest(): array
    {
        return $this->manifest->build();
    }

    /** Sends the manifest; once the app is approved, fetches its status too. */
    public function push(): array
    {
        $result = $this->client->pushManifest($this->manifest());
        if (($result['status'] ?? null) === 'Registered') {
            $this->refresh();
        }
        return $result;
    }

    /** What is connected for the app, with its secrets: cached, fetched again when older than the TTL. */
    public function status(): array
    {
        if ($this->status !== null) {
            return $this->status;
        }
        if (is_file($this->cacheFile) && filemtime($this->cacheFile) > time() - $this->ttlSeconds) {
            $cached = json_decode((string) file_get_contents($this->cacheFile), true);
            if (is_array($cached)) {
                return $this->status = $cached;
            }
        }
        return $this->refresh();
    }

    /** Fetches the status now and caches it (readable only by this user: it holds secrets). */
    public function refresh(): array
    {
        $this->status = $this->client->manifestStatus();
        $temporary = $this->cacheFile . '.' . bin2hex(random_bytes(4));
        file_put_contents($temporary, json_encode($this->status, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        chmod($temporary, 0600);
        rename($temporary, $this->cacheFile);
        return $this->status;
    }

    /** @return list<string> The signing secrets of the app's active webhook subscriptions to $path. */
    public function webhookSecretsFor(string $path, ?array $status = null): array
    {
        $wanted = strtolower(rtrim($path, '/'));
        $secrets = [];
        foreach (($status ?? $this->status())['subscriptions'] ?? [] as $subscription) {
            $url = $subscription['webhookUrl'] ?? null;
            if (!($subscription['isActive'] ?? false) || empty($subscription['secret']) || !$url) {
                continue;
            }
            if (strtolower(rtrim((string) parse_url($url, PHP_URL_PATH), '/')) === $wanted) {
                $secrets[] = $subscription['secret'];
            }
        }
        return $secrets;
    }

    /**
     * Verifies a delivery to $path with the app's secrets and returns its CloudEvent. Pass the raw body.
     * Throws VerificationException.
     *
     * @param array<string, string|list<string>> $headers
     */
    public function verifyDelivery(string $path, array $headers, string $body): array
    {
        $secrets = $this->webhookSecretsFor($path);
        if ($secrets === []) {
            // A subscription connected since the cache was written.
            try {
                $secrets = $this->webhookSecretsFor($path, $this->refresh());
            } catch (\Throwable) {
            }
        }
        foreach ($secrets as $secret) {
            try {
                return Webhook::verify($secret, $headers, $body);
            } catch (VerificationException) {
            }
        }
        throw new VerificationException($secrets === [] ? 'No subscription is connected to this webhook yet.' : 'No valid signature.');
    }

    /**
     * The app that called through Integrati's gateway (null without an X-Integrati-Assertion header).
     * $path is the request path; the API's base path is taken off. Throws VerificationException, also when the
     * assertion was already used (each is accepted once; asking again within this request is fine).
     *
     * @param array<string, string|list<string>> $headers
     */
    public function caller(string $method, string $path, array $headers): ?array
    {
        $assertion = null;
        foreach ($headers as $name => $value) {
            if (strtolower((string) $name) === 'x-integrati-assertion') {
                $assertion = is_array($value) ? ($value[0] ?? null) : $value;
            }
        }
        if (!$assertion) {
            return null;
        }
        if (isset($this->callers[$assertion])) {
            return $this->callers[$assertion];
        }
        $status = $this->status();
        $api = $status['api'] ?? null;
        if (!$api) {
            throw new VerificationException("The app's API isn't connected in Integrati.");
        }
        $relative = explode('?', $path, 2)[0];
        $basePath = rtrim((string) parse_url($api['baseUrl'], PHP_URL_PATH), '/');
        if ($basePath !== '' && str_starts_with($relative, $basePath)) {
            $relative = substr($relative, strlen($basePath)) ?: '/';
        }
        return $this->callers[$assertion] = GatewayAssertion::verify(
            $assertion, $api['assertionSecret'], $status['app'], $method, $relative, replayGuard: $this->replayGuard);
    }
}
