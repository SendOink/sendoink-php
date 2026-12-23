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
 * `permission` may be `setup`, which is the key of an AI agent that is setting the team up, for an hour. `token_start` is the
 * first characters of a key, to tell keys apart.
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
     * Lists the active keys, newest first, a page at a time. Never the keys themselves.
     *
     * @param  ?int  $limit  How many a page has: 1 to 100, 50 when null.
     * @param  ?string  $after  The id of the last item of the page before.
     * @param  ?string  $before  The id of the first item of the page after. Not with $after.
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
     * Every active key, page after page.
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
     * Makes a key. The key itself is in `token`, this once. It may only send, unless `permission` is `full_access`; with a
     * `domain_id`, only from that domain.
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
     * Stops a key at once.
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
