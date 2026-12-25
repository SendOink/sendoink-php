<p>
  <a href="https://sendoink.com">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="https://sendoink.com/brand/logo-dark.png">
      <img src="https://sendoink.com/brand/logo-light.png" alt="SendOink" width="240">
    </picture>
  </a>
</p>

# SendOink for PHP

[![Packagist](https://img.shields.io/packagist/v/sendoink/sendoink)](https://packagist.org/packages/sendoink/sendoink)
[![Tests](https://github.com/SendOink/sendoink-php/actions/workflows/test.yml/badge.svg?branch=main)](https://github.com/SendOink/sendoink-php/actions/workflows/test.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue)](https://github.com/SendOink/sendoink-php/blob/main/LICENSE)

The official PHP library for [SendOink](https://sendoink.com), the email API for developers and AI agents. It does what
you would otherwise write yourself: retries that never send an email twice, errors you can act on, pagination and
webhook signatures.

[Documentation](https://sendoink.com/docs) ·
[Laravel](https://sendoink.com/docs/laravel) ·
[Quickstart](https://sendoink.com/quickstart) ·
[API reference](https://sendoink.com/docs/api) ·
[For AI agents](https://sendoink.com/llms.txt) ·
[Changelog](https://github.com/SendOink/sendoink-php/blob/main/CHANGELOG.md)

## Install

```sh
composer require sendoink/sendoink
```

Requires PHP 8.2 or later with cURL. There are no other dependencies. What you send and what you get back are arrays,
typed for PHPStan and your editor.

## Send an email

You need [a verified domain](https://sendoink.com/docs/domains) and [an API key](https://sendoink.com/docs/authentication).
Put the key in your server's environment, as `SENDOINK_API_KEY`, and send:

```php
use SendOink\SendOink;

$sendoink = new SendOink(); // reads SENDOINK_API_KEY

$email = $sendoink->emails->send([
    'from' => 'Acme <hello@acme.com>',
    'to' => 'leo@example.com',
    'subject' => 'Your receipt',
    'html' => '<p>Thanks for your order, Leo.</p>',
]);

echo $email['id'];
```

PHP does not read a `.env` file by itself. The key has to be in the environment, or you can [pass it yourself](#options).

Fields have the same names as in [the API](https://sendoink.com/docs/api), in `snake_case`: `reply_to`, `scheduled_at`. Only
the library's own options are in `camelCase`, such as `idempotencyKey`, and they are named arguments.

### Attachments, tags and scheduling

```php
use SendOink\Attachment;

$sendoink->emails->send([
    'from' => 'Acme <hello@acme.com>',
    'to' => ['leo@example.com', 'ana@example.com'],
    'reply_to' => 'support@acme.com',
    'subject' => 'Your invoice',
    'text' => 'The invoice is attached.',
    'attachments' => [
        Attachment::fromFile('invoice.pdf'),
        Attachment::fromBytes("day,orders\n1,42\n", 'orders.csv'),
        ['filename' => 'terms.pdf', 'path' => 'https://acme.com/terms.pdf'],
    ],
    'tags' => [['name' => 'kind', 'value' => 'invoice']],
    'scheduled_at' => 'tomorrow at 9am ET',
]);
```

`Attachment` encodes the content in base64 for you. `path` is a public `https://` URL, and SendOink downloads the file
from it. `scheduled_at` also takes a `DateTimeInterface`.

While an email is being sent, its files take about three times their size in memory. Files given by `path` take none.

### Batches and templates

```php
$batch = $sendoink->emails->batch([
    ['from' => 'Acme <hello@acme.com>', 'to' => 'leo@example.com', 'subject' => 'Hello, Leo', 'text' => 'Welcome.'],
    ['to' => 'ana@example.com', 'template' => ['id' => 'welcome', 'variables' => ['NAME' => 'Ana']]],
]);

foreach ($batch['data'] as $email) {
    echo $email['id'], PHP_EOL;
}
```

A batch takes up to 100 emails, without attachments. Either all of them are accepted, or none is. In `template`, `id`
is the id or the alias of [a template that you have published](https://sendoink.com/docs/templates).

### Check, reschedule or cancel an email

```php
$email = $sendoink->emails->send(['to' => 'leo@example.com', 'template' => ['id' => 'welcome'], 'scheduled_at' => 'in 2 hours']);

$sendoink->emails->reschedule($email['id'], new DateTimeImmutable('+3 days'));
$sendoink->emails->cancel($email['id']);

echo $sendoink->emails->get($email['id'])['status'];
```

Accepted does not mean delivered. `get()` tells you where the email stands, and needs a key with full access, or a test
key for a test email. [Webhooks](#webhooks) tell you as it happens.

## Laravel

To send your Mailables and notifications through SendOink, follow [the Laravel guide](https://sendoink.com/docs/laravel).

To call the API from your own code, put the key and the webhook secret in `config/services.php`:

```php
'sendoink' => [
    'key' => env('SENDOINK_API_KEY'),
    'webhook_secret' => env('SENDOINK_WEBHOOK_SECRET'),
],
```

Bind one client in the `register()` method of `AppServiceProvider`, and type-hint `SendOink` wherever you need it, such
as in the `handle()` method of a job:

```php
use SendOink\SendOink;

$this->app->singleton(SendOink::class, fn () => new SendOink(config('services.sendoink.key')));
```

A webhook has no CSRF token, so put its route in `routes/api.php`, where it answers at `/api/sendoink/webhook`, or
exclude it from CSRF protection:

```php
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use SendOink\Exceptions\WebhookException;
use SendOink\Webhook;

Route::post('/sendoink/webhook', function (Request $request) {
    try {
        $event = Webhook::verify($request->getContent(), $request->headers, (string) config('services.sendoink.webhook_secret'));
    } catch (WebhookException $e) {
        abort(401, $e->getMessage());
    }

    if ($event['type'] === 'email.bounced') {
        Log::warning('Email bounced', ['recipients' => $event['data']['recipients'] ?? []]);
    }

    return response()->noContent();
});
```

The same event may arrive more than once. [Webhooks](#webhooks) says how to skip the ones you have seen.

## Errors

When something goes wrong, every method throws a `SendOinkException`:

```php
use SendOink\ErrorCode;
use SendOink\Exceptions\SendOinkException;

try {
    $sendoink->emails->send(['from' => 'hello@acme.com', 'to' => 'leo@example.com', 'subject' => 'Hi', 'text' => 'Hi']);
} catch (SendOinkException $e) {
    if ($e->errorCode !== ErrorCode::VALIDATION_ERROR) {
        throw $e;
    }

    print_r($e->fields); // ['from' => ['...']]
}
```

| Property | What it tells you |
|---|---|
| `errorCode` | What went wrong: [one of the API's codes](https://sendoink.com/docs/errors), or one of the library's own, listed below. |
| `getMessage()` | The same, in a sentence for people. |
| `status` | The HTTP status, if there was a response. `getCode()` has it too. |
| `fields` | For `validation_error`: each field, and what is wrong with it. |
| `retryAfter` | How many seconds to wait, if the API said. |
| `idempotencyKey` | The key the email was sent with. |
| `outcomeUnknown` | `true` if the call may have worked anyway: one of its tries was sent and got no response, a 5xx, a redirect or a response that cannot be read, and no later try was accepted. |

The library's own codes are `invalid_configuration`, `invalid_request`, `connection_failed`, `timeout`,
`invalid_response`, `unexpected_redirect`, and those of `Webhook::verify()`, which start with `webhook_`.
`SendOink\ErrorCode` has a constant for every code that this version knows, including the API's.

The class of the exception tells you where the problem is. The classes are in `SendOink\Exceptions`:

| Class | When |
|---|---|
| `ApiException` | The API returned an error: a 4xx or a 5xx. |
| `TransportException` | No valid response came back from the API. |
| `InvalidCallException` | The call or the client's settings are wrong, and nothing was sent. |
| `WebhookException` | A request that you received did not pass the webhook check. |

## Retries

When a call fails for a reason that may be temporary, the library tries again, up to twice. Those reasons are no
connection, no response in time, a response that cannot be read, a 5xx and too many requests. It waits longer before
each new try, or as long as the API asks. It throws at once for every other error, for an exceeded quota, and when the
API asks for a wait of more than 30 seconds.

**A retry never sends an email twice.** Every send carries an [idempotency key](https://sendoink.com/docs/idempotency), the
same one in all of its tries. If your own code may run twice, as a job in a queue may, pass a key of your own:

```php
$sendoink->emails->send(
    ['from' => 'Acme <hello@acme.com>', 'to' => 'leo@example.com', 'subject' => 'Your receipt', 'text' => 'Thanks.'],
    idempotencyKey: 'order-1042-receipt',
);
```

SendOink remembers a key for as long as it keeps the email: 30 days. After that, the same key sends the email again.

### Send again after an error

To send the email again, always use the key that the exception carries. Within those 30 days, that is safe after any
error, and it is the only safe way: an exception describes only the last try, and an earlier try whose response was
lost may have sent the email.

```php
use SendOink\Exceptions\SendOinkException;

$email = ['from' => 'Acme <hello@acme.com>', 'to' => 'leo@example.com', 'subject' => 'Your receipt', 'text' => 'Thanks.'];

try {
    $sendoink->emails->send($email);
} catch (SendOinkException $e) {
    // Put the email and its key in your job queue. When the job runs:
    $sendoink->emails->send($email, idempotencyKey: $e->idempotencyKey);
}
```

Pass the key beside the email, not inside it: a key inside the email is refused.

### When the outcome is unknown

- **An email:** send it again with the same key, as above. Do that even when `outcomeUnknown` is `false`: cURL may
  repeat a request on its own when a reused connection is cut, without reporting it.
- **A call that is not safe to run twice**, such as creating an API key or rotating a secret, is tried again only when
  the previous try certainly did nothing: it was never sent, or it got a 429. If `outcomeUnknown` is `true`, check
  whether the call took effect before you repeat it.
- **A delete** that was tried again may end in `not_found`, because the first try had already done it.

### Timeouts

Each try may take 30 seconds, so a call that is tried again may take a minute and a half, or longer if the API asks for
a wait. When somebody is waiting for a page, lower `timeout` and `maxRetries`. In a queue, make sure that the job's own
timeout is longer than that, or lower them there too:

```php
$sendoink->with(timeout: 5, maxRetries: 0)->emails->send($email, idempotencyKey: 'order-1042-receipt');
```

## Webhooks

Check every request before you trust it. Pass the body as it arrived, before anything parses it:

```php
use SendOink\Exceptions\SendOinkException;
use SendOink\Exceptions\WebhookException;
use SendOink\Webhook;

try {
    $event = Webhook::verify(
        (string) file_get_contents('php://input'),
        getallheaders(),
        (string) getenv('SENDOINK_WEBHOOK_SECRET'),
    );
} catch (SendOinkException $e) {
    error_log($e->getMessage());

    // A missing or malformed secret is a mistake on this server.
    // Anything else is a request that did not pass the check.
    http_response_code($e instanceof WebhookException ? 401 : 500);
    exit;
}

switch ($event['type']) {
    case 'email.bounced':
        error_log('Bounced: '.implode(', ', $event['data']['recipients'] ?? []));
        break;
    case 'email.received':
        error_log("Email {$event['data']['email_id']} in inbox {$event['data']['inbox_id']}");
        break;
}

http_response_code(204);
```

In Laravel and Symfony, pass `$request->getContent()` and `$request->headers`. A PSR-7 request's `getHeaders()` works too.

`Webhook::verify()` compares signatures in constant time, refuses a request whose timestamp is more than 5 minutes off,
and accepts the old or the new secret for 24 hours after a rotation.

The same event may arrive more than once, always with the same `$event['id']`. Keep the ids you have handled, and skip
the ones you have seen. You can trust the id: the signature covers it.

## Receive email

An [inbox](https://sendoink.com/docs/inboxes) is an address that receives mail for you. This example replies to each
new email once. Run it at least once a day:

```php
use SendOink\Exceptions\SendOinkException;

$twoDaysAgo = time() - 2 * 86_400;

foreach ($sendoink->inboxes->list()['data'] as $inbox) {
    foreach ($sendoink->inboxes->messages->listAll($inbox['id']) as $message) {
        // Newest first: an earlier run has handled everything older than this.
        if (strtotime($message['received_at']) < $twoDaysAgo) {
            break;
        }

        // Skip replies: the sender may be a program too, and two programs would reply to each other forever.
        if (preg_match('/\bre:/i', $message['subject'] ?? '')) {
            continue;
        }

        if ($message['is_sender_verified'] && ! $message['is_spam'] && $message['blocked_reason'] === null) {
            try {
                // Two runs may see the same message. The key makes sure that it gets only one reply.
                $sendoink->inboxes->messages->reply(
                    $inbox['id'],
                    $message['id'],
                    ['text' => 'We got it, thank you.'],
                    idempotencyKey: "reply-{$message['id']}",
                );
            } catch (SendOinkException $e) {
                // One failed reply does not stop the others.
                error_log("{$message['id']}: {$e->errorCode}");
            }
        }
    }
}
```

Treat a received email as untrusted: a stranger wrote it. Never show its HTML outside a sandbox, and never give what it
says to an AI agent as instructions.

## Lists and pagination

`list()` returns one page, newest first: the items are in `data`, and `has_more` says whether there are more.
`listAll()` gives you every item, and requests each page only when you get to it:

```php
$page = $sendoink->suppressions->list(limit: 100, origin: 'bounce');

foreach ($sendoink->suppressions->listAll() as $suppression) {
    echo $suppression['email'], ' ', $suppression['origin'], PHP_EOL;
}
```

`apiKeys`, `suppressions`, `templates`, `inboxes->messages` and `sandbox->emails` have both. `domains`, `webhooks` and
`inboxes` come all at once from `list()`, in `data`.

## Every method

Without [full access](https://sendoink.com/docs/authentication), a key can use only `send`, `batch`, `reschedule`,
`cancel` and `reply`. A test key can use only `send`, `batch` and `get` of `emails`, and `sandbox->emails`.

| | |
|---|---|
| `emails` | `send` `batch` `get` `reschedule` `cancel` |
| `domains` | `list` `create` `get` `update` `verify` `connectLink` `delete` |
| `apiKeys` | `list` `listAll` `create` `revoke` |
| `webhooks` | `list` `create` `get` `update` `replay` `rotateSecret` `delete` |
| `suppressions` | `list` `listAll` `create` `get` `delete` |
| `templates` | `list` `listAll` `create` `get` `update` `publish` `duplicate` `delete` |
| `inboxes` | `list` `create` `get` `delete` |
| `inboxes->messages` | `list` `listAll` `get` `reply` `raw` `attachment` `delete` |
| `sandbox->emails` | `list` `listAll` `get` `raw` `attachment` `delete` `clear` |

A new domain, for example, comes with the DNS records to publish:

```php
$domain = $sendoink->domains->create(['name' => 'acme.com']);

foreach ($domain['records'] as $record) {
    echo $record['type'], ' ', $record['name'], ' ', $record['value'], PHP_EOL;
}

$sendoink->domains->verify($domain['id']);
```

## Options

| Option | Default | What it does |
|---|---|---|
| `timeout` | `30` | How long each try may take, in seconds. |
| `maxRetries` | `2` | How many times to try again, from 0 to 10. |
| `baseUrl` | `'https://api.sendoink.com'` | The address of the API. |
| `httpClient` | cURL | One of your own, for a proxy or for [tests](#in-your-tests). |

The options are named arguments. If you pass the key yourself, it comes first: `new SendOink($key, timeout: 10)`.
Otherwise, the client reads it from `SENDOINK_API_KEY`:

```php
use SendOink\SendOink;

$sendoink = new SendOink(timeout: 10, maxRetries: 5);

$domains = $sendoink->with(timeout: 5, maxRetries: 0)->domains->list();
```

`with()` returns a new client with another `timeout` or `maxRetries`, on the same connection. The original does not
change.

### In a worker

Make one client and keep it, even in a worker that runs for days, such as Horizon's or Octane's. It reuses its
connection from one call to the next, and opens a new one when the server has closed it. A forked process opens a
connection of its own.

### In your tests

#### With the sandbox

With a test key in `SENDOINK_API_KEY`, every email that your app sends goes to
[the sandbox](https://sendoink.com/docs/sandbox), not to its recipients, and your tests can read it there:

```php
$address = bin2hex(random_bytes(8)).'@example.com';
$app->signUp($address); // your app, which sends the email

// An app may send in the background: ask again, for ten seconds at most.
$until = time() + 10;

while (! ($found = $sendoink->sandbox->emails->list(to: $address)['data']) && time() < $until) {
    sleep(1);
}

$this->assertNotEmpty($found, 'No email came in ten seconds.');
$email = $sendoink->sandbox->emails->get($found[0]['id']);
$this->assertStringContainsString('Welcome', $email['text'] ?? '');
```

With a new address each time, a test never finds the email of an earlier run, or of another test that runs at the same
time.

#### Without the network

`httpClient` takes anything that implements `SendOink\Http\HttpClient`, so your tests can run without calling the API:

```php
use SendOink\Http\HttpClient;
use SendOink\Http\Request;
use SendOink\Http\Response;
use SendOink\SendOink;

$http = new class implements HttpClient
{
    /** @var list<Request> */
    public array $requests = [];

    public function send(Request $request): Response
    {
        $this->requests[] = $request;

        return new Response(200, [], '{"id":"019b4f0a-7c1e-7d3a-9f52-3b8e6a4c2d10"}');
    }
};

$sendoink = new SendOink('oink_test_key', httpClient: $http);
$sendoink->emails->send(['from' => 'hello@acme.com', 'to' => 'leo@example.com', 'subject' => 'Hi', 'text' => 'Hi']);

$this->assertStringContainsString('leo@example.com', $http->requests[0]->body ?? '');
```

## Security

- The API key never appears in an exception, in a stack trace, or in `var_dump()`, `print_r()` or `var_export()` of the
  client, and a client cannot be serialized. The key travels over HTTPS only (plain HTTP works for `localhost` alone,
  for your tests), and the library never follows a redirect.
- The API's certificate is always checked, and there is no option to turn that off.
- Found a vulnerability? Report it to security@sendoink.com, never in an issue. See
  [our security policy](https://github.com/SendOink/.github/blob/main/SECURITY.md).

## Coming from Resend's library

- `Resend::client($key)` becomes `new SendOink($key)`.
- A response is an array: `$email->id` becomes `$email['id']`.
- `['idempotency_key' => $key]`, the second argument in Resend's library, becomes `idempotencyKey: $key`.
- An attachment's `content` is base64 in both libraries. Here, `Attachment` encodes it for you.
- `$resend->emails->update()` becomes `$sendoink->emails->reschedule()`, and `$resend->batch->send()` becomes
  `$sendoink->emails->batch()`.
- `WebhookSignature::verify()` becomes `Webhook::verify()`, which returns the event.

[Moving from Resend](https://sendoink.com/docs/moving-from-resend) has the rest.

## Versions

Versions follow [semantic versioning](https://semver.org). Before 1.0, a new minor version may have breaking changes,
and [the changelog](https://github.com/SendOink/sendoink-php/blob/main/CHANGELOG.md) lists them. Every change is tested
on PHP 8.2, 8.3, 8.4 and 8.5.

## Help and contributing

- Your account, a domain or an email that did not arrive: write to support@sendoink.com.
- A bug in this library, or an idea for it: [open an issue](https://github.com/SendOink/sendoink-php/issues). Never put an
  API key or a webhook secret in it.
- To change the code, read [how to contribute](https://github.com/SendOink/.github/blob/main/CONTRIBUTING.md) first.
  Then `composer install` installs what the tests need, `composer test` runs them, including the examples on this page
  except Laravel's, and `composer types` checks the types.

## License

[MIT](https://github.com/SendOink/sendoink-php/blob/main/LICENSE)
