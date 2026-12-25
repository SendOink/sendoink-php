<?php

/**
 * What PHPStan has to refuse: something in each line that says so. TypesTest reads it, and nothing here is run.
 */

declare(strict_types=1);

namespace SendOink\Tests\Types;

use SendOink\SendOink;
use SendOink\Webhook;

/** @var SendOink $sendoink */
$sendoink->emails->send(['from' => 'a@acme.com', 'subject' => 'x', 'text' => 'x']); // refused: no `to`
$sendoink->emails->send(['to' => 42, 'text' => 'x']); // refused: an address that is a number
$sendoink->emails->send(['to' => ['leo@example.com' => 'Leo'], 'text' => 'x']); // refused: a name for a key
$sendoink->emails->send(['to' => 'a@example.com', 'tags' => ['order' => '1042']]); // refused: tags by their names
$sendoink->emails->send(['to' => 'a@example.com', 'attachments' => ['invoice.pdf']]); // refused: a path for an attachment
$sendoink->emails->send(['to' => 'a@example.com', 'scheduled_at' => 1798000000]); // refused: a time as a number
$sendoink->emails->send(['to' => 'a@example.com'], ['idempotency_key' => 'x']); // refused: Resend's options
$sendoink->emails->batch(['to' => 'a@example.com']); // refused: one email, and not a list
$sendoink->emails->reschedule('id', ['scheduled_at' => 'tomorrow']); // refused: an array for a time
$sendoink->apiKeys->create(['permission' => 'full_access']); // refused: no name
$sendoink->apiKeys->create(['name' => 'x', 'permission' => 'admin']); // refused: a permission there is not
$sendoink->webhooks->create(['endpoint' => 'https://acme.com', 'events' => ['email.lost']]); // refused: an event there is not
$sendoink->suppressions->list(origin: 'spam'); // refused: an origin there is not
$sendoink->inboxes->messages->attachment('inbox', 'message', 'invoice.pdf'); // refused: a name for a place
$sendoink->sandbox->emails->list(since: 1798000000); // refused: a time as a number
$sendoink->sandbox->emails->clear('id'); // refused: it deletes them all, whatever it is given
$sendoink->requests; // refused: a resource there is not
echo $sendoink->emails->get('id')['html']; // refused: the API never says what an email says
echo $sendoink->emails->get('id')['test']; // refused: only a test email has it
$email = $sendoink->emails->get('id');
echo array_key_exists('test', $email) && $email['test'] !== true; // refused: where it is, it is true
echo $sendoink->webhooks->list()['data'][0]['signing_secret']; // refused: lists have no secrets
echo $sendoink->sandbox->emails->list()['data'][0]['text']; // refused: lists do not say what an email says
echo $sendoink->sandbox->emails->get('id')['test'] === false; // refused: there it is always true
echo $sendoink->sandbox->emails->get('id')['id'] ?? ''; // refused: it is never null
echo $sendoink->sandbox->emails->clear()['deleted'] === '3'; // refused: how many there were is a number
echo $sendoink->domains->list()['has_more']; // refused: not a list in pages
echo $sendoink->apiKeys->list(limit: 'ten')['has_more']; // refused: a limit that is a text
echo strlen($sendoink->inboxes->messages->get('a', 'b')['text']); // refused: it may be null
echo $sendoink->inboxes->messages->get('a', 'b')['is_parsed'] ?? ''; // refused: it is never null
echo $sendoink->inboxes->messages->get('a', 'b')['is_truncated'] ?? ''; // refused: nor is this
echo $sendoink->inboxes->messages->get('a', 'b')['attachment_count'] === '1'; // refused: a number
echo implode(array_map(fn ($message) => $message['is_parsed'] ?? '', $sendoink->inboxes->messages->list('a')['data'])); // refused: in a list neither
echo $sendoink->webhooks->replay('id')['replayed'] === '2'; // refused: a number
$sendoink->emails = $sendoink->emails; // refused: read only
$sendoink->sandbox = $sendoink->sandbox; // refused: read only
$sendoink->sandbox->emails = $sendoink->sandbox->emails; // refused: read only
Webhook::verify('x', 'x', 'x'); // refused: headers that are a text
echo Webhook::verify('x', [], 'x')['data']['bounce']; // refused: not every event has it
echo Webhook::verify('x', [], 'x')['data']['is_truncated']; // refused: only an event that was cut has it
// In whatever event it is: were a single one to have a false or a null there, PHPStan would find nothing wrong here.
$data = Webhook::verify('x', [], 'x')['data'];
echo array_key_exists('is_truncated', $data) && $data['is_truncated'] !== true; // refused: where it is, it is true
echo array_key_exists('test', $data) && $data['test'] !== true; // refused: where it is, it is true
$event = Webhook::verify('x', [], 'x');
echo $event['type'] === 'email.received' ? $event['data']['is_parsed'] ?? '' : ''; // refused: it is never null
