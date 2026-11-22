# Redirects

<!-- prettier-ignore-start -->

Bookmarked addresses that have changed can still reach the right page. In Redirects you add a rule for where an old address should go, one at a time or from a CSV file. A rule can match one exact address, everything under a path, or a pattern, and send visitors on permanently or temporarily or mark the address as gone. A rule never overrides a page that exists.

After installing, run the database migrations, which create the storage for rules and visits. Keep the Laravel scheduler, the server's timer for repeating jobs, running to tidy old visit data every day.

Changing a page's web address adds a rule from the old address to the new one. Moving a parent page adds one for the pages beneath it. Automatic rules follow the page's own site, and a CSV file can name a site per rule. A rule you add in the form applies across all your sites. Anyone who can see Redirects sees every rule for every site and can export them, so give that permission only to those who look after every site.

Broken links lists addresses visitors reached that did not exist. Each shows its hits, the last page that linked to it and when it was last seen, with a button to turn it into a redirect.

- **Price and availability:** Check current availability and price on the [Capell Marketplace listing](https://capell.app/marketplace/extensions/url-manager).
- **Licence:** Check the licence terms on the [Capell Marketplace listing](https://capell.app/marketplace/extensions/url-manager).
- **Requires:** `PHP ^8.4`, `capell-app/admin ^1.0.78`, `capell-app/core ^1.0.79`, `lorisleiva/laravel-actions ^2.8`, `spatie/laravel-data ^4.5`.
- **Install:** `composer require capell-app/url-manager`.

## Quick Start

1. Install the package: `composer require capell-app/url-manager`.
2. Open the package admin surface at `/admin/url-manager/redirects` and confirm Redirects is available.

## For Developers

Redirect resolution, changed-URL handling, and opportunity conversion live in focused Actions with direct behaviour tests.

## Configure

- **Configuration files:** `config/capell-url-manager.php`.
- **Commands:** `php artisan url-manager:prune-hits`, `php artisan url-manager:reduce-referrers`.

## Limits And Pitfalls

- Install the required Capell packages at the versions in `composer.json`: `capell-app/admin ^1.0.78`, `capell-app/core ^1.0.79`.
- Run migrations before opening package resources or public routes.
- Keep the host Laravel scheduler running so package-registered schedules can execute: `url-manager:prune-hits (daily; package registered)`.
- Keep public Blade and cached HTML free of authoring markers, model IDs, permissions, signed editor URLs, and lazy database queries.

## Screens And Workflow

![Saved redirect rule in the installed Filament admin](docs/screenshots/installed-rule-created.png)

![CSV redirect import preview in the installed Filament admin](docs/screenshots/installed-csv-preview.png)

- Saved redirect rule in the installed Filament admin (admin).
- CSV redirect import preview in the installed Filament admin (admin).
- CSV redirects imported in the installed Filament admin (admin).
- Conflicting CSV redirect rejected in the installed Filament admin (admin).
- 404 opportunity converted to a redirect in the installed Filament admin (admin).
- Active redirect rule health in the installed Filament admin (admin).
- Public 410 Gone page (public).
- Create and edit redirect rule form (admin).
- Redirect import workflow (admin).
- Redirect export workflow (admin).
- Redirect health snapshot output (admin).
- Not-found opportunities table with Open, Ignored and Converted statuses (admin).
- Convert 404 opportunity to redirect action (admin).
- Redirect conflict validation error (admin).
- Public redirect and gone response output (public).
- Redirect rule created in the installed Filament admin with admin sidebar menu open (admin).

## Install Impact

- Required packages: `capell-app/admin`, `capell-app/core`.
- Admin navigation: declares `admin-page: NotFoundOpportunitiesPageContribution`, `admin-page: RedirectRulesPageContribution`; each Filament page or resource controls its own navigation visibility.
- Admin/editor extensions: none declared.
- Permissions: `View:RedirectRulesPage`, `Manage:RedirectRules`, `View:NotFoundOpportunitiesPage`, `Manage:NotFoundOpportunities`.
- Public routes: none declared.
- Database changes: package migrations are declared.
- Config: `config/capell-url-manager.php`.
- Settings: no package settings declared.
- Queues or schedules: scheduled commands `url-manager:prune-hits (daily; package registered)`.
- Cache tags: none declared.
- Commands: `url-manager:prune-hits`, `url-manager:reduce-referrers`.

## Troubleshooting

| Symptom | Likely cause | Check | Fix |
| --- | --- | --- | --- |
| Package surface is missing after install | Provider or manifest is not loaded | Confirm `capell.json`, package `composer.json`, and provider registration | Reinstall the package, refresh Composer autoload, and clear host caches |
| Admin screen or command fails on missing table | Package migrations have not run | Check the tables listed in `Data Model` | Run host migrations and rerun the focused package test |
| Background work does not run | Queue worker or declared schedule is not active | Check the jobs and scheduled commands listed in `Technical Shape` | Start the queue worker or host scheduler, then run the focused command or package test |
| Public output leaks unexpected state | Render data, cache variation, or authoring boundary has regressed | Check public Blade, cache tags, and public-output safety tests | Move data loading out of Blade and rerun the package public-output tests |

## Upgrading

Read [CHANGELOG.md](CHANGELOG.md) before upgrading.

### Unreleased: Upgrading: `BuildCanonicalUrlAction` is deprecated

`BuildCanonicalUrlAction` (manifest action `buildCanonicalUrl`) and the `capell-url-manager.canonical` config are deprecated and will be removed in the next major release. No public render reads them: a page's canonical link comes from the frontend head, and from SEO Suite when it is installed. They keep working until then. If you call the action directly, normalise URLs with your own policy, or read the page's canonical URL from its page URL record, before upgrading to the next major release.

## Next Steps

- [Package docs](docs/README.md)
- [Overview](docs/overview.md)
- [Worked extension examples](docs/extension-contracts.md)
- [Admin guide](docs/admin-guide.md)
- Configuration files: [`config/capell-url-manager.php`](config/capell-url-manager.php).
- [Troubleshooting](#troubleshooting)
- [Developer reference](docs/reference.md)
- [Marketplace assets](docs/assets/marketplace/)
- [Capell content language plan](../../docs/CONTENT_LANGUAGE_PLAN.md)
- [Capell documentation design system](../../docs/DESIGN_SYSTEM.md)
- [Capell and package ERD notes](../../docs/erd/capell-and-package-erds.md)
- Related packages: [Migration Assistant](../migration-assistant/README.md), [SEO Checks](../seo-suite/README.md), [Site Discovery](../site-discovery/README.md), [WordPress Importer](../wordpress-importer/README.md).

<!-- prettier-ignore-end -->
