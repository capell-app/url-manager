# Changelog

All notable changes to `capell-app/url-manager` will be documented in this file.

## Unreleased

- Lead redirect creation with permanent move, temporary move and gone outcomes, with advanced controls disclosed separately.
- Group CSV tools and require one upload, review, resolve and explicit apply journey using the existing typed import plan and digest.
- Retain site/language scope when editing, simplify the default table, and expose cache-refresh retry after a committed import.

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
