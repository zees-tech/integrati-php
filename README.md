# blueraiz/integrati-client

Client for apps connected to Integrati. PHP 8.1+ with ext-curl; no other dependencies.

**Install from Packagist:**

```bash
composer require blueraiz/integrati-client
```

## Set up (Laravel)

```php
use Blueraiz\Integrati\{ClientCredentialsTokenSource, IntegratiClient};

$this->app->singleton(IntegratiClient::class, fn () => new IntegratiClient(
    config('services.integrati.url'),
    new ClientCredentialsTokenSource([
        'authority' => config('services.integrati.authority'),    // noauth's issuer (or 'tokenEndpoint')
        'clientId' => config('services.integrati.client_id'),
        'clientSecret' => config('services.integrati.client_secret'),
        'resource' => config('services.integrati.url'),
    ], cache: Cache::store()),
));
```

The cache keeps the token between requests. Any PSR-16 cache works, as does any object with
`get()` and `set()`. A 401 renews the token once automatically.

## Events

Events are plain arrays:

```php
use Blueraiz\Integrati\CloudEvent;

$result = $integrati->publish(CloudEvent::create('blueraiz.crm.lead.created.v1', ['leadId' => $lead->id], ['subject' => "lead/{$lead->id}"]));
// $result['status']: "accepted", or "duplicate" when this id was sent before (retries are safe)
```

A refusal throws `IntegratiException`. Its `errors` holds per-field problems such as `data/qty`.
`isTransient()` tells you whether retrying later can help.

## Receiving

**Webhook** (a Laravel controller; verify against the raw body):

```php
use Blueraiz\Integrati\{Webhook, VerificationException};

public function __invoke(Request $request)
{
    try {
        $event = Webhook::verify(config('services.integrati.webhook_secret'), $request->headers->all(), $request->getContent());
    } catch (VerificationException) {
        abort(401);
    }
    HandleIntegratiEvent::dispatch($event);   // deduplicate on $event['id']; answer quickly
    return response()->noContent();
}
```

**Inbox** (pull subscription), e.g. from an artisan command run by Supervisor. Handled messages are
acknowledged; a message whose handler throws is given back and retried:

```php
$integrati->processInbox($subscriptionId, function (array $event) {
    // idempotent handling
}, shouldStop: fn () => $this->shouldStop, visibilitySeconds: 120);
```

`receive()`, `ack()` and `nack()` are there for full control.

## Commands

```php
// Caller: send and wait up to 30 s for the reply (null if none came in time).
$reply = $integrati->call('license', CloudEvent::create('blueraiz.license.key.issue.v1', ['customer' => 'C-7']), 30, ttlSeconds: 3600);

// Target: commands arrive on its direct subscription; answer once.
$integrati->reply($command, CloudEvent::create('blueraiz.license.key.issued.v1', ['key' => $key]));
```

`sendCommand()` and `getCommand($commandId, $waitSeconds)` split `call()` in two.

## Backfill

Stored events sent to one of your subscriptions again (an admin must allow backfill for it):

```php
$preview = $integrati->previewBackfill($subscriptionId, now()->subDays(90));
$job = $integrati->startBackfill($subscriptionId, now()->subDays(90));
$progress = $integrati->getBackfill($job['id']);   // status, sent of total

// In your handler: backfilled events carry the job id.
if (CloudEvent::isBackfill($event)) { /* e.g. skip notifications; deduplicate on $event['id'] as always */ }
```

## Describe the app from its code (manifest)

Attributes on event classes and controller methods describe what the app publishes, consumes and
exposes. `IntegratiApp` sends the manifest and fetches the app's secrets, so webhooks and gateway
calls are verified without secrets in `.env`. An admin connects the entries in the portal's
**Connections** page; describing grants nothing.

```php
use Blueraiz\Integrati\Manifest\{Description, IntegratiApi, IntegratiApp, IntegratiConsumes, IntegratiEvent, ManifestBuilder};

#[IntegratiEvent('blueraiz.crm.lead.created.v1', 'A lead was created.')]
final class LeadCreated
{
    public function __construct(#[Description("The lead's id.")] public readonly string $leadId, public readonly ?string $email) {}
}

final class IntegratiController
{
    #[IntegratiConsumes('blueraiz.noauth.#', '/integrati/events', 'Organizations and members')]
    public function events(Request $request, IntegratiApp $integrati)
    {
        $event = $integrati->verifyDelivery('/integrati/events', $request->headers->all(), $request->getContent());
        // …
    }

    #[IntegratiApi('GET', '/api/leads/*', 'Read a lead')]
    public function lead(Request $request, IntegratiApp $integrati, string $id)
    {
        $caller = $integrati->caller($request->method(), $request->getPathInfo(), $request->headers->all()); // null without the header
    }
}

$this->app->singleton(IntegratiApp::class, fn ($app) => new IntegratiApp(
    $app->make(IntegratiClient::class),
    (new ManifestBuilder('crm', 'BlueRaiz CRM'))
        ->publicUrl(config('app.url'))
        ->scan(LeadCreated::class, IntegratiController::class)
        ->calls('noauth', 'Sync members', 'GET /api/admin/organizations/**'),
));
```

- Send the manifest at deploy time, e.g. from an artisan command: `app(IntegratiApp::class)->push()`.
- The app's status (its secrets) is cached in a file readable only by the app's user, and fetched
  again after 5 minutes, or at once when a delivery arrives for a webhook with no secret yet.
- `$client->publishEvent(new LeadCreated(...), ['tenantid' => 'acme'])` takes the type from the attribute.
- Schemas are made from typed public properties: scalars, nullable types, backed enums, nested classes.

## Calls to your API through the gateway

```php
use Blueraiz\Integrati\GatewayAssertion;

$caller = GatewayAssertion::verify($request->header(GatewayAssertion::HEADER), config('services.integrati.assertion_secret'),
    'crm', $request->method(), '/' . $request->path());   // path relative to the base URL registered with Integrati
// $caller['appKey'] is the calling app; throws VerificationException otherwise.
```

## Outbox

```php
use Blueraiz\Integrati\Outbox\PdoOutbox;

$outbox = new PdoOutbox(DB::connection()->getPdo());   // the same PDO, so it joins DB::transaction
// Once, e.g. in a migration: DB::statement($outbox->createTableSql());

DB::transaction(function () use ($lead, $outbox) {
    $lead->save();
    $outbox->addEvent(CloudEvent::create('blueraiz.crm.lead.created.v1', ['leadId' => $lead->id]));
});

// In a scheduled command (e.g. every minute, or a loop):
$outbox->relayPending($integrati);
```

The relay sends in order and deletes each message once Integrati has it:
- A message Integrati can't take now is retried with a growing delay, and nothing behind it is sent
  first.
- A message Integrati refuses gets `failed_at` and `last_error`. Clear `failed_at` to retry it.
- Several workers may relay at once: Integrati ignores an id it already has.

The outbox works with MySQL/MariaDB, PostgreSQL and SQLite.
