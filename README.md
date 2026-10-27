# URL Manager

<!-- prettier-ignore-start -->

## What This Plugin Adds

URL Manager is an **Available**, **Schema-owning** Capell package in the **Capell Search & SEO** product group. It ships as `capell-app/url-manager` and extends these surfaces: admin, frontend.

URL Manager adds redirect rules, redirect-hit records, and not-found opportunities to Capell. It can resolve redirects, preserve changed URLs, serve gone responses, and convert observed misses into managed rules.

Administrators manage redirects and review not-found paths in Filament, while frontend middleware applies gone rules and records eligible misses.

Status details:

- Status: Available
- Tier: premium
- Bundle: search-seo
- Composer package: `capell-app/url-manager`
- Namespace: `Capell\UrlManager`
- Theme key: not applicable

## Why It Matters

**For developers:** Redirect resolution, changed-URL handling, and opportunity conversion live in focused Actions with direct behavior tests.

**For teams:** Site teams can preserve useful old links and turn real 404 traffic into deliberate redirect decisions.

## Screens And Workflow

Screenshot contract: `docs/screenshots.json`.

![Saved redirect rule in the installed Filament admin](docs/screenshots/installed-rule-created.png)

![CSV redirect import preview in the installed Filament admin](docs/screenshots/installed-csv-preview.png)

- Saved redirect rule in the installed Filament admin (admin, required authentic evidence).
- CSV redirect import preview in the installed Filament admin (admin, required authentic evidence).
- CSV redirects imported in the installed Filament admin (admin, required authentic evidence).
- Conflicting CSV redirect rejected in the installed Filament admin (admin, required authentic evidence).
- 404 opportunity converted to a redirect in the installed Filament admin (admin, required authentic evidence).
- Active redirect rule health in the installed Filament admin (admin, required authentic evidence).
- Public 410 Gone page (public, supplementary evidence).
- Create and edit redirect rule form (admin, supplementary documentation fixture).
- Redirect import workflow (admin, supplementary documentation fixture).
- Redirect export workflow (admin, supplementary documentation fixture).
- Redirect health snapshot output (admin, supplementary documentation fixture).
- Not-found opportunities table with Open, Ignored and Converted statuses (admin, supplementary documentation fixture).
- Convert 404 opportunity to redirect action (admin, supplementary documentation fixture).
- Redirect conflict validation error (admin, supplementary documentation fixture).
- Public redirect and gone response output (public, supplementary documentation fixture).
- Redirect rule created in the installed Filament admin with admin sidebar menu open (admin, supplementary evidence).

Required evidence comes from installed application surfaces or asserted runtime responses. Supplementary documentation fixtures explain additional states but do not replace that proof.

## Technical Shape

### Service providers

- `Capell\UrlManager\Providers\UrlManagerServiceProvider`

### Config files

- `packages/url-manager/config/capell-url-manager.php`

### Migrations

- `packages/url-manager/database/migrations/2026_05_31_000001_create_url_manager_redirect_rules_table.php`
- `packages/url-manager/database/migrations/2026_05_31_000002_create_url_manager_redirect_hits_table.php`
- `packages/url-manager/database/migrations/2026_05_31_000003_create_url_manager_not_found_opportunities_table.php`
- `packages/url-manager/database/migrations/2026_06_04_000001_add_priority_to_url_manager_redirect_rules_table.php`
- `packages/url-manager/database/migrations/2026_07_30_000001_add_normalized_scope_keys_to_url_manager_redirect_rules_table.php`
- `packages/url-manager/database/migrations/2026_09_29_120000_remove_implicit_timestamp_updates_from_url_manager.php`
- `packages/url-manager/database/migrations/2026_10_21_120000_add_last_referrer_url_to_url_manager_not_found_opportunities_table.php`
- `packages/url-manager/database/migrations/2026_10_21_120100_reduce_stored_redirect_hit_referrers.php`

### Models

- `NotFoundOpportunity`
- `RedirectHit`
- `RedirectRule`

### Filament classes

- `NotFoundOpportunitiesPage`
- `RedirectRulesPage`
- `RedirectRuleForm`
- `NotFoundOpportunitiesTable`
- `RedirectRulesTable`

### Listeners

- `RecordRedirectForChangedPageUrl`

### Actions

- `ApplyRedirectImportPlanAction`
- `AuditRedirectRuleScopeKeyMigrationAction`
- `BindRedirectRulesCsvUploadAction`
- `BuildCanonicalUrlAction`
- `BuildNotFoundRedirectSuggestionsAction`
- `BuildRedirectImportPayloadDigestAction`
- `BuildRedirectImportPlanAction`
- `BuildRedirectImportRuleFingerprintAction`
- `BuildRedirectRulesCsvAction`
- `BuildRedirectRulesCsvTemplateAction`
- `ConvertNotFoundOpportunityToRedirectAction`
- `DeleteRedirectRuleAction`
- `ExportRedirectRulesAction`
- `ImportRedirectRulesAction`
- `ImportSeoSuiteBrokenLinksAction`
- `InvalidateRedirectRuleRuntimeCacheAction`
- `NormalizeManagedUrlAction`
- `NormalizeReferrerUrlAction`
- `ParseRedirectRulesCsvAction`
- `PrepareMixedOpportunitiesScreenshotAction`
- `PrepareOpenOpportunityScreenshotAction`
- `PrepareRedirectHealthScreenshotAction`
- `PrepareRedirectRuleDataAction`
- `PrepareSavedRuleScreenshotAction`
- `PreviewRedirectRulesImportAction`
- `PruneNotFoundOpportunitiesAction`
- `PruneRedirectHitsAction`
- `RecordChangedUrlRedirectAction`
- `RecordNotFoundOpportunityAction`
- `RecordRedirectHitAction`
- `ReduceStoredReferrersAction`
- `ResolveRedirectRuleAction`
- `ResolveRedirectRulesCsvContentsAction`
- `RetryRedirectImportCacheInvalidationAction`
- `ScheduleRedirectHitAction`
- `SetNotFoundOpportunityStatusAction`
- `SetRedirectRuleStatusAction`
- `UpdateRedirectRuleAction`
- `UpsertRedirectRuleAction`

### Data objects

- `ChangedUrlRedirectData`
- `ConvertNotFoundOpportunityData`
- `NotFoundOpportunityData`
- `PlannedRedirectImportRowData`
- `PreparedRedirectRuleData`
- `RedirectImportPlanData`
- `RedirectImportReceiptData`
- `RedirectImportResultData`
- `RedirectImportRowData`
- `RedirectImportSourceData`
- `RedirectResolutionData`
- `RedirectRuleData`
- `RedirectScopeKeyConflictData`
- `RedirectScopeKeyMigrationAuditData`

### Command signatures

- `url-manager:prune-hits`
- `url-manager:reduce-referrers`

### Manifest action API

- `applyRedirectImportPlan: Capell\UrlManager\Actions\ApplyRedirectImportPlanAction`
- `auditRedirectRuleScopeKeyMigration: Capell\UrlManager\Actions\AuditRedirectRuleScopeKeyMigrationAction`
- `buildCanonicalUrl: Capell\UrlManager\Actions\BuildCanonicalUrlAction`
- `buildNotFoundRedirectSuggestions: Capell\UrlManager\Actions\BuildNotFoundRedirectSuggestionsAction`
- `buildRedirectImportPlan: Capell\UrlManager\Actions\BuildRedirectImportPlanAction`
- `buildRedirectRulesCsv: Capell\UrlManager\Actions\BuildRedirectRulesCsvAction`
- `buildRedirectRulesCsvTemplate: Capell\UrlManager\Actions\BuildRedirectRulesCsvTemplateAction`
- `convertNotFoundOpportunityToRedirect: Capell\UrlManager\Actions\ConvertNotFoundOpportunityToRedirectAction`
- `exportRedirectRules: Capell\UrlManager\Actions\ExportRedirectRulesAction`
- `importRedirectRules: Capell\UrlManager\Actions\ImportRedirectRulesAction`
- `importSeoSuiteBrokenLinks: Capell\UrlManager\Actions\ImportSeoSuiteBrokenLinksAction`
- `previewRedirectRulesImport: Capell\UrlManager\Actions\PreviewRedirectRulesImportAction`
- `pruneNotFoundOpportunities: Capell\UrlManager\Actions\PruneNotFoundOpportunitiesAction`
- `pruneRedirectHits: Capell\UrlManager\Actions\PruneRedirectHitsAction`
- `recordChangedUrlRedirect: Capell\UrlManager\Actions\RecordChangedUrlRedirectAction`
- `recordNotFoundOpportunity: Capell\UrlManager\Actions\RecordNotFoundOpportunityAction`
- `recordRedirectHit: Capell\UrlManager\Actions\RecordRedirectHitAction`
- `resolveRedirectRule: Capell\UrlManager\Actions\ResolveRedirectRuleAction`
- `retryRedirectImportCacheInvalidation: Capell\UrlManager\Actions\RetryRedirectImportCacheInvalidationAction`
- `setNotFoundOpportunityStatus: Capell\UrlManager\Actions\SetNotFoundOpportunityStatusAction`
- `setRedirectRuleStatus: Capell\UrlManager\Actions\SetRedirectRuleStatusAction`
- `upsertRedirectRule: Capell\UrlManager\Actions\UpsertRedirectRuleAction`

### Scheduled commands

- `url-manager:prune-hits (daily; package registered)`

### Console command classes

- `PruneRedirectHitsCommand`
- `ReduceStoredReferrersCommand`

### Manifest contributions

- `admin-page: Capell\UrlManager\Manifest\NotFoundOpportunitiesPageContribution`
- `admin-page: Capell\UrlManager\Manifest\RedirectRulesPageContribution`
- `console-command: Capell\UrlManager\Manifest\UrlManagerConsoleCommandsContribution`
- `health-check: Capell\UrlManager\Manifest\UrlManagerHealthContribution`
- `migration: Capell\UrlManager\Manifest\UrlManagerMigrationsContribution`
- `model: Capell\UrlManager\Manifest\UrlManagerModelsContribution`
- `scheduled-job: Capell\UrlManager\Manifest\UrlManagerRetentionScheduleContribution`

### Health checks

- `Capell\UrlManager\Health\UrlManagerHealthCheck`

### Blade views

- `packages/url-manager/resources/views/public/gone.blade.php`

### Cache tags

- `url-manager`


## Data Model

- Required tables: `url_manager_redirect_rules`, `url_manager_redirect_hits`, `url_manager_not_found_opportunities`.
- Models: `NotFoundOpportunity`, `RedirectHit`, `RedirectRule`.
- Core record references in migrations: `sites via site_id`, `languages via language_id`.
- Migration files: `2026_05_31_000001_create_url_manager_redirect_rules_table.php`, `2026_05_31_000002_create_url_manager_redirect_hits_table.php`, `2026_05_31_000003_create_url_manager_not_found_opportunities_table.php`, `2026_06_04_000001_add_priority_to_url_manager_redirect_rules_table.php`, `2026_07_30_000001_add_normalized_scope_keys_to_url_manager_redirect_rules_table.php`, `2026_09_29_120000_remove_implicit_timestamp_updates_from_url_manager.php`, `2026_10_21_120000_add_last_referrer_url_to_url_manager_not_found_opportunities_table.php`, `2026_10_21_120100_reduce_stored_redirect_hit_referrers.php`.
- Migration impact: run host migrations through the package install flow before opening package surfaces.
- Deletion/retention behaviour: migrations declare cascade-on-delete relationships and null-on-delete relationships; retention is scheduled through `url-manager:prune-hits` (daily; registered by the package provider).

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
- Cache tags: `url-manager`.
- Commands: `url-manager:prune-hits`, `url-manager:reduce-referrers`.

## Common Pitfalls

- Keep required Capell packages on compatible v4 releases: `capell-app/admin`, `capell-app/core`.
- Run migrations before opening package resources or public routes.
- Review package configuration before production-like verification: `config/capell-url-manager.php`.
- Keep the host Laravel scheduler running so package-registered schedules can execute: `url-manager:prune-hits (daily; package registered)`.
- Keep public Blade and cached HTML free of authoring markers, model IDs, permissions, signed editor URLs, and lazy database queries.
- Custom write integrations must preserve invalidation for `url-manager` cache tags.

## Troubleshooting

| Symptom | Likely cause | Check | Fix |
| --- | --- | --- | --- |
| Package surface is missing after install | Provider or manifest is not loaded | Confirm `capell.json`, package `composer.json`, and provider registration | Reinstall the package, refresh Composer autoload, and clear host caches |
| Admin screen or command fails on missing table | Package migrations have not run | Check the tables listed in `Data Model` | Run host migrations and rerun the focused package test |
| Background work does not run | Queue worker or declared schedule is not active | Check the jobs and scheduled commands listed in `Technical Shape` | Start the queue worker or host scheduler, then run the focused command or package test |
| Public output leaks unexpected state | Render data, cache variation, or authoring boundary has regressed | Check public Blade, cache tags, and public-output safety tests | Move data loading out of Blade and rerun the package public-output tests |

## Quick Start

1. Install the package: `composer require capell-app/url-manager`.
2. Open the package admin surface at `/admin/url-manager/redirects` and confirm URL Manager is available.

## Upgrading

No manual steps between minor versions.

Read [CHANGELOG.md](CHANGELOG.md) before upgrading.

## Next Steps

- [Package docs](docs/README.md)
- [Overview](docs/overview.md)
- [Worked extension examples](docs/extension-contracts.md)
- [Admin guide](docs/admin-guide.md)
- Configuration files: [`config/capell-url-manager.php`](config/capell-url-manager.php).
- [Troubleshooting](#troubleshooting)
- [Screenshot contract](docs/screenshots.json)
- [Marketplace assets](docs/assets/marketplace/)
- [Capell content language plan](../../docs/CONTENT_LANGUAGE_PLAN.md)
- [Capell documentation design system](../../docs/DESIGN_SYSTEM.md)
- [Capell and package ERD notes](../../docs/erd/capell-and-package-erds.md)
- Related packages: [Migration Assistant](../migration-assistant/README.md), [Seo Suite](../seo-suite/README.md), [Site Discovery](../site-discovery/README.md), [Wordpress Importer](../wordpress-importer/README.md).

<!-- prettier-ignore-end -->
