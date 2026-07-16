# URL Manager

<!-- prettier-ignore-start -->

## What it does for you

URL Manager keeps your links working. When a page moves or a URL changes, you send the old address to the new one with a redirect, so visitors and search engines always land in the right place. You can fix one link at a time or import many at once.

## Your screens

- **Redirects**: the list of redirects you have set up, including their match mode, status code, scope, priority, and active state.
- **404 opportunities**: pages visitors couldn't find, ready to redirect.
- **Import**: the tool for adding many redirects from a spreadsheet.

## What you can do

- Create an exact, prefix, or advanced regular-expression redirect from an old URL to a new one.
- Fix a link that moved.
- Preview and import many redirects from a CSV spreadsheet.
- Turn a 404 into a redirect.
- Mark a URL as permanently gone when it has no replacement.
- Export your redirects.

## Where to find it

Go to **URL Manager** in the admin to manage redirects and review 404s.

## Good to know

- Send an old URL to its new home with a **redirect**, so visitors don't hit an error. Choose 301, 302, 307, or 308 to match whether the move is permanent or temporary; use 410 only when the URL is intentionally gone and has no target.
- Use **Exact** for one URL, **Prefix** when a path and its descendants moved together, and **Regex** only for an advanced, well-tested pattern. The manager rejects invalid patterns, self-redirects, and resolvable redirect loops.
- Scope a rule to a site or language when the same old path has a different destination elsewhere. A matching site/language rule takes precedence over a global rule; priority resolves remaining overlaps. Inactive rules stay stored but do not serve visitors.
- Use **Preview import** before importing a CSV. The admin import uses the same validation and does not apply the batch while any row is invalid; download the template or export first to preserve the accepted columns.
- Page URL changes create a redirect automatically. When a parent path moves, the package can also create a prefix redirect for its children; review these generated rules after a structural move.
- Turn a **404 opportunity** into a redirect to recover lost visitors, or mark it ignored when it does not need a route. Redirect hit counts help you review which rules are still used.

---

For how to use URL Manager, see the [admin guide](admin-guide.md).
For developers: see the [README](../README.md).

<!-- prettier-ignore-end -->
