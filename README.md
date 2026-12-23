# SendOink for PHP

The official library for [SendOink](https://sendoink.com), the email API for developers and AI agents.

```sh
composer require sendoink/sendoink
```

It needs PHP 8.2 or later with cURL, and brings no other package with it.

## Send an email

```php
use SendOink\SendOink;

$sendoink = new SendOink('oink_live_...');

$email = $sendoink->emails->send([
    'from' => 'Acme <hello@acme.com>',
    'to' => 'leo@example.com',
    'subject' => 'Your receipt',
    'html' => '<p>Thanks for your order, Leo.</p>',
]);

echo $email['id'];
```

You need [a verified domain](https://sendoink.com/docs/domains) and
[an API key](https://sendoink.com/docs/authentication). Without a key in the code, the library reads `SENDOINK_API_KEY`:
`new SendOink()`.

What you send and what you get are arrays, with the names of [the API's documentation](https://sendoink.com/docs/api). They
are written down as types that PHPStan and your editor read. The library's own options, such as `idempotencyKey`, are named
arguments.

### Attachments, tags and a time to send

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

`scheduled_at` takes a `DateTimeInterface` too. While an email is sent, its files take about three times their size in
memory. SendOink fetches the ones you give by `path`, so those take none.

### Many at once, and from a template

```php
$batch = $sendoink->emails->batch([
    ['from' => 'Acme <hello@acme.com>', 'to' => 'leo@example.com', 'subject' => 'Hello, Leo', 'text' => 'Welcome.'],
    ['to' => 'ana@example.com', 'template' => ['id' => 'welcome', 'variables' => ['NAME' => 'Ana']]],
]);

foreach ($batch['data'] as $email) {
    echo $email['id'], PHP_EOL;
}
```

A batch has up to 100 emails, accepted all together or not at all.

### Follow, move or cancel it

```php
$email = $sendoink->emails->send(['to' => 'leo@example.com', 'template' => ['id' => 'welcome'], 'scheduled_at' => 'in 2 hours']);

$sendoink->emails->reschedule($email['id'], new DateTimeImmutable('+3 days'));
$sendoink->emails->cancel($email['id']);

echo $sendoink->emails->get($email['id'])['status'];
```

An email that was accepted is not delivered yet. `get()` says where it stands, and needs a key with full access;
[webhooks](#webhooks) tell you by themselves.

## Errors

Every method throws a `SendOinkException` when something goes wrong.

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

Its class says whose turn it is, in `SendOink\Exceptions`:

| Class | When |
|---|---|
| `ApiException` | The API refused the request, and says why. |
| `TransportException` | No answer of the API's came back. |
| `InvalidCallException` | The call or the client's settings are wrong, and nothing was sent. |
| `WebhookException` | A request is not a webhook of SendOink's. |

And its properties say the rest:

| Property | What it has |
|---|---|
| `errorCode` | What went wrong: [one of the API's codes](https://sendoink.com/docs/errors), or one of the library's own. All are in `SendOink\ErrorCode`. |
| `getMessage()` | The same, for a person to read. |
| `status` | The HTTP status, when an answer came. `getCode()` has it too. |
| `fields` | With `validation_error`: each field, and what is wrong with it. |
| `retryAfter` | The seconds to wait, when the API said how many. |
| `idempotencyKey` | The key the email was sent with. |
| `outcomeUnknown` | `true` when it may have been done all the same: a try got no answer, a 5xx or one that cannot be read, and no later one was accepted. |

## Retries

A call that fails for a moment (no connection, no answer in time or none that can be read, a 5xx, too many requests) is
tried again up to twice, after a pause that grows, or the one the API asks for. Any other refusal is thrown at once, and so
is a wait of more than 30 seconds or a spent quota.

**Trying again never sends an email twice.** Each send carries an [idempotency key](https://sendoink.com/docs/idempotency),
the same in all of its tries. Give one of your own when your code may run twice, as a queued job does. It holds for 30 days,
as long as SendOink keeps the email: after that, the same key sends again.

```php
$sendoink->emails->send(
    ['from' => 'Acme <hello@acme.com>', 'to' => 'leo@example.com', 'subject' => 'Your receipt', 'text' => 'Thanks.'],
    idempotencyKey: 'order-1042-receipt',
);
```

**After any error of a send, sending it again with the exception's `idempotencyKey` within those days is safe, and it is the
only safe way.** The error is of the last try alone: a `rate_limit_exceeded` may come after a try whose answer was lost, and
that one may have sent the email. `outcomeUnknown` is `true` then.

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

The key goes beside the email and not in it, where it is refused.

What would do more when done twice, such as making an API key or rotating a secret, is tried again only when the first try
certainly did nothing: it never left, or got a 429. When its `outcomeUnknown` is `true`, look at what is there before you do
it again. A delete that is tried again may end in `not_found`: the first try had done it.

### How long a call may take

Each try has 30 seconds, so a call that is tried again may take a minute and a half, and more when the API asks to wait. Where
somebody waits for the page, ask for less. In a queue, give the job more time than that, or ask for less there too:

```php
$sendoink->with(timeout: 5, maxRetries: 0)->emails->send($email, idempotencyKey: 'order-1042-receipt');
```

## Webhooks

Check each request before you trust it. Pass the body as it arrived, before anything decodes it:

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

    // A secret that is missing or is not one is a mistake here. Anything else is a request SendOink did not make.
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

It checks the signature in constant time, refuses a request more than 5 minutes away from now, and takes either secret
during a rotation.

The same event may come more than once, with the same `$event['id']`. Keep the ids of those you have handled, and pass over
one that comes again. The id is part of what was signed.

## Lists

`list()` gives a page, newest first. `listAll()` goes through every page, and asks for each one as you get there:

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

```php
$domain = $sendoink->domains->create(['name' => 'acme.com']);

foreach ($domain['records'] as $record) {
    echo $record['type'], ' ', $record['name'], ' ', $record['value'], PHP_EOL;
}

$sendoink->domains->verify($domain['id']);
```

```php
$twoDaysAgo = time() - 2 * 86_400;

foreach ($sendoink->inboxes->list()['data'] as $inbox) {
    foreach ($sendoink->inboxes->messages->listAll($inbox['id']) as $message) {
        // Newest first. Run every day or more often, an earlier run answered what is older than this.
        if (strtotime($message['received_at']) < $twoDaysAgo) {
            break;
        }

        // Who answers us may be a program too, and two programs that answer each other never stop.
        if (preg_match('/\bre:/i', $message['subject'] ?? '')) {
            continue;
        }

        if ($message['is_sender_verified'] && ! $message['is_spam']) {
            // What two runs see is answered once, by its key. SendOink remembers a key for 30 days.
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

What a received email says was written by a stranger: never show its HTML outside a sandbox, nor hand it to an agent as
instructions.

## Options

```php
use SendOink\SendOink;

$sendoink = new SendOink(
    'oink_live_...',
    baseUrl: 'https://api.sendoink.com',
    timeout: 10, // seconds for each try; 30 by default
    maxRetries: 5, // 0 to 10; 2 by default
);
```

`with(timeout: ..., maxRetries: ...)` gives the same client with others, on the same connection.

Make one client and keep it, also in a worker that lives for days, such as Horizon's or Octane's. It keeps the connection
from one call to the next, opens another when the server closed it, and never shares one with a process it was forked from.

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

## Laravel

Put the key and the webhooks' secret in `config/services.php`:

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

To send your Mailables and notifications through SendOink, see [the guide for Laravel](https://sendoink.com/docs/laravel).

## Security

- The key shows in no exception, stack trace, `var_dump()`, `print_r()` or `var_export()` of the client, and a client cannot
  be serialized. It goes over HTTPS alone, and never to where a redirect leads.
- The certificate of the API is always checked, and there is no option to turn that off.
- Found a flaw? Write to security@sendoink.com.

## Coming from Resend's library

- `Resend::client($key)` is `new SendOink($key)`.
- An answer is an array: `$email->id` is `$email['id']`.
- `['idempotency_key' => $key]`, the second argument there, is `idempotencyKey: $key`.
- `$resend->batch->send()` is `$sendoink->emails->batch()`, and `$resend->emails->update()` is
  `$sendoink->emails->reschedule()`.
- An attachment's `content` is in base64 there too. `Attachment` writes it for you.
- `WebhookSignature::verify()` is `Webhook::verify()`, which gives the event back.

The rest is in [Moving from Resend](https://sendoink.com/docs/moving-from-resend).

## License

[MIT](LICENSE)
