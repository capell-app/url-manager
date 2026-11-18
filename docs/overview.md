# Redirects

<!-- prettier-ignore-start -->

Bookmarked addresses that have changed can still reach the right page. In Redirects you add a rule for where an old address should go, one at a time or from a CSV file. A rule can match one exact address, everything under a path, or a pattern, and send visitors on permanently or temporarily or mark the address as gone. A rule never overrides a page that exists.

After installing, run the database migrations, which create the storage for rules and visits. Keep the Laravel scheduler, the server's timer for repeating jobs, running to tidy old visit data every day.

Changing a page's web address adds a rule from the old address to the new one. Moving a parent page adds one for the pages beneath it. Automatic rules follow the page's own site, and a CSV file can name a site per rule. A rule you add in the form applies across all your sites. Anyone who can see Redirects sees every rule for every site and can export them, so give that permission only to those who look after every site.

Broken links lists addresses visitors reached that did not exist. Each shows its hits, the last page that linked to it and when it was last seen, with a button to turn it into a redirect.

## What it does for you

Redirects keeps your links working. When a page moves or a URL changes, you send the old address to the new one with a redirect, so visitors and search engines always land in the right place. You can fix one link at a time or import many at once.

## Your screens

- **Redirects**: the list of redirects you have set up, including their match mode, status code, scope, priority, and active state.
- **Broken links**: pages visitors couldn't find, ready to redirect.
- **Import**: the tool for adding many redirects from a spreadsheet.

## What you can do

- Create an exact, prefix, or advanced regular-expression redirect from an old URL to a new one.
- Fix a link that moved.
- Preview and import many redirects from a CSV spreadsheet.
- Turn a 404 into a redirect.
- Mark a URL as permanently gone when it has no replacement.
- Export your redirects.

## Where to find it

Go to **Redirects** in the admin to manage redirects and review 404s.

## Access and data visibility

- `View:RedirectRulesPage` opens the redirect list and allows CSV export and template download. `Manage:RedirectRules` also opens the page and permits create, edit, import, activate, disable, and delete actions.
- `View:NotFoundOpportunitiesPage` opens the 404 list. `Manage:NotFoundOpportunities` permits conversion, ignore, and reopen actions. Converting an opportunity creates a redirect even if the operator does not also have `Manage:RedirectRules`, so grant this permission only to people trusted to change public routing.
- Neither table applies an operator site scope: both query installation-wide records, including global rules and records assigned to every site and language. The redirect export is installation-wide too. Do not grant either view permission to a site-limited operator who must not see other sites' paths.

## Build and test a rule

1. Choose the narrowest match type and, where needed, its site and language scope.
2. Choose the status code and target. Absolute targets are limited to the application's host and any developer-configured allowlist; a disallowed external host is rejected again after regex substitution at request time.
3. Decide whether to **Preserve query**. This is enabled by default and appends the request's original query string when the target has no query of its own. Turn it off when old links may contain tokens, personal data, or tracking parameters that must not reach the destination.
4. Test the old URL on the intended site and language, including a representative query string. Then check the rule's hit count and last-hit time.

Exact and prefix sources are normalised to a lowercase path without a trailing slash or query string. Regex rules also run against that normalised path, not the raw URL. This means case-only or query-only variants share a rule.

## Import safely

1. Download the template or export the current rules. Use `true` or `false` for **preserve_query**, and keep the supplied column names.
2. Upload a CSV of at most 2 MB or paste its contents, then run **Preview import**.
3. Correct every reported row. The admin does not start the import while preview validation finds an invalid row.
4. Re-upload or paste the corrected CSV for **Import redirects**. Uploaded files are bound to the current operator session, consumed once, and deleted after preview or import.
5. Check the imported and skipped counts, then export the rules again for a recovery record.

The [admin guide](admin-guide.md#how-to-import-many-redirects-at-once) provides a concrete
three-row CSV containing a permanent exact redirect, a permanent prefix
redirect, and a 410 Gone rule. The 410 row deliberately leaves `target_url`
empty because the retired campaign has no replacement.

Matching source, site, language, and match-type values update the existing rule rather than creating a duplicate. The reviewed import plan is verified again when it is applied, and all valid rows are written in one database transaction. If validation becomes stale or any write fails, none of that plan is applied.

## 404 capture and retention

Frontend 404 responses are grouped by normalised path unless capture is disabled. Admin, Livewire, debug, clockwork, and storage path prefixes are ignored by default. A managed 410 response is served before 404 capture, so it records a redirect hit rather than creating a 404 opportunity.

Recording is bounded so scanner traffic cannot fill the table. One client address records at most 30 misses a minute (`not_found.max_recordings_per_client_per_minute`); further misses still return 404 but are not counted, and only a hash of the address is used for the limit. At most 10,000 distinct URLs are tracked (`not_found.max_tracked_urls`); once full, URLs already listed keep counting and new ones are dropped until pruning frees space. The limit is held in the database: each new URL claims a slot on a counter row in the same transaction as its insert, so concurrent misses cannot exceed it, and a unique index on the site, language and URL (with 0 standing for no site or language) means the same URL is never stored twice. Repeat misses are counted with one atomic update, so concurrent visits are never lost. If the database fails while a miss is recorded, the visitor still gets the ordinary 404 and nothing is stored.

The SEO Checks broken-link import records each link against the site it points at: a relative link belongs to the linking page's site, and an absolute link to the site that serves its domain. A link to a site you do not manage is skipped, as is an address that cannot be read as a page path (a link to a site's root is its home page, `/`); the result notification counts both.

When SEO Checks is installed, **Import broken links from SEO Checks** on the 404 list adds links on this site that SEO Checks saw returning an error. Links to other websites are skipped, each link is scoped to the site of the page that contains it, and running the import again does not change hit counts. It requires `Manage:NotFoundOpportunities`.

Redirect hit rows retain the normalised request path and the referring page in plaintext; IP address and user-agent values are stored as SHA-256 hashes. A 404 opportunity stores its path, context and the most recent referring page in plaintext. Both kinds of record reduce a referrer to its scheme, host, port and path: query strings, fragments, credentials and `;parameter` segments are never stored, and a value that is not a valid http(s) URL is discarded. The path is kept because it identifies the referring page, so a page whose own path embeds a secret in a plain segment would be stored as it is. Query strings are removed from the managed source path. Treat these records as browsing data and restrict database, backup, and admin access accordingly.

Upgrading: ask your deployment operator to complete the [referrer reduction procedure](referrer-upgrade.md) after the release has fully switched. Older release code can still write raw referrers while deployment is in progress. The reduction is idempotent and safe while the site is serving.

The maintenance command `url-manager:prune-hits` removes both old redirect-hit rows and old broken-link records. Their default retention windows are 365 and 180 days respectively; `--days` applies one override to both. Pruning hit rows does not reset the cumulative hit count or last-hit time shown on the redirect rule.

The package registers `url-manager:prune-hits` with Laravel's runtime schedule to run daily without overlapping. Operations only need to keep Laravel's scheduler running; no separate Redirects cron entry is required.

## Good to know

- Send an old URL to its new home with a **redirect**, so visitors don't hit an error. Choose 301, 302, 307, or 308 to match whether the move is permanent or temporary; use 410 only when the URL is intentionally gone and has no target.
- Use **Exact** for one URL, **Prefix** when a path and its descendants moved together, and **Regex** only for an advanced, well-tested pattern. The manager rejects invalid patterns, self-redirects, and resolvable redirect loops.
- Scope a rule to a site or language when the same old path has a different destination elsewhere. A matching site/language rule takes precedence over a global rule; priority resolves remaining overlaps. Inactive rules stay stored but do not serve visitors.
- Use **Preview import** before importing a CSV. The admin import uses the same rule validation and does not start while any preview row is invalid.
- Page URL changes create a redirect automatically. When a parent path moves, the package can also create a prefix redirect for its children; review these generated rules after a structural move.
- Turn a **broken link** into a redirect to recover lost visitors, or mark it ignored when it does not need a route. Redirect hit counts help you review which rules are still used.
- Redirect-hit writes happen after the response by default. If operations enable queued hit recording, a working queue worker becomes required for hit rows and counters to update.

---

For how to use Redirects, see the [admin guide](admin-guide.md).
For developers: see the [README](../README.md).

<!-- prettier-ignore-end -->
