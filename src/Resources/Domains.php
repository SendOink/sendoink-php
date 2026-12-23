<?php

declare(strict_types=1);

namespace SendOink\Resources;

use SendOink\Exceptions\SendOinkException;
use SendOink\Internal\Answer;
use SendOink\Internal\Body;
use SendOink\Internal\Path;
use SendOink\Internal\Transport;

/**
 * `frozen_at` is since when a domain is past your plan's limits and sends nothing. A record's `problem` is what is wrong with
 * it and how to put it right, and `found` what the last check saw in its place.
 *
 * @phpstan-type DomainStatus 'not_started'|'pending'|'verified'|'temporary_failure'|'failed'
 * @phpstan-type DomainRecord array{
 *     purpose: 'dkim'|'return_path'|'dmarc',
 *     type: 'TXT'|'CNAME',
 *     name: string,
 *     value: string,
 *     required: bool,
 *     status: 'not_started'|'pending'|'verified'|'failed',
 *     problem: array{code: 'missing'|'doubled_name'|'wrong_value'|'multiple_records'|'address_record'|'not_cname'|'wrong_target'|'verified_elsewhere'|'lookup_failed'|'under_review', message: string}|null,
 *     found: string|list<string>|null,
 *     last_checked_at: ?string,
 * }
 * @phpstan-type Domain array{
 *     id: string,
 *     name: string,
 *     status: DomainStatus,
 *     return_path: string,
 *     open_tracking: bool,
 *     click_tracking: bool,
 *     verified_at: ?string,
 *     last_checked_at: ?string,
 *     frozen_at: ?string,
 *     created_at: string,
 * }
 * @phpstan-type DomainWithRecords array{
 *     id: string,
 *     name: string,
 *     status: DomainStatus,
 *     return_path: string,
 *     open_tracking: bool,
 *     click_tracking: bool,
 *     verified_at: ?string,
 *     last_checked_at: ?string,
 *     frozen_at: ?string,
 *     created_at: string,
 *     records: list<DomainRecord>,
 * }
 */
final class Domains
{
    /** @internal */
    public function __construct(private readonly Transport $transport) {}

    /**
     * Lists every domain, newest first, without its records.
     *
     * @return array{data: list<Domain>}
     *
     * @throws SendOinkException
     */
    public function list(): array
    {
        /** @var array{data: list<Domain>} */
        return $this->transport->request('GET', '/domains', Answer::Items, true);
    }

    /**
     * Adds a domain. The answer has the records to publish. `return_path` is the label of one of them, `bounces` when left out.
     *
     * @param  array{name: string, return_path?: string|null, open_tracking?: bool, click_tracking?: bool}  $domain
     * @return DomainWithRecords
     *
     * @throws SendOinkException
     */
    public function create(array $domain): array
    {
        /** @var DomainWithRecords */
        return $this->transport->request('POST', '/domains', Answer::Item, false, Body::fields($domain));
    }

    /**
     * Reads a domain, its records and their problems.
     *
     * @return DomainWithRecords
     *
     * @throws SendOinkException
     */
    public function get(string $id): array
    {
        /** @var DomainWithRecords */
        return $this->transport->request('GET', Path::to('/domains/%s', $id), Answer::Item, true);
    }

    /**
     * Turns open and click tracking on or off, for the emails sent from then on.
     *
     * @param  array{open_tracking?: bool, click_tracking?: bool}  $changes
     * @return DomainWithRecords
     *
     * @throws SendOinkException
     */
    public function update(string $id, array $changes): array
    {
        /** @var DomainWithRecords */
        return $this->transport->request('PATCH', Path::to('/domains/%s', $id), Answer::Item, true, Body::fields($changes));
    }

    /**
     * Checks its DNS records now.
     *
     * @return DomainWithRecords
     *
     * @throws SendOinkException
     */
    public function verify(string $id): array
    {
        /** @var DomainWithRecords */
        return $this->transport->request('POST', Path::to('/domains/%s/verify', $id), Answer::Item, true);
    }

    /**
     * Gives the link that adds its records with one click, when its DNS provider can (`supported`). When it cannot, copy the
     * records by hand. Give the link only to whoever manages the domain's DNS.
     *
     * @return array{supported: bool, dns_provider: ?string, links: list<array{purpose: 'mail', url: string}>}
     *
     * @throws SendOinkException
     */
    public function connectLink(string $id): array
    {
        /** @var array{supported: bool, dns_provider: ?string, links: list<array{purpose: 'mail', url: string}>} */
        return $this->transport->request('GET', Path::to('/domains/%s/connect-link', $id), Answer::Object, true);
    }

    /**
     * Deletes a domain, and the API keys restricted to it.
     *
     * @return array{id: string, deleted: true}
     *
     * @throws SendOinkException
     */
    public function delete(string $id): array
    {
        /** @var array{id: string, deleted: true} */
        return $this->transport->request('DELETE', Path::to('/domains/%s', $id), Answer::Item, true);
    }
}
