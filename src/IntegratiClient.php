<?php

declare(strict_types=1);

namespace Blueraiz\Integrati;

/**
 * Client for an app connected to Integrati. Events and replies are CloudEvent arrays (see
 * {@see CloudEvent::create()}).
 *
 * ```php
 * $integrati = new IntegratiClient('https://integrati.example.com', new ClientCredentialsTokenSource([
 *     'authority' => 'https://auth.example.com/oidc', 'clientId' => 'crm', 'clientSecret' => '...',
 *     'resource' => 'https://integrati.example.com',
 * ], cache: Cache::store()));
 * $integrati->publish(CloudEvent::create('blueraiz.crm.lead.created.v1', ['leadId' => 42]));
 * ```
 */
final class IntegratiClient
{
    private const CLOUDEVENTS_JSON = 'application/cloudevents+json';

    private readonly string $baseUrl;

    public function __construct(
        string $baseUrl,
        private readonly TokenSource $tokens,
        private readonly Transport $transport = new CurlTransport(),
        /** Seconds one request may take; long polls wait at most 30. */
        private readonly int $timeoutSeconds = 70,
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    // ---------- events ----------

    /**
     * Publishes an event to every matching subscription. Returns once Integrati's broker has it;
     * safe to retry with the same event (same id).
     *
     * @param array<string, mixed> $event
     * @return array{id: string, recordId: string, status: string, warnings?: list<string>}
     */
    public function publish(array $event): array
    {
        return $this->send('POST', '/events', $event, true);
    }

    // ---------- commands ----------

    /**
     * Sends a command to $target. Its reply comes to this app's direct subscriptions, and through getCommand().
     *
     * @param array<string, mixed> $command
     * @return array{commandId: string, id: string, status: string}
     */
    public function sendCommand(string $target, array $command, ?int $ttlSeconds = null): array
    {
        $query = $ttlSeconds === null ? '' : '?ttl=' . $ttlSeconds;
        return $this->send('POST', '/commands/' . rawurlencode($target) . $query, $command, true);
    }

    /**
     * A command this app sent or received; with $waitSeconds (up to 30), waits for a pending one to be answered.
     *
     * @return array<string, mixed> status is "Pending", "Replied" or "Expired"; reply is the reply CloudEvent or null.
     */
    public function getCommand(string $commandId, int $waitSeconds = 0): array
    {
        $query = $waitSeconds > 0 ? '?wait=' . $waitSeconds : '';
        return $this->send('GET', '/commands/' . rawurlencode($commandId) . $query);
    }

    /**
     * Sends a command and waits up to $timeoutSeconds for its reply. Returns the reply, or null if none came in time.
     *
     * @param array<string, mixed> $command
     * @return ?array<string, mixed>
     */
    public function call(string $target, array $command, int $timeoutSeconds, ?int $ttlSeconds = null): ?array
    {
        $commandId = $this->sendCommand($target, $command, $ttlSeconds)['commandId'];
        $deadline = time() + $timeoutSeconds;
        while (true) {
            $state = $this->getCommand($commandId, max(0, min(30, $deadline - time())));
            if ($state['status'] !== 'Pending' || time() >= $deadline) {
                return $state['reply'] ?? null;
            }
        }
    }

    /**
     * Answers a command addressed to this app, once. Give the command as received, or its id.
     *
     * @param array<string, mixed>|string $command
     * @param array<string, mixed> $reply
     */
    public function reply(array|string $command, array $reply): array
    {
        $commandId = is_string($command) ? $command : ($command['commandid'] ?? null);
        if (!is_string($commandId) || $commandId === '') {
            throw new \InvalidArgumentException('The event is not a command (it has no commandid).');
        }
        return $this->send('POST', '/commands/' . rawurlencode($commandId) . '/reply', $reply, true);
    }

    // ---------- inbox (pull subscriptions) ----------

    /**
     * Leases up to $max messages, waiting up to $waitSeconds (at most 30) for the first.
     *
     * @return list<array{receipt: string, attempt: int, leasedUntil: string, event: array<string, mixed>}>
     */
    public function receive(string $subscriptionId, int $max = 10, int $waitSeconds = 0, ?int $visibilitySeconds = null): array
    {
        $query = http_build_query(array_filter(['max' => $max, 'wait' => $waitSeconds, 'visibility' => $visibilitySeconds], static fn ($v) => $v !== null));
        return $this->send('POST', "/inbox/{$subscriptionId}/receive?{$query}")['messages'];
    }

    /** @param list<string> $receipts */
    public function ack(string $subscriptionId, array $receipts): int
    {
        return $this->send('POST', "/inbox/{$subscriptionId}/ack", ['receipts' => array_values($receipts)])['acknowledged'];
    }

    /**
     * Gives messages back: they come again after $retryAfterSeconds, or after Integrati's retry delay.
     *
     * @param list<string> $receipts
     */
    public function nack(string $subscriptionId, array $receipts, ?string $error = null, ?int $retryAfterSeconds = null): int
    {
        $body = ['receipts' => array_values($receipts), 'error' => $error, 'retryAfterSeconds' => $retryAfterSeconds];
        return $this->send('POST', "/inbox/{$subscriptionId}/nack", $body)['released'];
    }

    /**
     * Handles a pull subscription's messages (e.g. from an artisan command): fetches with long
     * polling, calls $handler for each, acks it when the handler returns and nacks it when it throws.
     * Runs until $shouldStop returns true (checked between batches) or $maxBatches is reached.
     * Handlers must be idempotent: a message can come more than once.
     *
     * @param callable(array<string, mixed>): void $handler
     * @param ?callable(): bool $shouldStop
     */
    public function processInbox(string $subscriptionId, callable $handler, ?callable $shouldStop = null, int $batchSize = 10,
        int $visibilitySeconds = 60, int $waitSeconds = 20, ?int $maxBatches = null): void
    {
        for ($batch = 0; ($maxBatches === null || $batch < $maxBatches) && !($shouldStop !== null && $shouldStop()); $batch++) {
            try {
                $messages = $this->receive($subscriptionId, $batchSize, $waitSeconds, $visibilitySeconds);
            } catch (IntegratiException $exception) {
                if (!$exception->isTransient()) {
                    throw $exception;
                }
                sleep(5);
                continue;
            }

            $done = [];
            foreach ($messages as $message) {
                try {
                    $handler($message['event']);
                    $done[] = $message['receipt'];
                } catch (\Throwable $exception) {
                    try {
                        $this->nack($subscriptionId, [$message['receipt']], substr(get_class($exception) . ': ' . $exception->getMessage(), 0, 500));
                    } catch (IntegratiException) {
                        // The lease runs out and Integrati hands the message out again.
                    }
                }
            }
            if ($done !== []) {
                try {
                    $this->ack($subscriptionId, $done);
                } catch (IntegratiException) {
                    // Handed out again after the lease: handlers are idempotent.
                }
            }
        }
    }

    // ---------- backfill ----------

    /**
     * How many stored events a backfill of one of this app's subscriptions would send.
     *
     * @return array{from: string, to: string, typePattern: ?string, events: int}
     */
    public function previewBackfill(string $subscriptionId, \DateTimeInterface|string $from, \DateTimeInterface|string|null $to = null, ?string $typePattern = null): array
    {
        return $this->send('POST', '/subscriptions/' . rawurlencode($subscriptionId) . '/backfills/preview', self::range($from, $to, $typePattern));
    }

    /**
     * Has the subscription's stored events from [$from, $to) sent again, marked with "backfill"
     * (see CloudEvent::isBackfill). An admin must have allowed backfill for the subscription.
     *
     * @return array<string, mixed> The job: id, status (Queued, Running, Paused, Completed, Cancelled, Failed), total, sent, ...
     */
    public function startBackfill(string $subscriptionId, \DateTimeInterface|string $from, \DateTimeInterface|string|null $to = null, ?string $typePattern = null): array
    {
        return $this->send('POST', '/subscriptions/' . rawurlencode($subscriptionId) . '/backfills', self::range($from, $to, $typePattern));
    }

    /** @return array<string, mixed> */
    public function getBackfill(string $jobId): array
    {
        return $this->send('GET', '/backfills/' . rawurlencode($jobId));
    }

    /**
     * Stops a backfill for good; events already sent are not taken back.
     *
     * @return array<string, mixed>
     */
    public function cancelBackfill(string $jobId): array
    {
        return $this->send('POST', '/backfills/' . rawurlencode($jobId) . '/cancel', []);
    }

    /** @return array{from: string, to: ?string, typePattern: ?string} */
    private static function range(\DateTimeInterface|string $from, \DateTimeInterface|string|null $to, ?string $typePattern): array
    {
        $iso = static fn ($value) => $value instanceof \DateTimeInterface ? $value->format(\DateTimeInterface::RFC3339_EXTENDED) : $value;
        return ['from' => $iso($from), 'to' => $iso($to), 'typePattern' => $typePattern];
    }

    /** This app's registration, subscriptions and grants, as Integrati sees them. */
    public function me(): array
    {
        return $this->send('GET', '/me');
    }

    // ---------- manifest ----------

    /**
     * Sends the app's manifest (see Manifest\ManifestBuilder). Unchanged manifests change nothing; the
     * result's "status" is "Pending" until an admin approves the app.
     *
     * @param array<string, mixed> $manifest
     */
    public function pushManifest(array $manifest): array
    {
        return $this->send('PUT', '/manifest', $manifest);
    }

    /** What is connected for the app, with its subscriptions' signing secrets and its API's assertion secret. */
    public function manifestStatus(): array
    {
        return $this->send('GET', '/manifest/status');
    }

    /**
     * Publishes $data as the event type marked on its class with #[IntegratiEvent]. Its public
     * properties are the event's data.
     *
     * @param array<string, mixed> $attributes Other attributes: id, subject, tenantid, correlationid, ...
     */
    public function publishEvent(object $data, array $attributes = []): array
    {
        $attribute = (new \ReflectionClass($data))->getAttributes(Manifest\IntegratiEvent::class)[0] ?? null;
        if ($attribute === null) {
            throw new \InvalidArgumentException(get_class($data) . ' has no #[IntegratiEvent] attribute: use publish().');
        }
        $payload = $data instanceof \JsonSerializable ? $data : get_object_vars($data);
        return $this->publish(CloudEvent::create($attribute->newInstance()->type, $payload, $attributes));
    }

    // ---------- plumbing ----------

    /** Sends with the current token; on 401 renews it once and tries again. */
    private function send(string $method, string $path, ?array $body = null, bool $cloudEvent = false): array
    {
        $headers = ['Accept' => 'application/json'];
        $payload = null;
        if ($body !== null) {
            $headers['Content-Type'] = $cloudEvent ? self::CLOUDEVENTS_JSON : 'application/json';
            $payload = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        }

        for ($attempt = 1; ; $attempt++) {
            $headers['Authorization'] = 'Bearer ' . $this->tokens->getToken();
            $response = $this->transport->send($method, $this->baseUrl . $path, $headers, $payload, $this->timeoutSeconds);
            if ($response['status'] === 401 && $attempt === 1) {
                $this->tokens->invalidate();
                continue;
            }
            if ($response['status'] < 200 || $response['status'] >= 300) {
                throw self::problem($response['status'], $response['body']);
            }
            return (array) json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
        }
    }

    private static function problem(int $status, string $body): IntegratiException
    {
        $problem = json_decode($body, true);
        if (!is_array($problem)) {
            return new IntegratiException($status, 'Request failed', substr($body, 0, 500));
        }
        return new IntegratiException($status, (string) ($problem['title'] ?? 'Request failed'), $problem['detail'] ?? null, (array) ($problem['errors'] ?? []));
    }
}
