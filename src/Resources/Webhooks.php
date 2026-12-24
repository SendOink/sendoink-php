<?php

declare(strict_types=1);

namespace SendOink\Resources;

use SendOink\Exceptions\SendOinkException;
use SendOink\Internal\Answer;
use SendOink\Internal\Body;
use SendOink\Internal\Path;
use SendOink\Internal\Transport;

/**
 * Your endpoints, which SendOink sends events to.
 *
 * `disabled_reason` says why SendOink disabled an endpoint, and is `null` if you did. `frozen_at` says since when one has
 * been past your plan's limits: it gets no events.
 *
 * @phpstan-type WebhookEventType 'email.scheduled'|'email.sent'|'email.delivered'|'email.delivery_delayed'|'email.bounced'|'email.complained'|'email.failed'|'email.suppressed'|'email.opened'|'email.clicked'|'email.received'|'domain.created'|'domain.updated'|'domain.deleted'|'suppression.added'|'suppression.removed'
 * @phpstan-type Webhook array{
 *     id: string,
 *     endpoint: string,
 *     events: list<WebhookEventType>,
 *     status: 'enabled'|'disabled',
 *     disabled_reason: 'failing'|'gone'|null,
 *     frozen_at: ?string,
 *     created_at: string,
 * }
 * @phpstan-type WebhookWithSecret array{
 *     id: string,
 *     endpoint: string,
 *     events: list<WebhookEventType>,
 *     status: 'enabled'|'disabled',
 *     disabled_reason: 'failing'|'gone'|null,
 *     frozen_at: ?string,
 *     created_at: string,
 *     signing_secret: string,
 * }
 */
final class Webhooks
{
    /** @internal */
    public function __construct(private readonly Transport $transport) {}

    /**
     * Lists every endpoint, newest first, without its signing secret.
     *
     * @return array{data: list<Webhook>}
     *
     * @throws SendOinkException
     */
    public function list(): array
    {
        /** @var array{data: list<Webhook>} */
        return $this->transport->request('GET', '/webhooks', Answer::Items, true);
    }

    /**
     * Adds an endpoint, at a public `https://` address, and returns it with its `signing_secret`, which
     * `SendOink\Webhook::verify()` checks each request with.
     *
     * @param  array{endpoint: string, events: array<int, WebhookEventType>}  $webhook
     * @return WebhookWithSecret
     *
     * @throws SendOinkException
     */
    public function create(array $webhook): array
    {
        /** @var WebhookWithSecret */
        return $this->transport->request('POST', '/webhooks', Answer::Item, false, Body::fields($webhook));
    }

    /**
     * Returns an endpoint, with its signing secret.
     *
     * @return WebhookWithSecret
     *
     * @throws SendOinkException
     */
    public function get(string $id): array
    {
        /** @var WebhookWithSecret */
        return $this->transport->request('GET', Path::to('/webhooks/%s', $id), Answer::Item, true);
    }

    /**
     * Changes the address, the events or the status of an endpoint.
     *
     * @param  array{endpoint?: string, events?: array<int, WebhookEventType>, status?: 'enabled'|'disabled'}  $changes
     * @return WebhookWithSecret
     *
     * @throws SendOinkException
     */
    public function update(string $id, array $changes): array
    {
        /** @var WebhookWithSecret */
        return $this->transport->request('PATCH', Path::to('/webhooks/%s', $id), Answer::Item, true, Body::fields($changes));
    }

    /**
     * Sends again the deliveries that failed in the last 7 days, or since a time within them: up to 1,000 a call, the oldest
     * first. While `has_more` is `true`, there are more: call it again. If `replayed` is 0 too, wait until some of them have
     * gone out.
     *
     * @return array{replayed: int, has_more: bool}
     *
     * @throws SendOinkException
     */
    public function replay(string $id, \DateTimeInterface|string|null $since = null): array
    {
        /** @var array{replayed: int, has_more: bool} */
        return $this->transport->request('POST', Path::to('/webhooks/%s/replay', $id), Answer::Object, false, Body::fields($since === null ? [] : ['since' => $since]));
    }

    /**
     * Gives an endpoint a new signing secret, and returns it. For 24 hours, the old one works too.
     *
     * @return WebhookWithSecret
     *
     * @throws SendOinkException
     */
    public function rotateSecret(string $id): array
    {
        // Never tried again in the dark: twice in a day, and the secret your server has stops working at once.
        /** @var WebhookWithSecret */
        return $this->transport->request('POST', Path::to('/webhooks/%s/rotate-secret', $id), Answer::Item, false);
    }

    /**
     * Deletes an endpoint, and its delivery log.
     *
     * @return array{id: string, deleted: true}
     *
     * @throws SendOinkException
     */
    public function delete(string $id): array
    {
        /** @var array{id: string, deleted: true} */
        return $this->transport->request('DELETE', Path::to('/webhooks/%s', $id), Answer::Item, true);
    }
}
