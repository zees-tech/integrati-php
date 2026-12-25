<?php

declare(strict_types=1);

namespace Blueraiz\Integrati\Outbox;

use Blueraiz\Integrati\IntegratiClient;
use Blueraiz\Integrati\IntegratiException;

/**
 * Transactional outbox over PDO (MySQL/MariaDB, PostgreSQL, SQLite). Add messages inside the same
 * transaction as your change; a worker (cron or artisan command) relays them to Integrati afterwards.
 * In Laravel, pass `DB::connection()->getPdo()` so the insert joins `DB::transaction(...)`.
 *
 * ```php
 * DB::transaction(function () use ($outbox, $lead) {
 *     $lead->save();
 *     $outbox->addEvent(CloudEvent::create('blueraiz.crm.lead.created.v1', ['leadId' => $lead->id]));
 * });
 * ```
 */
final class PdoOutbox
{
    public function __construct(
        private readonly \PDO $pdo,
        private readonly string $table = 'integrati_outbox',
    ) {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table)) {
            throw new \InvalidArgumentException('Invalid table name.');
        }
    }

    /** The CREATE TABLE statement for this database; run it once (or put it in a migration). */
    public function createTableSql(): string
    {
        $id = match ($this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME)) {
            'pgsql' => 'BIGSERIAL PRIMARY KEY',
            'sqlite' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
            default => 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY',
        };
        return "CREATE TABLE {$this->table} (
            id {$id},
            kind VARCHAR(16) NOT NULL,
            target VARCHAR(49) NULL,
            ttl_seconds INT NULL,
            payload TEXT NOT NULL,
            created_at BIGINT NOT NULL,
            attempts INT NOT NULL DEFAULT 0,
            next_attempt_at BIGINT NULL,
            last_error VARCHAR(1000) NULL,
            failed_at BIGINT NULL
        )";
    }

    /** @param array<string, mixed> $event Queued; published after your transaction commits. */
    public function addEvent(array $event): void
    {
        $this->insert('event', null, null, $event);
    }

    /** @param array<string, mixed> $command Queued; sent to $target after your transaction commits. */
    public function addCommand(string $target, array $command, ?int $ttlSeconds = null): void
    {
        $this->insert('command', $target, $ttlSeconds, $command);
    }

    /**
     * One pass, oldest first. A message Integrati cannot take now stops the pass (nothing overtakes
     * it) and is retried with a growing delay; one it refuses for good gets failed_at and is skipped
     * (clear failed_at to retry it). Several workers may run this: Integrati ignores an id it already has.
     *
     * @return int Messages that left the outbox (sent or failed for good).
     */
    public function relayPending(IntegratiClient $client, int $batchSize = 50, int $maxRetryDelaySeconds = 300): int
    {
        $rows = $this->pdo->query(
            "SELECT id, kind, target, ttl_seconds, payload, attempts, next_attempt_at FROM {$this->table}
             WHERE failed_at IS NULL ORDER BY id LIMIT " . max(1, $batchSize)
        )->fetchAll(\PDO::FETCH_ASSOC);

        $now = time();
        $settled = 0;
        foreach ($rows as $row) {
            if ($row['next_attempt_at'] !== null && (int) $row['next_attempt_at'] > $now) {
                break;
            }
            $event = json_decode((string) $row['payload'], true);
            try {
                if ($row['kind'] === 'command') {
                    $client->sendCommand((string) $row['target'], $event, $row['ttl_seconds'] === null ? null : (int) $row['ttl_seconds']);
                } else {
                    $client->publish($event);
                }
                $this->pdo->prepare("DELETE FROM {$this->table} WHERE id = ?")->execute([$row['id']]);
                $settled++;
            } catch (IntegratiException $exception) {
                $attempts = (int) $row['attempts'] + 1;
                $error = substr($exception->getMessage(), 0, 1000);
                if (!$exception->isTransient()) {
                    $this->pdo->prepare("UPDATE {$this->table} SET attempts = ?, last_error = ?, failed_at = ? WHERE id = ?")
                        ->execute([$attempts, $error, time(), $row['id']]);
                    $settled++;
                    continue;
                }
                $delay = min($maxRetryDelaySeconds, 2 ** min($attempts - 1, 20));
                $this->pdo->prepare("UPDATE {$this->table} SET attempts = ?, last_error = ?, next_attempt_at = ? WHERE id = ?")
                    ->execute([$attempts, $error, time() + $delay, $row['id']]);
                break;
            }
        }
        return $settled;
    }

    /** @param array<string, mixed> $payload */
    private function insert(string $kind, ?string $target, ?int $ttlSeconds, array $payload): void
    {
        $this->pdo->prepare("INSERT INTO {$this->table} (kind, target, ttl_seconds, payload, created_at, attempts) VALUES (?, ?, ?, ?, ?, 0)")
            ->execute([$kind, $target, $ttlSeconds, json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), time()]);
    }
}
