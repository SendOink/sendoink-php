<?php

declare(strict_types=1);

namespace SendOink\Resources;

use SendOink\Exceptions\SendOinkException;
use SendOink\Internal\Answer;
use SendOink\Internal\Body;
use SendOink\Internal\Path;
use SendOink\Internal\Transport;

/**
 * `username` is the address before the @. `frozen_at` is since when an inbox is past your plan's limits, and neither sends
 * nor receives; `paused_until` is until when it takes no mail, after far more of it than it can keep.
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
    /** The mail an inbox received. */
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
     * Makes an inbox, or brings back one your team deleted, empty. With no `username`, one is made up.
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
     * Deletes an inbox and all of its mail. The address stays your team's.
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
