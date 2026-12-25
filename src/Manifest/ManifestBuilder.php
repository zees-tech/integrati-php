<?php

declare(strict_types=1);

namespace Blueraiz\Integrati\Manifest;

/**
 * Builds an app's manifest: what it publishes, consumes, calls and exposes (Integrati's
 * docs/manifest.schema.json). The output is canonical: entries are sorted and merged, so the same
 * declarations always give the same document, in every SDK (see sdk/manifest-vectors.json).
 */
final class ManifestBuilder
{
    private ?string $publicUrl = null;
    private ?string $apiBaseUrl = null;
    /** @var array<string, array<string, mixed>> */
    private array $publishes = [];
    /** @var array<string, array<string, mixed>> */
    private array $consumes = [];
    /** @var array<string, array<string, mixed>> */
    private array $handles = [];
    /** @var array<string, array{anyMethod: bool, methods: array<string, true>, paths: array<string, true>, why: list<string>}> */
    private array $calls = [];
    /** @var array<string, array{patterns: array<string, true>, why: list<string>}> */
    private array $sends = [];
    /** @var array<string, array<string, mixed>> keyed "path\0METHOD" */
    private array $operations = [];

    public function __construct(public readonly string $key, public readonly string $name)
    {
    }

    /** The app's base address. Webhook paths are relative to it. */
    public function publicUrl(?string $url): self
    {
        $this->publicUrl = self::trimUrl($url);
        return $this;
    }

    /** Where the gateway forwards calls to the app's API, when not the public URL. */
    public function apiBaseUrl(?string $url): self
    {
        $this->apiBaseUrl = self::trimUrl($url);
        return $this;
    }

    /**
     * An event type the app publishes. The first declaration of a type wins.
     *
     * @param array<string, mixed>|null $schema JSON Schema of the data.
     */
    public function publishes(string $type, ?string $description = null, ?array $schema = null, mixed $example = null): self
    {
        if (isset($this->publishes[$type])) {
            return $this;
        }
        $entry = ['type' => $type];
        if ($description !== null) {
            $entry['description'] = $description;
        }
        if ($schema !== null) {
            $entry['schema'] = $schema;
        }
        if ($example !== null) {
            $entry['example'] = $example;
        }
        $this->publishes[$type] = $entry;
        return $this;
    }

    /** The event marked on $class with #[IntegratiEvent], with a schema made from its typed properties. */
    public function publishesClass(string $class): self
    {
        $reflection = new \ReflectionClass($class);
        $attribute = $reflection->getAttributes(IntegratiEvent::class)[0] ?? null;
        if ($attribute === null) {
            throw new \InvalidArgumentException("{$class} has no #[IntegratiEvent] attribute.");
        }
        $event = $attribute->newInstance();
        $description = $event->description ?? (($reflection->getAttributes(Description::class)[0] ?? null)?->newInstance()->text);
        return $this->publishes($event->type, $description, Schema::for($class));
    }

    /**
     * Reads the attributes of the given classes: #[IntegratiEvent] classes are published;
     * #[IntegratiConsumes], #[IntegratiHandlesCommand] and #[IntegratiApi] on classes and methods are
     * consumers, command handlers and API operations.
     */
    public function scan(string ...$classes): self
    {
        sort($classes, SORT_STRING);
        foreach ($classes as $class) {
            $reflection = new \ReflectionClass($class);
            if ($reflection->getAttributes(IntegratiEvent::class) !== []) {
                $this->publishesClass($class);
            }
            $targets = [$reflection, ...$reflection->getMethods()];
            foreach ($targets as $target) {
                foreach ($target->getAttributes(IntegratiConsumes::class) as $attribute) {
                    $c = $attribute->newInstance();
                    $this->consumes($c->pattern, $c->path, $c->description, $c->delivery);
                }
                foreach ($target->getAttributes(IntegratiHandlesCommand::class) as $attribute) {
                    $c = $attribute->newInstance();
                    $this->handlesCommands($c->pattern, $c->path, $c->description, $c->delivery);
                }
                foreach ($target->getAttributes(IntegratiApi::class) as $attribute) {
                    $api = $attribute->newInstance();
                    $this->exposes($api->method, $api->path, $api->description);
                }
            }
        }
        return $this;
    }

    /** Events the app wants. $path is the webhook's path under the public URL (webhooks only). */
    public function consumes(string $pattern, ?string $path = null, ?string $description = null, string $delivery = 'webhook'): self
    {
        $this->consumes[$pattern] ??= self::consumer($pattern, $path, $description, $delivery);
        return $this;
    }

    /** Commands the app carries out. */
    public function handlesCommands(string $pattern, ?string $path = null, ?string $description = null, string $delivery = 'webhook'): self
    {
        $this->handles[$pattern] ??= self::consumer($pattern, $path, $description, $delivery);
        return $this;
    }

    /** Another app's API called through the gateway. Routes are "METHOD /path" or "/path" (any method). */
    public function calls(string $target, ?string $why, string ...$routes): self
    {
        $entry = $this->calls[$target] ?? ['anyMethod' => false, 'methods' => [], 'paths' => [], 'why' => []];
        if ($why !== null && !in_array($why, $entry['why'], true)) {
            $entry['why'][] = $why;
        }
        foreach ($routes as $route) {
            $text = trim($route);
            $space = strpos($text, ' ');
            if ($space === false) {
                $entry['anyMethod'] = true;
                $entry['paths'][$text] = true;
            } else {
                $entry['methods'][strtoupper(substr($text, 0, $space))] = true;
                $entry['paths'][trim(substr($text, $space + 1))] = true;
            }
        }
        $this->calls[$target] = $entry;
        return $this;
    }

    /** An operation of the app's API that other apps may call through the gateway. */
    public function exposes(string $method, string $path, ?string $description = null, ?array $request = null, ?array $response = null): self
    {
        $method = strtoupper($method);
        $key = $path . "\0" . $method;
        if (isset($this->operations[$key])) {
            return $this;
        }
        $entry = ['method' => $method, 'path' => $path];
        if ($description !== null) {
            $entry['description'] = $description;
        }
        if ($request !== null) {
            $entry['request'] = $request;
        }
        if ($response !== null) {
            $entry['response'] = $response;
        }
        $this->operations[$key] = $entry;
        return $this;
    }

    /** Commands the app sends to $target. */
    public function sendsCommands(string $target, ?string $why, string ...$patterns): self
    {
        $entry = $this->sends[$target] ?? ['patterns' => [], 'why' => []];
        if ($why !== null && !in_array($why, $entry['why'], true)) {
            $entry['why'][] = $why;
        }
        foreach ($patterns as $pattern) {
            $entry['patterns'][trim($pattern)] = true;
        }
        $this->sends[$target] = $entry;
        return $this;
    }

    /** @return array<string, mixed> The manifest, ready for IntegratiClient::pushManifest(). */
    public function build(): array
    {
        $manifest = ['manifest' => 1, 'app' => ['key' => $this->key, 'name' => $this->name]];
        if ($this->publicUrl !== null) {
            $manifest['publicUrl'] = $this->publicUrl;
        }
        if ($this->publishes !== []) {
            $manifest['publishes'] = self::sorted($this->publishes);
        }
        if ($this->consumes !== []) {
            $manifest['consumes'] = self::sorted($this->consumes);
        }
        if ($this->calls !== []) {
            $calls = [];
            foreach (self::sortedKeys($this->calls) as $target) {
                $c = $this->calls[$target];
                $entry = ['target' => $target];
                if (!$c['anyMethod'] && $c['methods'] !== []) {
                    $entry['methods'] = self::sortedKeys($c['methods']);
                }
                $entry['paths'] = self::sortedKeys($c['paths']);
                if ($c['why'] !== []) {
                    $entry['why'] = implode('; ', $c['why']);
                }
                $calls[] = $entry;
            }
            $manifest['calls'] = $calls;
        }
        if ($this->operations !== [] || $this->apiBaseUrl !== null) {
            $api = [];
            if ($this->apiBaseUrl !== null) {
                $api['baseUrl'] = $this->apiBaseUrl;
            }
            $api['operations'] = self::sorted($this->operations);
            $manifest['api'] = $api;
        }
        if ($this->sends !== [] || $this->handles !== []) {
            $commands = [];
            if ($this->sends !== []) {
                $commands['sends'] = [];
                foreach (self::sortedKeys($this->sends) as $target) {
                    $entry = ['target' => $target, 'patterns' => self::sortedKeys($this->sends[$target]['patterns'])];
                    if ($this->sends[$target]['why'] !== []) {
                        $entry['why'] = implode('; ', $this->sends[$target]['why']);
                    }
                    $commands['sends'][] = $entry;
                }
            }
            if ($this->handles !== []) {
                $commands['handles'] = self::sorted($this->handles);
            }
            $manifest['commands'] = $commands;
        }
        return $manifest;
    }

    /** @return array<string, mixed> */
    private static function consumer(string $pattern, ?string $path, ?string $description, string $delivery): array
    {
        $entry = ['pattern' => $pattern];
        if ($description !== null) {
            $entry['description'] = $description;
        }
        $entry['delivery'] = $delivery === 'pull' ? 'pull' : 'webhook';
        if ($entry['delivery'] === 'webhook' && $path !== null) {
            $entry['path'] = $path;
        }
        return $entry;
    }

    private static function trimUrl(?string $url): ?string
    {
        return $url === null || trim($url) === '' ? null : rtrim(trim($url), '/');
    }

    /** @return list<string> Keys in ordinal order (array keys that look like integers are kept as strings). */
    private static function sortedKeys(array $map): array
    {
        $keys = array_map('strval', array_keys($map));
        sort($keys, SORT_STRING);
        return $keys;
    }

    /** @return list<mixed> */
    private static function sorted(array $map): array
    {
        $out = [];
        foreach (self::sortedKeys($map) as $key) {
            $out[] = $map[$key];
        }
        return $out;
    }
}
