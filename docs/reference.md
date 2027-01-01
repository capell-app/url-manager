# Redirects reference

<!-- prettier-ignore-start -->

Developer reference for `capell-app/url-manager`. Start with the [README](../README.md) for what the extension does and how to install it.

## Package Details

Redirects is an **Available** Capell package in the **Capell Search & SEO** product group. It ships as `capell-app/url-manager` and extends these surfaces: admin, frontend.

- Status: Available
- Tier: free
- Bundle: search-seo
- Composer package: `capell-app/url-manager`
- Namespace: `Capell\UrlManager`
- Theme key: not applicable

## Technical Shape

### Service providers

- `Capell\UrlManager\Providers\MigrationMetadataServiceProvider`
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
- `packages/url-manager/database/migrations/2026_11_03_120000_add_last_seen_index_to_url_manager_not_found_opportunities_table.php`
- `packages/url-manager/database/migrations/2026_11_04_120000_bound_url_manager_not_found_opportunities.php`
- `packages/url-manager/database/migrations/2026_11_14_120000_add_source_hash_lookup_index_to_url_manager_redirect_rules_table.php`
- `packages/url-manager/database/migrations/2026_12_12_000001_convert_url_manager_timestamp_columns_to_datetime.php`
- `packages/url-manager/database/migrations/2026_12_12_000002_rename_url_manager_default_named_keys.php`
- `packages/url-manager/database/migrations/2026_12_30_000010_index_the_columns_url_manager_looks_up.php`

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
- `RecordRedirectForDeletedPage`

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
- `CountRedirectRegexRulesBeyondLimitAction`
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
- `ReconcileNotFoundOpportunityLanguagesAction`
- `RecordChangedUrlRedirectAction`
- `RecordDeletedPageRedirectAction`
- `RecordNotFoundOpportunityAction`
- `RecordRedirectHitAction`
- `ReduceStoredReferrersAction`
- `ResolveNearestPublishedAncestorUrlAction`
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
- `SeoSuiteBrokenLinkImportResultData`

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
- `recordDeletedPageRedirect: Capell\UrlManager\Actions\RecordDeletedPageRedirectAction`
- `recordNotFoundOpportunity: Capell\UrlManager\Actions\RecordNotFoundOpportunityAction`
- `recordRedirectHit: Capell\UrlManager\Actions\RecordRedirectHitAction`
- `resolveNearestPublishedAncestorUrl: Capell\UrlManager\Actions\ResolveNearestPublishedAncestorUrlAction`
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


## Data Model

- Required tables: `url_manager_redirect_rules`, `url_manager_redirect_hits`, `url_manager_not_found_opportunities`.
- Models: `NotFoundOpportunity`, `RedirectHit`, `RedirectRule`.
- Core record references in migrations: `sites via site_id`, `languages via language_id`.
- Migration files: `2026_05_31_000001_create_url_manager_redirect_rules_table.php`, `2026_05_31_000002_create_url_manager_redirect_hits_table.php`, `2026_05_31_000003_create_url_manager_not_found_opportunities_table.php`, `2026_06_04_000001_add_priority_to_url_manager_redirect_rules_table.php`, `2026_07_30_000001_add_normalized_scope_keys_to_url_manager_redirect_rules_table.php`, `2026_09_29_120000_remove_implicit_timestamp_updates_from_url_manager.php`, `2026_10_21_120000_add_last_referrer_url_to_url_manager_not_found_opportunities_table.php`, `2026_10_21_120100_reduce_stored_redirect_hit_referrers.php`, `2026_11_03_120000_add_last_seen_index_to_url_manager_not_found_opportunities_table.php`, `2026_11_04_120000_bound_url_manager_not_found_opportunities.php`, `2026_11_14_120000_add_source_hash_lookup_index_to_url_manager_redirect_rules_table.php`, `2026_12_12_000001_convert_url_manager_timestamp_columns_to_datetime.php`, `2026_12_12_000002_rename_url_manager_default_named_keys.php`, `2026_12_30_000010_index_the_columns_url_manager_looks_up.php`.
- Migration impact: run host migrations through the package install flow before opening package surfaces.
- Deletion/retention behaviour: migrations declare cascade-on-delete relationships and null-on-delete relationships; retention is scheduled through `url-manager:prune-hits` (daily; registered by the package provider).

<!-- prettier-ignore-end -->
