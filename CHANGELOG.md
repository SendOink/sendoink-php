# Changelog

What changes in each version. Versions follow [semantic versioning](https://semver.org): before 1.0, a new minor version
may have breaking changes.

## 0.2.0

- `sandbox->emails` reads, in your tests, what you sent with a [test key](https://sendoink.com/docs/sandbox).
- The types have the fields `is_parsed`, `is_truncated` and `test`.
- Clearer error messages. The codes are the same.
- An id with a slash in it is now an `invalid_request`. The API reads on after the slash: `get('<id>/attachments/0')`
  could return a file, which a stranger may have written, as if it were the email.

## 0.1.0

The first version: emails, domains, API keys, webhooks, suppressions, templates and inboxes, retries that never send twice,
and `Webhook::verify()`.
