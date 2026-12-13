# Changelog

All notable changes to this project are documented here. The format is
based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the
project follows [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- Integration suite in `tests/Integration` that runs the SQL repository
  and the flush lock against a real MySQL or MariaDB server, and skips
  without one: `composer test:integration`, set up as CONTRIBUTING.md
  describes (#6).

### Fixed

- Security: the endpoint can no longer be a loopback, private or
  reserved address. Such a setting, or `indexnow_batch_endpoint` filter
  result, falls back to the default with a warning; at send time a host
  name that resolves to one is refused and the rows stay queued; sends
  go through `wp_safe_remote_post()`. A local relay needs the new
  `INDEXNOW_BATCH_ALLOW_LOCAL_ENDPOINT` constant, which the settings
  screen cannot set (#21).
- Multisite: queue rows of a deleted site are now removed when the plugin
  was not loaded in the deleting request (active on that subsite but not
  network active, must-use or active on the main site). Any site where the
  plugin is active drops the rows of sites that no longer exist on its
  WP-Cron run or a `wp indexnow flush`, at most once a day, and at once
  when the plugin is activated. A failed site lookup never deletes rows.
  If the deleted site was the only one running the plugin and it is never
  activated again, the rows stay until uninstall (#5).
- README: the Composer install now works while the Packagist listing is
  pending. It adds the GitHub repository as a `vcs` source with
  `"no-api": true`, so no GitHub token is needed, and gives the steps that
  put the plugin in the site's plugins folder rather than `vendor/`:
  allowing and requiring `composer/installers`, and `installer-paths` when
  `composer.json` is not in the WordPress root (#8).
- `docs/PRD.md` describes the shipped behaviour: retry groups and the `failed` state for 400 and 422, the shared multisite table with `site_id`, the archive and key file directory filters, the self-check's caching and redirect rules, the extra run record fields and outcomes, the raw URLs a pause does not hold, the dry run's run record, the log size and pause settings, and the enqueue read in the performance budget.

### Changed

- `QueueRepository` has a new method, `siteIds()`. A custom implementation
  passed to `Plugin::useRepository()` must add it.

## [0.1.0] - 2026-11-14

### Added

- Queue on publish, scheduled publish and update, storing the post ID so the URL is recomputed at send time.
- Core exclusions: non-published statuses, passwords, revisions, autosaves, menu items, attachments (setting), non-viewable and unlisted post types.
- `indexnow_batch_should_submit` filter at enqueue and at flush, `indexnow_batch_urls` per batch; a throwing filter refuses its URL.
- URL rules: same host and home path, http or https, no fragment, at most 2,048 bytes; de-duplication by a normalised key.
- Resubmit interval, queue cap with eviction, maximum age.
- Scheduled flush with an atomic database lock, visibility and environment gates that keep the queue, send-time re-check with primed caches.
- Batches up to 10,000 URLs and 10 MB, at most a set number per run.
- Response handling: 200 and 202 sent; 429, 5xx and transport errors back off site-wide (`Retry-After` honoured); 403 holds until the key verifies; 400 and 422 batches halved and retried once, then marked failed; other codes give up after five attempts.
- Key generation, `INDEXNOW_BATCH_KEY`, rotation, key file served from PHP without rewrite rules, optional physical key file, self-check with a 24 hour cache.
- One run record per flush in a ring buffer of 200, an optional JSON-lines file, debug lines, and actions.
- `wp indexnow` commands: status, queue list/add/remove/clear, flush, key show/verify/rotate/write-file/remove-file, log, pause, resume.
- Settings, IndexNow status page with Verify key, Run now and Rotate key.
- Multisite: per-site key, host, schedule and rows in one shared table with a site column.
- Must-use mode, uninstall that removes everything the plugin created.

[Unreleased]: https://github.com/IndianOpinion/indexnow-batch/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/IndianOpinion/indexnow-batch/releases/tag/v0.1.0
