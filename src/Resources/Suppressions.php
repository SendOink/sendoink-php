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
 * The addresses that your team's emails no longer go to. `source_id` is the id of the email that put one there, if an email
 * did.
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
     * @param  ?int  $limit  How many a page has, from 1 to 100. 50 when null.
     * @param  ?string  $after  The id of the last item of a page, to get the page after it.
     * @param  ?string  $before  The id of the first item of a page, to get the page before it. Not together with `$after`.
     * @param  ?SuppressionOrigin  $origin  Only those with this origin.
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
     * Gives you every address, newest first, and requests each page only when you get to it. `$limit` is how many a page
     * has, not how many you get in all.
     *
     * @param  ?SuppressionOrigin  $origin  Only those with this origin.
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
     * Adds an address, and returns it. One that is already there is returned as it is.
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
     * Returns an address of the list, by the address itself or by its id. If it is not there, the call throws `not_found`.
     *
     * @return Suppression
     *
     * @throws SendOinkException
     */
    public function get(string $emailOrId): array
    {
        /** @var Suppression */
        return $this->transport->request('GET', Path::withEmailOrId('/suppressions/%s', $emailOrId), Answer::Item, true);
    }

    /**
     * Takes an address off the list, by the address itself or by its id. One that complained stays, and the call throws
     * `suppression_locked`.
     *
     * @return array{id: string, deleted: true}
     *
     * @throws SendOinkException
     */
    public function delete(string $emailOrId): array
    {
        /** @var array{id: string, deleted: true} */
        return $this->transport->request('DELETE', Path::withEmailOrId('/suppressions/%s', $emailOrId), Answer::Item, true);
    }
}
