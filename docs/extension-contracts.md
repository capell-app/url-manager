# Worked extension examples

These developer-facing recipes are kept beside the package contract. Replace the example values with the site-specific records and data objects used by the calling workflow.

<!-- example: action applyRedirectImportPlan -->

```php
<?php
declare(strict_types=1);
$inputs = []; // Supply the arguments required by the action handle() method.
resolve(\Capell\UrlManager\Actions\ApplyRedirectImportPlanAction::class)->handle(...$inputs);
```

<!-- example: action auditRedirectRuleScopeKeyMigration -->

```php
<?php
declare(strict_types=1);
$inputs = []; // Supply the arguments required by the action handle() method.
resolve(\Capell\UrlManager\Actions\AuditRedirectRuleScopeKeyMigrationAction::class)->handle(...$inputs);
```

Deprecated: this action is removed in the next major release and no public render uses it. See the package README's Upgrading section for the replacement.

<!-- example: action buildCanonicalUrl -->

```php
<?php
declare(strict_types=1);
$inputs = []; // Supply the arguments required by the action handle() method.
resolve(\Capell\UrlManager\Actions\BuildCanonicalUrlAction::class)->handle(...$inputs);
```

<!-- example: action buildNotFoundRedirectSuggestions -->

```php
<?php
declare(strict_types=1);
$inputs = []; // Supply the arguments required by the action handle() method.
resolve(\Capell\UrlManager\Actions\BuildNotFoundRedirectSuggestionsAction::class)->handle(...$inputs);
```

<!-- example: action buildRedirectImportPlan -->

```php
<?php
declare(strict_types=1);
$inputs = []; // Supply the arguments required by the action handle() method.
resolve(\Capell\UrlManager\Actions\BuildRedirectImportPlanAction::class)->handle(...$inputs);
```

<!-- example: action buildRedirectRulesCsv -->

```php
<?php
declare(strict_types=1);
$inputs = []; // Supply the arguments required by the action handle() method.
resolve(\Capell\UrlManager\Actions\BuildRedirectRulesCsvAction::class)->handle(...$inputs);
```

<!-- example: action buildRedirectRulesCsvTemplate -->

```php
<?php
declare(strict_types=1);
$inputs = []; // Supply the arguments required by the action handle() method.
resolve(\Capell\UrlManager\Actions\BuildRedirectRulesCsvTemplateAction::class)->handle(...$inputs);
```

<!-- example: action convertNotFoundOpportunityToRedirect -->

```php
<?php
declare(strict_types=1);
$inputs = []; // Supply the arguments required by the action handle() method.
resolve(\Capell\UrlManager\Actions\ConvertNotFoundOpportunityToRedirectAction::class)->handle(...$inputs);
```

<!-- example: action exportRedirectRules -->

```php
<?php
declare(strict_types=1);
$inputs = []; // Supply the arguments required by the action handle() method.
resolve(\Capell\UrlManager\Actions\ExportRedirectRulesAction::class)->handle(...$inputs);
```

<!-- example: action importRedirectRules -->

```php
<?php
declare(strict_types=1);
$inputs = []; // Supply the arguments required by the action handle() method.
resolve(\Capell\UrlManager\Actions\ImportRedirectRulesAction::class)->handle(...$inputs);
```

<!-- example: action importSeoSuiteBrokenLinks -->

```php
<?php
declare(strict_types=1);
$inputs = []; // Supply the arguments required by the action handle() method.
resolve(\Capell\UrlManager\Actions\ImportSeoSuiteBrokenLinksAction::class)->handle(...$inputs);
```

<!-- example: action previewRedirectRulesImport -->

```php
<?php
declare(strict_types=1);
$inputs = []; // Supply the arguments required by the action handle() method.
resolve(\Capell\UrlManager\Actions\PreviewRedirectRulesImportAction::class)->handle(...$inputs);
```

<!-- example: action pruneNotFoundOpportunities -->

```php
<?php
declare(strict_types=1);
$inputs = []; // Supply the arguments required by the action handle() method.
resolve(\Capell\UrlManager\Actions\PruneNotFoundOpportunitiesAction::class)->handle(...$inputs);
```

<!-- example: action pruneRedirectHits -->

```php
<?php
declare(strict_types=1);
$inputs = []; // Supply the arguments required by the action handle() method.
resolve(\Capell\UrlManager\Actions\PruneRedirectHitsAction::class)->handle(...$inputs);
```

<!-- example: action recordChangedUrlRedirect -->

```php
<?php
declare(strict_types=1);
$inputs = []; // Supply the arguments required by the action handle() method.
resolve(\Capell\UrlManager\Actions\RecordChangedUrlRedirectAction::class)->handle(...$inputs);
```

<!-- example: action recordNotFoundOpportunity -->

```php
<?php
declare(strict_types=1);
$inputs = []; // Supply the arguments required by the action handle() method.
resolve(\Capell\UrlManager\Actions\RecordNotFoundOpportunityAction::class)->handle(...$inputs);
```

<!-- example: action recordRedirectHit -->

```php
<?php
declare(strict_types=1);
$inputs = []; // Supply the arguments required by the action handle() method.
resolve(\Capell\UrlManager\Actions\RecordRedirectHitAction::class)->handle(...$inputs);
```

<!-- example: action resolveRedirectRule -->

```php
<?php
declare(strict_types=1);
$inputs = []; // Supply the arguments required by the action handle() method.
resolve(\Capell\UrlManager\Actions\ResolveRedirectRuleAction::class)->handle(...$inputs);
```

<!-- example: action retryRedirectImportCacheInvalidation -->

```php
<?php
declare(strict_types=1);
$inputs = []; // Supply the arguments required by the action handle() method.
resolve(\Capell\UrlManager\Actions\RetryRedirectImportCacheInvalidationAction::class)->handle(...$inputs);
```

<!-- example: action setNotFoundOpportunityStatus -->

```php
<?php
declare(strict_types=1);
$inputs = []; // Supply the arguments required by the action handle() method.
resolve(\Capell\UrlManager\Actions\SetNotFoundOpportunityStatusAction::class)->handle(...$inputs);
```

<!-- example: action setRedirectRuleStatus -->

```php
<?php
declare(strict_types=1);
$inputs = []; // Supply the arguments required by the action handle() method.
resolve(\Capell\UrlManager\Actions\SetRedirectRuleStatusAction::class)->handle(...$inputs);
```

<!-- example: action upsertRedirectRule -->

```php
<?php
declare(strict_types=1);
$inputs = []; // Supply the arguments required by the action handle() method.
resolve(\Capell\UrlManager\Actions\UpsertRedirectRuleAction::class)->handle(...$inputs);
```

Every page delete fires `PageDeleted`, and `RecordRedirectForDeletedPage` records an answer for each of the page's addresses: a permanent redirect to the target the editor chose, or 410 Gone when no choice was remembered, which is what a delete made in code gets. Without a remembered choice, a rule that already answers the address stays as it is. To send a page you deleted in code somewhere, call the action after the delete: it replaces the 410 rules with redirects. It returns the number of rules recorded, and a failure is reported without undoing the deletion.

<!-- example: action recordDeletedPageRedirect -->

```php
<?php

declare(strict_types=1);

// Load the page with its trashed records: it is already deleted.
$page = \Capell\Core\Models\Page::withTrashed()->findOrFail($pageId);
$target = '/guides';

// Pass the target as both the chosen and the offered address to let each
// language use its own nearest published ancestor. Pass null for 410 Gone.
$recorded = \Capell\UrlManager\Actions\RecordDeletedPageRedirectAction::run($page, $target, $target);
```

The closest published ancestor of a page in one language is the natural place to send visitors once the page is gone. The action returns its address, or null when no published, undeleted ancestor has an active address in that language. Unpublished and deleted ancestors are skipped.

<!-- example: action resolveNearestPublishedAncestorUrl -->

```php
<?php

declare(strict_types=1);

$page = \Capell\Core\Models\Page::query()->findOrFail($pageId);

$address = \Capell\UrlManager\Actions\ResolveNearestPublishedAncestorUrlAction::run($page, $languageId);
```
