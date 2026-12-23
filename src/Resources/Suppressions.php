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
 * The addresses your team's email no longer goes to. `source_id` is the email that put one there.
 *
 * @phpstan-type SuppressionOrigin 'bounce'|'complaint'|'manual'|'unsubscribe'
 * @phpstan-type Suppression array{id: string, email: string, origin: SuppressionOrigin, source_id: ?string, created_at: string}
 */
final class Suppressions
{
    /** @internal */
    public function __construct(private readonly Transport $transport) {}

    /**
     * Lists the addresses, newest first, a page at a time.
     *
     * @param  ?int  $limit  How many a page has: 1 to 100, 50 when null.
     * @param  ?string  $after  The id of the last item of the page before.
     * @param  ?string  $before  The id of the first item of the page after. Not with $after.
     * @param  ?SuppressionOrigin  $origin  Only those of one origin.
     * @return array{data: list<Suppression>, has_more: bool}
     *
     * @throws SendOinkException
     */
    public function list(?int $limit = null, ?string $after = null, ?string $before = null, ?string $origin = null): array
    {
        /** @var array{data: list<Suppression>, has_more: bool} */
        return $this->transport->request(
            'GET',
            Path::withQuery('/suppressions', ['limit' => $limit, 'after' => $after, 'before' => $before, 'origin' => $origin]),
            Answer::Page,
            true,
        );
    }

    /**
     * Every address, page after page.
     *
     * @param  ?SuppressionOrigin  $origin
     * @return \Generator<int, Suppression, void, void>
     *
     * @throws SendOinkException
     */
    public function listAll(?int $limit = null, ?string $after = null, ?string $origin = null): \Generator
    {
        /** @var \Generator<int, Suppression, void, void> */
        return Pages::every($after, fn (?string $after): array => $this->list($limit, $after, origin: $origin));
    }

    /**
     * Adds an address. One already there answers as it is.
     *
     * @param  array{email: string}  $address
     * @return Suppression
     *
     * @throws SendOinkException
     */
    public function create(array $address): array
    {
        /** @var Suppression */
        return $this->transport->request('POST', '/suppressions', Answer::Item, true, Body::fields($address));
    }

    /**
     * Looks an address up, by itself or by its id.
     *
     * @return Suppression
     *
     * @throws SendOinkException
     */
    public function get(string $emailOrId): array
    {
        /** @var Suppression */
        return $this->transport->request('GET', Path::to('/suppressions/%s', $emailOrId), Answer::Item, true);
    }

    /**
     * Takes an address off the list, by itself or by its id. One that complained stays: `suppression_locked`.
     *
     * @return array{id: string, deleted: true}
     *
     * @throws SendOinkException
     */
    public function delete(string $emailOrId): array
    {
        /** @var array{id: string, deleted: true} */
        return $this->transport->request('DELETE', Path::to('/suppressions/%s', $emailOrId), Answer::Item, true);
    }
}
