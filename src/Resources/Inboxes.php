<?php

declare(strict_types=1);

namespace SendOink\Resources;

use SendOink\Exceptions\SendOinkException;
use SendOink\Internal\Answer;
use SendOink\Internal\Body;
use SendOink\Internal\Path;
use SendOink\Internal\Transport;

/**
 * Addresses that receive mail for you.
 *
 * `username` is the part of the address before the @. `frozen_at` says since when an inbox has been past your plan's limits:
 * it neither sends nor receives. `paused_until` says until when it receives nothing, after far more mail than it can keep.
 *
 * @phpstan-type Inbox array{
 *     id: string,
 *     address: string,
 *     username: string,
 *     display_name: ?string,
 *     frozen_at: ?string,
 *     paused_until: ?string,
 *     created_at: string,
 * }
 */
final class Inboxes
{
    /** The emails that an inbox received. */
    public readonly InboxMessages $messages;

    /** @internal */
    public function __construct(private readonly Transport $transport)
    {
        $this->messages = new InboxMessages($transport);
    }

    /**
     * Lists every inbox, newest first.
     *
     * @return array{data: list<Inbox>}
     *
     * @throws SendOinkException
     */
    public function list(): array
    {
        /** @var array{data: list<Inbox>} */
        return $this->transport->request('GET', '/inboxes', Answer::Items, true);
    }

    /**
     * Creates an inbox, or brings back, empty, one that your team deleted. If you leave `username` out, SendOink makes one
     * up.
     *
     * @param  array{username?: string|null, display_name?: string|null}  $inbox
     * @return Inbox
     *
     * @throws SendOinkException
     */
    public function create(array $inbox = []): array
    {
        /** @var Inbox */
        return $this->transport->request('POST', '/inboxes', Answer::Item, false, Body::fields($inbox));
    }

    /**
     * Returns an inbox, without its emails.
     *
     * @return Inbox
     *
     * @throws SendOinkException
     */
    public function get(string $id): array
    {
        /** @var Inbox */
        return $this->transport->request('GET', Path::to('/inboxes/%s', $id), Answer::Item, true);
    }

    /**
     * Deletes an inbox, and all of its emails. The address stays your team's.
     *
     * @return array{id: string, deleted: true}
     *
     * @throws SendOinkException
     */
    public function delete(string $id): array
    {
        /** @var array{id: string, deleted: true} */
        return $this->transport->request('DELETE', Path::to('/inboxes/%s', $id), Answer::Item, true);
    }
}
