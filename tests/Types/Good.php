<?php

/**
 * What PHPStan has to accept. Nothing here is run: `composer types` reads it with the library.
 */

declare(strict_types=1);

namespace SendOink\Tests\Types;

use SendOink\Attachment;
use SendOink\ErrorCode;
use SendOink\Exceptions\ApiException;
use SendOink\Exceptions\SendOinkException;
use SendOink\Exceptions\WebhookException;
use SendOink\Http\HttpClient;
use SendOink\Http\Request;
use SendOink\Http\Response;
use SendOink\SendOink;
use SendOink\Webhook;

function emails(SendOink $sendoink, \Stringable $view): string
{
    $sendoink->emails->send([
        'from' => 'Acme <hello@acme.com>',
        'to' => ['leo@example.com', 'Ana <ana@example.com>'],
        'cc' => null,
        'reply_to' => 'support@acme.com',
        'subject' => 'Your receipt',
        'html' => $view,
        'headers' => ['X-Entity-Ref-ID' => 'order-1042'],
        'tags' => [['name' => 'order', 'value' => '1042']],
        'attachments' => [Attachment::fromFile('invoice.pdf'), Attachment::fromBytes('hi', 'a.txt'), ['filename' => 'a.pdf', 'path' => 'https://acme.com/a.pdf']],
        'scheduled_at' => new \DateTimeImmutable('+1 day'),
    ], idempotencyKey: 'order-1042');

    $sendoink->emails->send(['to' => array_filter(['leo@example.com', '']), 'template' => ['id' => 'welcome', 'variables' => ['NAME' => 'Leo', 'TOTAL' => 19.9, 'NOTE' => null]]]);

    $accepted = $sendoink->emails->batch([['from' => 'a@acme.com', 'to' => 'b@example.com', 'subject' => 'One', 'text' => '1']]);

    foreach ($accepted['data'] as $email) {
        echo strtoupper($email['id']), $email['scheduled_at'] ?? 'now';
    }

    $email = $sendoink->emails->get('id');
    echo $email['test'] ?? false ? 'a test' : 'a real one';
    // Every status by its name, and no other: with one missing, PHPStan says that the match may find none.
    $isOver = match ($email['status']) {
        'scheduled', 'queued', 'sending', 'sent', 'delivery_delayed' => false,
        'delivered', 'bounced', 'complained', 'failed', 'suppressed', 'canceled' => true,
    };

    return $isOver ? implode(', ', $email['to']) : $sendoink->emails->reschedule('id', 'in 2 hours')['scheduled_at'];
}

function others(SendOink $sendoink): int
{
    $total = 0;

    foreach ($sendoink->suppressions->listAll(origin: 'bounce') as $place => $suppression) {
        $total += $place + strlen($suppression['email']);
    }

    foreach ($sendoink->inboxes->messages->listAll('inbox') as $message) {
        $full = $sendoink->inboxes->messages->get($message['inbox_id'], $message['id']);
        $total += strlen($full['text'] ?? '') + ([$message['is_parsed'], $full['is_parsed'], $full['is_truncated']] === [true, true, false] ? 1 : 0);

        foreach ($full['attachments'] as $attachment) {
            $total += strlen($sendoink->inboxes->messages->attachment($message['inbox_id'], $message['id'], $attachment['index']));
        }
    }

    $domain = $sendoink->domains->create(['name' => 'acme.com', 'open_tracking' => true]);

    foreach ($domain['records'] as $record) {
        echo $record['type'], $record['name'], $record['value'], $record['problem']['message'] ?? '';
    }

    $sendoink->templates->update('welcome', ['reply_to' => null, 'variables' => [['key' => 'NAME', 'type' => 'string', 'fallback_value' => 'there']]]);
    $sendoink->webhooks->replay('id', new \DateTime('-1 day'));
    echo $sendoink->with(timeout: 5, maxRetries: 0)->webhooks->create(['endpoint' => 'https://acme.com/hook', 'events' => ['email.bounced']])['signing_secret'];
    echo $sendoink->apiKeys->create(['name' => 'Server'])['token'];

    return $total;
}

function sandbox(SendOink $sendoink): string
{
    $sent = $sendoink->sandbox->emails->list(to: 'leo@example.com', subject: 'Your code', since: new \DateTime('-1 minute'))['data'][0] ?? null;

    foreach ($sendoink->sandbox->emails->listAll('leo@example.com', null, '2026-12-24T19:00:00Z', 10) as $place => $email) {
        $full = $sendoink->sandbox->emails->get($email['id']);
        echo $place + 1, $email['status'], implode(', ', $email['to']), $full['text'] ?? $full['html'] ?? '', $full['is_truncated'] ? '...' : '';

        foreach ($full['attachments'] as $attachment) {
            echo $attachment['filename'], strlen($sendoink->sandbox->emails->attachment($email['id'], $attachment['index']));
        }

        foreach ($full['events'] as $event) {
            // Every type by its name, as for the statuses.
            echo $event['occurred_at'], match ($event['type']) {
                'scheduled', 'canceled', 'sent', 'delivery_delayed', 'suppressed', 'failed' => '-',
                'delivered', 'bounced', 'complained', 'opened', 'clicked' => '+',
            };
        }
    }

    return $sendoink->sandbox->emails->raw($sent['id'] ?? 'id').$sendoink->sandbox->emails->clear()['deleted'];
}

function errors(SendOink $sendoink): ?string
{
    try {
        $sendoink->emails->send(['to' => 'leo@example.com', 'text' => 'Hi']);
    } catch (ApiException $exception) {
        return match ($exception->errorCode) {
            ErrorCode::RATE_LIMIT_EXCEEDED => "in {$exception->retryAfter} seconds",
            'a_code_of_next_year' => null,
            default => implode(' ', $exception->fields['to'] ?? []),
        };
    } catch (SendOinkException $exception) {
        return $exception->outcomeUnknown ? $exception->idempotencyKey : null;
    }

    return null;
}

/**
 * @param  iterable<string, list<string|null>>  $headers
 */
function webhooks(string $body, iterable $headers): string
{
    try {
        $event = Webhook::verify($body, $headers, 'whsec_x');
    } catch (WebhookException $exception) {
        return $exception->errorCode;
    }

    // By its type, PHPStan knows what is in it.
    return match ($event['type']) {
        'email.bounced' => $event['data']['bounce']['message'] ?? $event['data']['email_id'],
        'email.clicked' => $event['data']['click']['link'] ?? '',
        'email.received' => $event['data']['is_parsed'] === true ? $event['data']['inbox_id'] : '',
        'domain.updated' => $event['data']['records'][0]['name'] ?? $event['data']['name'],
        'suppression.added' => $event['data']['email'],
        default => $event['id'],
    };
}

/**
 * The two fields that an event may have, looked for in each type by itself: in one without them, PHPStan says that they are not
 * there.
 */
function isOfATest(string $body): bool
{
    $event = Webhook::verify($body, [], 'whsec_x');

    return match ($event['type']) {
        'email.scheduled' => $event['data']['test'] ?? false,
        'email.sent', 'email.delivered', 'email.delivery_delayed', 'email.complained' => $event['data']['test'] ?? false,
        'email.bounced' => $event['data']['test'] ?? false,
        'email.failed' => $event['data']['test'] ?? false,
        'email.suppressed' => $event['data']['test'] ?? false,
        'email.opened' => $event['data']['test'] ?? false,
        'email.clicked' => $event['data']['test'] ?? false,
        'email.received', 'domain.created', 'domain.updated', 'domain.deleted', 'suppression.added', 'suppression.removed' => false,
    };
}

function isTruncated(string $body): bool
{
    $event = Webhook::verify($body, [], 'whsec_x');

    return match ($event['type']) {
        'email.scheduled' => $event['data']['is_truncated'] ?? false,
        'email.sent', 'email.delivered', 'email.delivery_delayed', 'email.complained' => $event['data']['is_truncated'] ?? false,
        'email.bounced' => $event['data']['is_truncated'] ?? false,
        'email.failed' => $event['data']['is_truncated'] ?? false,
        'email.suppressed' => $event['data']['is_truncated'] ?? false,
        'email.opened' => $event['data']['is_truncated'] ?? false,
        'email.clicked' => $event['data']['is_truncated'] ?? false,
        'email.received' => $event['data']['is_truncated'] ?? false,
        'domain.created', 'domain.updated', 'domain.deleted' => $event['data']['is_truncated'] ?? false,
        'suppression.added', 'suppression.removed' => $event['data']['is_truncated'] ?? false,
    };
}

/**
 * Whoever takes a domain or an address as the API returns it takes the one of an event too.
 *
 * @phpstan-import-type DomainWithRecords from \SendOink\Resources\Domains
 * @phpstan-import-type Suppression from \SendOink\Resources\Suppressions
 */
final class Copies
{
    /** @var array<string, DomainWithRecords|Suppression> */
    private array $copies = [];

    public function keep(string $body): int
    {
        $event = Webhook::verify($body, [], 'whsec_x');

        match ($event['type']) {
            'domain.created', 'domain.updated', 'domain.deleted' => $this->domain($event['data']),
            'suppression.added', 'suppression.removed' => $this->suppression($event['data']),
            default => null,
        };

        return count($this->copies);
    }

    /** @param DomainWithRecords $domain */
    private function domain(array $domain): void
    {
        $this->copies[$domain['id']] = $domain;
    }

    /** @param Suppression $suppression */
    private function suppression(array $suppression): void
    {
        $this->copies[$suppression['id']] = $suppression;
    }
}

final class Recorded implements HttpClient
{
    /** @var list<Request> */
    public array $requests = [];

    public function send(Request $request): Response
    {
        $this->requests[] = $request;

        return new Response(200, ['Content-Type' => 'application/json'], '{"id":"1"}');
    }
}

echo (new SendOink('oink_live_x', 'https://api.sendoink.com', 10, 1, new Recorded))->with()->emails->send(['to' => 'a@example.com', 'text' => 'x'])['id'];
