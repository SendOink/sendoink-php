<?php

declare(strict_types=1);

namespace SendOink\Resources;

use SendOink\Exceptions\SendOinkException;
use SendOink\Internal\Answer;
use SendOink\Internal\Body;
use SendOink\Internal\Pages;
use SendOink\Internal\Path;
use SendOink\Internal\Transport;

/**
 * Your team's live API keys. Test keys are not among them: they are made and revoked in the dashboard, under Sandbox.
 *
 * `token_start` has the first characters of a key, to tell keys apart. A key whose `permission` is `setup` belongs to an AI
 * agent that is setting SendOink up for your team, and works for an hour.
 *
 * @phpstan-type ApiKey array{
 *     id: string,
 *     name: string,
 *     permission: 'full_access'|'sending_access'|'setup',
 *     domain_id: ?string,
 *     token_start: string,
 *     last_used_at: ?string,
 *     expires_at: ?string,
 *     created_at: string,
 * }
 * @phpstan-type CreatedApiKey array{
 *     id: string,
 *     name: string,
 *     permission: 'full_access'|'sending_access',
 *     domain_id: ?string,
 *     token_start: string,
 *     last_used_at: ?string,
 *     expires_at: ?string,
 *     created_at: string,
 *     token: string,
 * }
 */
final class ApiKeys
{
    /** @internal */
    public function __construct(private readonly Transport $transport) {}

    /**
     * Lists the active live keys, newest first, a page at a time. The keys themselves are never in it.
     *
     * @param  ?int  $limit  How many a page has, from 1 to 100. 50 when null.
     * @param  ?string  $after  The id of the last item of a page, to get the page after it.
     * @param  ?string  $before  The id of the first item of a page, to get the page before it. Not together with `$after`.
     * @return array{data: list<ApiKey>, has_more: bool}
     *
     * @throws SendOinkException
     */
    public function list(?int $limit = null, ?string $after = null, ?string $before = null): array
    {
        /** @var array{data: list<ApiKey>, has_more: bool} */
        return $this->transport->request('GET', Path::withQuery('/api-keys', ['limit' => $limit, 'after' => $after, 'before' => $before]), Answer::Page, true);
    }

    /**
     * Gives you every active live key, newest first, and requests each page only when you get to it. `$limit` is how many a
     * page has, not how many you get in all.
     *
     * @return \Generator<int, ApiKey, void, void>
     *
     * @throws SendOinkException
     */
    public function listAll(?int $limit = null, ?string $after = null): \Generator
    {
        /** @var \Generator<int, ApiKey, void, void> */
        return Pages::every($after, fn (?string $after): array => $this->list($limit, $after));
    }

    /**
     * Creates a key. The key itself is in `token`, and no other response has it. It can only send, unless `permission` is
     * `full_access`. With a `domain_id`, it can send only from that domain.
     *
     * @param  array{name: string, permission?: 'full_access'|'sending_access', domain_id?: string|null}  $key
     * @return CreatedApiKey
     *
     * @throws SendOinkException
     */
    public function create(array $key): array
    {
        /** @var CreatedApiKey */
        return $this->transport->request('POST', '/api-keys', Answer::Item, false, Body::fields($key));
    }

    /**
     * Revokes a key: it stops working at once.
     *
     * @return array{id: string, revoked: true}
     *
     * @throws SendOinkException
     */
    public function revoke(string $id): array
    {
        /** @var array{id: string, revoked: true} */
        return $this->transport->request('DELETE', Path::to('/api-keys/%s', $id), Answer::Item, true);
    }
}
