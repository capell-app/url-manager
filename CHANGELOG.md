# Changelog

All notable changes to `capell-app/url-manager` will be documented in this file.

## Unreleased

- When a language is deleted, an address that was not found keeps the redirect somebody made for it, and one that somebody ignored stays ignored. Before, it could be listed as open again.
- The page that says a page is gone for good is in the language of the site. Before, it was in the language of the installation.
- A page deleted in code, such as by undoing an import, no longer replaces a redirect that its address already has. A redirect to a page that is gone keeps that address, so it works again when the page comes back; it was saved without a target.
- Importing a redirect that already exists and leads to the same address uses it, instead of asking for a review.
- Changed redirects are cleared from the cache once the change is saved, so people who save pages at the same moment no longer wait for each other.
- With the Core release that shortens the admin menu, the Redirects screen of this extension is the one linked, not the one in Core. The redirects made when a page moves are one click away, under **Redirects from moved pages**.
- Bound 404 capture in the database: a capacity counter row claimed in the same transaction as each insert, and a unique index on non-null site/language scope keys, replace the cache lock. A database failure records nothing and keeps the visitor's 404.
- The SEO Suite broken-link import resolves each absolute link by its full origin and mounted path, so sites that share a host are told apart. A permanently deleted language moves its 404 opportunities onto the no-language scope and merges duplicates, and a full capacity counter is re-counted under its lock before a new URL is refused.
- The SEO Suite broken-link import records absolute links against the site that serves their domain, skips links to sites the actor does not manage, treats a site root as `/`, and skips and counts unreadable addresses instead of stopping.
- Lead redirect creation with permanent move, temporary move and gone outcomes, with advanced controls disclosed separately.
- Group CSV tools and require one upload, review, resolve and explicit apply journey using the existing typed import plan and digest.
- Retain site/language scope when editing, simplify the default table, and expose cache-refresh retry after a committed import.

### Upgrading: `BuildCanonicalUrlAction` is deprecated

`BuildCanonicalUrlAction` (manifest action `buildCanonicalUrl`) and the `capell-url-manager.canonical` config are deprecated and will be removed in the next major release. No public render reads them: a page's canonical link comes from the frontend head, and from SEO Suite when it is installed. They keep working until then. If you call the action directly, normalise URLs with your own policy, or read the page's canonical URL from its page URL record, before upgrading to the next major release.

### 2026-06-04

- Added URL Manager configuration for redirect status codes, absolute target host allowlists, regex limits, hit retention, 404 capture, and canonical URL policy.
- Normalized redirect match paths by lowercasing and stripping query strings while preserving query reattachment at response time.
- Added open-redirect host protection, regex source bounds, exact-loop detection, priority ordering, deferred hit recording, parent-move prefix redirects, canonical URL building, and redirect-hit pruning.
- Registered frontend 404 capture middleware through the Capell frontend middleware registry.
- Documented the new runtime behavior, config, canonical URL policy, 404 capture, and retention command.
- Added provider-level coverage proving the installed package wires frontend 404 capture middleware through the frontend middleware registry.

### 2026-06-03

- Rewrote the package and marketplace descriptions around recovering broken-link traffic, preserving moved page URLs, and editor-friendly redirect hygiene.
- Promoted the existing URL Manager PNG screenshots into `capell.json` marketplace media.
- Replaced the API-version-only health check with diagnostics for redirect tables, manifest-declared action classes, and provider/table metadata.
- Added tests for the health diagnostics and updated manifest copy/media expectations.
