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
 * A template has a draft, which these methods change, and a published version, which emails are made from. In its content,
 * `{{NAME}}` shows a value as text, and `{{{NAME}}}` puts it in as it is, HTML included.
 *
 * @phpstan-type TemplateVariable array{key: string, type: 'string'|'number', fallback_value: string|int|float|null}
 * @phpstan-type Template array{
 *     id: string,
 *     name: string,
 *     alias: ?string,
 *     status: 'draft'|'published',
 *     has_unpublished_versions: bool,
 *     published_at: ?string,
 *     created_at: string,
 *     updated_at: string,
 * }
 * @phpstan-type TemplateWithContent array{
 *     id: string,
 *     name: string,
 *     alias: ?string,
 *     status: 'draft'|'published',
 *     has_unpublished_versions: bool,
 *     published_at: ?string,
 *     created_at: string,
 *     updated_at: string,
 *     from: ?string,
 *     subject: ?string,
 *     reply_to: list<string>,
 *     html: ?string,
 *     text: ?string,
 *     variables: list<TemplateVariable>,
 * }
 * @phpstan-type NewTemplateVariable array{key: string, type?: 'string'|'number', fallback_value?: string|int|float|null}
 * @phpstan-type TemplateChanges array{
 *     name?: string,
 *     alias?: ?string,
 *     from?: ?string,
 *     subject?: ?string,
 *     reply_to?: string|array<int, string>|null,
 *     html?: string|\Stringable|null,
 *     text?: string|\Stringable|null,
 *     variables?: array<int, NewTemplateVariable>|null,
 * }
 * @phpstan-type NewTemplate array{
 *     name: string,
 *     alias?: ?string,
 *     from?: ?string,
 *     subject?: ?string,
 *     reply_to?: string|array<int, string>|null,
 *     html?: string|\Stringable|null,
 *     text?: string|\Stringable|null,
 *     variables?: array<int, NewTemplateVariable>|null,
 * }
 */
final class Templates
{
    /** @internal */
    public function __construct(private readonly Transport $transport) {}

    /**
     * Lists the templates, newest first, a page at a time, without their content.
     *
     * @param  ?int  $limit  How many a page has, from 1 to 100. 50 when null.
     * @param  ?string  $after  The id of the last item of a page, to get the page after it.
     * @param  ?string  $before  The id of the first item of a page, to get the page before it. Not together with `$after`.
     * @return array{data: list<Template>, has_more: bool}
     *
     * @throws SendOinkException
     */
    public function list(?int $limit = null, ?string $after = null, ?string $before = null): array
    {
        /** @var array{data: list<Template>, has_more: bool} */
        return $this->transport->request('GET', Path::withQuery('/templates', ['limit' => $limit, 'after' => $after, 'before' => $before]), Answer::Page, true);
    }

    /**
     * Gives you every template, newest first, and requests each page only when you get to it. `$limit` is how many a page
     * has, not how many you get in all.
     *
     * @return \Generator<int, Template, void, void>
     *
     * @throws SendOinkException
     */
    public function listAll(?int $limit = null, ?string $after = null): \Generator
    {
        /** @var \Generator<int, Template, void, void> */
        return Pages::every($after, fn (?string $after): array => $this->list($limit, $after));
    }

    /**
     * Creates a template, as a draft: publish it before you send with it.
     *
     * @param  NewTemplate  $template
     * @return TemplateWithContent
     *
     * @throws SendOinkException
     */
    public function create(array $template): array
    {
        /** @var TemplateWithContent */
        return $this->transport->request('POST', '/templates', Answer::Item, false, Body::fields($template));
    }

    /**
     * Returns a template, by its id or its alias, with the content of its draft.
     *
     * @return TemplateWithContent
     *
     * @throws SendOinkException
     */
    public function get(string $idOrAlias): array
    {
        /** @var TemplateWithContent */
        return $this->transport->request('GET', Path::to('/templates/%s', $idOrAlias), Answer::Item, true);
    }

    /**
     * Changes the draft of a template. Its name and its alias change at once. `null` empties a field, and `variables`
     * replaces the whole list.
     *
     * @param  TemplateChanges  $changes
     * @return TemplateWithContent
     *
     * @throws SendOinkException
     */
    public function update(string $idOrAlias, array $changes): array
    {
        /** @var TemplateWithContent */
        return $this->transport->request('PATCH', Path::to('/templates/%s', $idOrAlias), Answer::Item, true, Body::fields($changes));
    }

    /**
     * Publishes the draft: from then on, emails are made from it.
     *
     * @return TemplateWithContent
     *
     * @throws SendOinkException
     */
    public function publish(string $idOrAlias): array
    {
        /** @var TemplateWithContent */
        return $this->transport->request('POST', Path::to('/templates/%s/publish', $idOrAlias), Answer::Item, true);
    }

    /**
     * Copies a template into a new one, which is a draft and has no alias.
     *
     * @return TemplateWithContent
     *
     * @throws SendOinkException
     */
    public function duplicate(string $idOrAlias): array
    {
        /** @var TemplateWithContent */
        return $this->transport->request('POST', Path::to('/templates/%s/duplicate', $idOrAlias), Answer::Item, false);
    }

    /**
     * Deletes a template. Emails that were already made from it do not change.
     *
     * @return array{id: string, deleted: true}
     *
     * @throws SendOinkException
     */
    public function delete(string $idOrAlias): array
    {
        /** @var array{id: string, deleted: true} */
        return $this->transport->request('DELETE', Path::to('/templates/%s', $idOrAlias), Answer::Item, true);
    }
}
