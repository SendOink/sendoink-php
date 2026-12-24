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

The official PHP library for [SendOink](https://sendoink.com), the email API for developers and AI agents. It does what you
would otherwise write yourself: retries that never send an email twice, errors you can act on, pages of a list and webhook
signatures.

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

Requires PHP 8.2 or later with cURL. There are no other dependencies. What you send and what you get are arrays, with types
that PHPStan and your editor read.

## Send an email

You need [a verified domain](https://sendoink.com/docs/domains) and [an API key](https://sendoink.com/docs/authentication).
Put the key in your server's environment, as `SENDOINK_API_KEY`:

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

`Attachment` writes the base64 that the API takes. With `path`, SendOink downloads the file itself. `scheduled_at` also takes
a `DateTimeInterface`.

While an email is sent, its files take about three times their size in memory. The ones you give by `path` take none.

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

A batch takes up to 100 emails. Either all of them are accepted, or none is.

### Check, move or cancel an email

```php
$email = $sendoink->emails->send(['to' => 'leo@example.com', 'template' => ['id' => 'welcome'], 'scheduled_at' => 'in 2 hours']);

$sendoink->emails->reschedule($email['id'], new DateTimeImmutable('+3 days'));
$sendoink->emails->cancel($email['id']);

echo $sendoink->emails->get($email['id'])['status'];
```

An accepted email is not a delivered one yet. `get()` tells you where it stands, and needs a key with full access.
[Webhooks](#webhooks) tell you as it happens.

## Laravel

To send your Mailables and notifications through SendOink, follow [the guide for Laravel](https://sendoink.com/docs/laravel).

To call the API from your own code, put the key and the webhooks' secret in `config/services.php`:

```php
'sendoink' => [
    'key' => env('SENDOINK_API_KEY'),
    'webhook_secret' => env('SENDOINK_WEBHOOK_SECRET'),
],
```

Bind one client in the `register()` of `AppServiceProvider`, and ask for it by its class wherever you need it, such as the
`handle()` of a job:

```php
$this->app->singleton(SendOink::class, fn () => new SendOink(config('services.sendoink.key')));
```

A webhook has no CSRF token, so its route goes in `routes/api.php`, or in the exceptions of the CSRF protection:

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

The same event may arrive more than once. [Webhooks](#webhooks) says how to tell.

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
| `status` | The HTTP status, if an answer came. `getCode()` has it too. |
| `fields` | For `validation_error`: each field, and what is wrong with it. |
| `retryAfter` | How many seconds to wait, if the API said. |
| `idempotencyKey` | The key the email was sent with. |
| `outcomeUnknown` | `true` if the call may have worked anyway: one of its tries was sent and got no answer, a 5xx or an answer that cannot be read, and no later one was accepted. |

The library's own codes are `invalid_configuration`, `invalid_request`, `connection_failed`, `timeout`, `invalid_response`,
`unexpected_redirect`, and those of `Webhook::verify()`, which start with `webhook_`. `SendOink\ErrorCode` has a constant for
each code, the API's too.

The class of the exception tells you where the problem is. All of them are in `SendOink\Exceptions`:

| Class | When |
|---|---|
| `ApiException` | The API refused the request, and says why. |
| `TransportException` | No answer came back from the API. |
| `InvalidCallException` | The call or the client's settings are wrong, and nothing was sent. |
| `WebhookException` | A request that you received is not a webhook from SendOink. |

## Retries

When a call fails for a reason that may pass, the library tries again, up to twice. That means no connection, no answer in
time, an answer that cannot be read, a 5xx or too many requests. It waits longer before each new try, or as long as the API
asks. Every other error is thrown at once, and so are a spent quota and a wait of more than 30 seconds.

**A retry never sends an email twice.** Every send carries an [idempotency key](https://sendoink.com/docs/idempotency), the
same one in all of its tries. If your own code may run twice, as a job in a queue may, pass a key of your own:

```php
$sendoink->emails->send(
    ['from' => 'Acme <hello@acme.com>', 'to' => 'leo@example.com', 'subject' => 'Your receipt', 'text' => 'Thanks.'],
    idempotencyKey: 'order-1042-receipt',
);
```

SendOink remembers a key for 30 days, as long as it keeps the email. After that, the same key sends again.

### Send again after an error

Always use the key that the exception carries. Within those 30 days it is safe after any error, and it is the only thing that
is: an exception describes the last try alone, and an earlier one, whose answer got lost, may have sent the email.

```php
use SendOink\Exceptions\SendOinkException;

$email = ['from' => 'Acme <hello@acme.com>', 'to' => 'leo@example.com', 'subject' => 'Your receipt', 'text' => 'Thanks.'];

try {
    $sendoink->emails->send($email);
} catch (SendOinkException $e) {
    // Keep the email and its key where your jobs wait. When its turn comes:
    $sendoink->emails->send($email, idempotencyKey: $e->idempotencyKey);
}
```

Pass the key beside the email, not inside it, where it is refused.

### When the outcome is unknown

- **An email:** send it again with the same key, as above. Do that when `outcomeUnknown` is `false` too: cURL may repeat a
  request by itself when a connection that it kept is cut, and tells nobody.
- **A call that would do more if it ran twice**, such as creating an API key or rotating a secret, is tried again only when
  the try certainly did nothing: it was never sent, or it got a 429. If `outcomeUnknown` is `true`, look at what is there
  before you call again.
- **A delete** that was tried again may end in `not_found`, because the first try had already done it.

### How long a call may take

Each try may take 30 seconds, so a call that is tried again may take a minute and a half, and longer if the API asks to wait.
Where somebody is waiting for the page, allow less. In a queue, give the job more time than that, or allow less there too:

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

    // A missing or malformed secret is a mistake on this side. Anything else is a request that SendOink did not make.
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

`Webhook::verify()` compares signatures in constant time, refuses a request whose time is more than 5 minutes off, and
accepts both secrets during a rotation.

The same event may arrive more than once, always with the same `$event['id']`. Keep the ids you have handled, and skip the
ones you have seen. The id is part of what is signed.

## Receive email

[Inboxes](https://sendoink.com/docs/inboxes) receive mail. Run at least once a day, this answers each new email once:

```php
$twoDaysAgo = time() - 2 * 86_400;

foreach ($sendoink->inboxes->list()['data'] as $inbox) {
    foreach ($sendoink->inboxes->messages->listAll($inbox['id']) as $message) {
        // Newest first: an earlier run answered whatever is older than this.
        if (strtotime($message['received_at']) < $twoDaysAgo) {
            break;
        }

        // Whoever answers us may be a program too, and two programs that answer each other never stop.
        if (preg_match('/\bre:/i', $message['subject'] ?? '')) {
            continue;
        }

        if ($message['is_sender_verified'] && ! $message['is_spam']) {
            // Two runs may see the same message. The key makes sure that it is answered once.
            $sendoink->inboxes->messages->reply(
                $inbox['id'],
                $message['id'],
                ['text' => 'We got it, thank you.'],
                idempotencyKey: "reply-{$message['id']}",
            );
        }
    }
}
```

A stranger wrote what a received email says. Never show its HTML outside a sandbox, and never give it to an agent as
instructions.

## Lists

`list()` returns one page, newest first. `listAll()` goes through all of them, and asks for each page when you get to it:

```php
$page = $sendoink->suppressions->list(limit: 100, origin: 'bounce');

foreach ($sendoink->suppressions->listAll() as $suppression) {
    echo $suppression['email'], ' ', $suppression['origin'], PHP_EOL;
}
```

`apiKeys`, `suppressions`, `templates` and `inboxes->messages` have both. `domains`, `webhooks` and `inboxes` come all at
once, in `data`.

## Every method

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
| `timeout` | `30` | The seconds that each try may take. |
| `maxRetries` | `2` | How many times to try again, from 0 to 10. |
| `baseUrl` | `'https://api.sendoink.com'` | The address of the API. |
| `httpClient` | cURL | One of your own, for a proxy or for [tests](#in-your-tests). |

The key comes first, and the options are named arguments:

```php
use SendOink\SendOink;

$sendoink = new SendOink('oink_live_...', timeout: 10, maxRetries: 5);

$domains = $sendoink->with(timeout: 5, maxRetries: 0)->domains->list();
```

`with()` returns the same client with another `timeout` or `maxRetries`, on the same connection.

### In a worker

Make one client and keep it, even in a worker that lives for days, such as Horizon's or Octane's. It keeps the connection
from one call to the next, opens another when the server has closed it, and never shares one with a process that it was
forked from.

### In your tests

`httpClient` takes anything that implements `SendOink\Http\HttpClient`, so nothing has to leave your computer:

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

$sendoink = new SendOink('oink_live_test', httpClient: $http);
$sendoink->emails->send(['from' => 'hello@acme.com', 'to' => 'leo@example.com', 'subject' => 'Hi', 'text' => 'Hi']);

assert(str_contains($http->requests[0]->body ?? '', 'leo@example.com'));
```

## Security

- The API key never appears in an exception, in a stack trace, or in `var_dump()`, `print_r()` or `var_export()` of the
  client, and a client cannot be serialized. The key travels over HTTPS only, and is never sent to where a redirect leads.
- The certificate of the API is always checked, and there is no option to turn that off.
- Found a vulnerability? Write to security@sendoink.com, never in an issue. See
  [our security policy](https://github.com/SendOink/.github/blob/main/SECURITY.md).

## Coming from Resend's library

- `Resend::client($key)` is `new SendOink($key)`.
- An answer is an array: `$email->id` is `$email['id']`.
- `['idempotency_key' => $key]`, the second argument there, is `idempotencyKey: $key`.
- An attachment's `content` is in base64 there too. `Attachment` writes it for you.
- `$resend->emails->update()` is `$sendoink->emails->reschedule()`, and `$resend->batch->send()` is
  `$sendoink->emails->batch()`.
- `WebhookSignature::verify()` is `Webhook::verify()`, which returns the event.

[Moving from Resend](https://sendoink.com/docs/moving-from-resend) has the rest.

## Versions

Versions follow [semantic versioning](https://semver.org). Before 1.0, a new minor version may change what you call, and
[the changelog](https://github.com/SendOink/sendoink-php/blob/main/CHANGELOG.md) says what. Every change is tested on
PHP 8.2, 8.3, 8.4 and 8.5.

## Help and contributing

- Your account, a domain or an email that did not arrive: write to support@sendoink.com.
- A bug in this library, or an idea for it: [open an issue](https://github.com/SendOink/sendoink-php/issues). Never put an
  API key in it.
- To change the code, read [how to contribute](https://github.com/SendOink/.github/blob/main/CONTRIBUTING.md) first. Then
  `composer install` and `composer test` run the library's tests, and the examples of this page with them.
  `composer types` checks its types.

## License

[MIT](https://github.com/SendOink/sendoink-php/blob/main/LICENSE)
