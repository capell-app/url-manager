<?php

declare(strict_types=1);

namespace Capell\UrlManager\Health;

use Capell\Core\Contracts\Extensions\ChecksExtensionHealth;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Support\TableName;
use Capell\UrlManager\Actions\CountRedirectRegexRulesBeyondLimitAction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class UrlManagerHealthCheck implements ChecksExtensionHealth
{
    /**
     * @var list<string>
     */
    private const array REQUIRED_TABLES = [
        'url_manager_redirect_rules',
        'url_manager_redirect_hits',
        'url_manager_not_found_opportunities',
    ];

    /**
     * @var list<string>
     */
    private const array REQUIRED_PROVIDER_GROUPS = [
        'runtime',
        'admin',
    ];

    /**
     * @param  array<string, mixed>|null  $manifest
     */
    public function __construct(private readonly ?array $manifest = null) {}

    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }

    /**
     * @return Collection<int, DoctorCheckResultData>
     */
    public static function runDiagnostics(): Collection
    {
        $check = new self;

        return collect([
            $check->storageTablesCheck(),
            $check->actionClassesCheck(),
            $check->providerMetadataCheck(),
            $check->regexRuleLimitCheck(),
        ]);
    }

    public static function passed(): bool
    {
        return self::runDiagnostics()
            ->every(static fn (DoctorCheckResultData $result): bool => $result->passed);
    }

    /**
     * Asserts every redirect and 404-opportunity storage table exists.
     */
    public function storageTablesCheck(): DoctorCheckResultData
    {
        $missingTables = $this->missingTables();

        return new DoctorCheckResultData(
            label: 'Redirects: redirect database tables present',
            passed: $missingTables === [],
            message: $missingTables === []
                ? 'Redirect rules, redirect hits, and not-found opportunity tables are present.'
                : 'Missing tables: ' . implode(', ', $missingTables) . '.',
            remediation: $missingTables === []
                ? null
                : 'Run the Capell migrations to create the redirect tables.',
            id: 'legacy.url.manager.redirect.tables',
        );
    }

    /**
     * Asserts manifest-declared domain actions are autoloadable.
     */
    public function actionClassesCheck(): DoctorCheckResultData
    {
        $actions = $this->manifest()['actions'] ?? null;

        if (! is_array($actions) || $actions === []) {
            return new DoctorCheckResultData(
                label: 'Redirects: redirect tools available',
                passed: false,
                message: 'Redirects actions are not declared in capell.json.',
                remediation: 'Restore the Redirects actions map in capell.json.',
                id: 'legacy.url.manager.action.classes',
            );
        }

        $missingActions = $this->missingActionClasses();

        return new DoctorCheckResultData(
            label: 'Redirects: redirect tools available',
            passed: $missingActions === [],
            message: $missingActions === []
                ? 'All manifest-declared Redirects actions are autoloadable.'
                : 'Missing action classes: ' . implode(', ', $missingActions) . '.',
            remediation: $missingActions === []
                ? null
                : 'Check capell.json actions and the Redirects PSR-4 autoload mapping.',
            id: 'legacy.url.manager.action.classes',
        );
    }

    /**
     * Asserts provider metadata and required-table metadata are discoverable.
     */
    public function providerMetadataCheck(): DoctorCheckResultData
    {
        $providers = $this->manifest()['providers'] ?? null;

        if (! is_array($providers)) {
            return new DoctorCheckResultData(
                label: 'Redirects: package metadata available',
                passed: false,
                message: 'Redirects provider metadata is not declared in capell.json.',
                remediation: 'Restore Redirects provider entries in capell.json.',
                id: 'legacy.url.manager.provider.metadata',
            );
        }

        $missingProviderGroups = array_values(array_filter(
            self::REQUIRED_PROVIDER_GROUPS,
            static fn (string $providerGroup): bool => ! isset($providers[$providerGroup]) || ! is_array($providers[$providerGroup]) || $providers[$providerGroup] === [],
        ));
        $missingProviders = $this->missingProviderClasses();
        $manifestTables = $this->manifestRequiredTables();
        $missingTableMetadata = array_values(array_diff(self::REQUIRED_TABLES, $manifestTables));
        $passed = $missingProviderGroups === [] && $missingProviders === [] && $missingTableMetadata === [];

        return new DoctorCheckResultData(
            label: 'Redirects: package metadata available',
            passed: $passed,
            message: $passed
                ? 'Provider classes and required redirect table metadata are declared in capell.json.'
                : 'Missing providers or required table metadata: ' . implode(', ', [
                    ...$missingProviderGroups,
                    ...$missingProviders,
                    ...$missingTableMetadata,
                ]) . '.',
            remediation: $passed
                ? null
                : 'Restore Redirects provider entries and requiredTables in capell.json.',
            id: 'legacy.url.manager.provider.metadata',
        );
    }

    /**
     * Asserts no site and language scope holds more active regex rules than a request checks.
     */
    public function regexRuleLimitCheck(): DoctorCheckResultData
    {
        $max = CountRedirectRegexRulesBeyondLimitAction::limit();

        try {
            $overLimit = Schema::hasTable(TableName::resolve('url_manager_redirect_rules'))
                ? CountRedirectRegexRulesBeyondLimitAction::make()->scopesOverLimit()
                : [];
        } catch (Throwable) {
            $overLimit = [];
        }

        $passed = $overLimit === [];

        return new DoctorCheckResultData(
            label: (string) __('capell-url-manager::generic.regex_cap_health_label'),
            passed: $passed,
            message: $passed
                ? (string) __('capell-url-manager::generic.regex_cap_health_ok', ['max' => $max])
                : (string) __('capell-url-manager::generic.regex_cap_health_over', [
                    'max' => $max,
                    'scopes' => implode('; ', array_map(
                        static fn (array $scope): string => (string) __('capell-url-manager::generic.regex_cap_health_scope', [
                            'count' => $scope['count'],
                            'site' => $scope['site_id'] ?? (string) __('capell-url-manager::generic.all_sites'),
                            'language' => $scope['language_id'] ?? (string) __('capell-url-manager::generic.all_languages'),
                        ]),
                        $overLimit,
                    )),
                ]),
            remediation: $passed ? null : (string) __('capell-url-manager::generic.regex_cap_health_remediation'),
            id: 'url.manager.regex.rule.limit',
        );
    }

    /**
     * @return list<string>
     */
    public function missingTables(): array
    {
        $missingTables = [];

        foreach (self::REQUIRED_TABLES as $tableName) {
            if (! Schema::hasTable(TableName::resolve($tableName))) {
                $missingTables[] = $tableName;
            }
        }

        return $missingTables;
    }

    /**
     * @return list<string>
     */
    public function missingActionClasses(): array
    {
        $actions = $this->manifest()['actions'] ?? [];

        if (! is_array($actions)) {
            return [];
        }

        $missingActions = [];

        foreach ($actions as $actionClass) {
            if (is_string($actionClass) && ! class_exists($actionClass)) {
                $missingActions[] = $actionClass;
            }
        }

        return $missingActions;
    }

    /**
     * @return list<string>
     */
    public function missingProviderClasses(): array
    {
        $providers = $this->manifest()['providers'] ?? [];

        if (! is_array($providers)) {
            return [];
        }

        $missingProviders = [];

        foreach (['runtime', 'admin'] as $providerGroup) {
            $providerClasses = $providers[$providerGroup] ?? [];

            if (! is_array($providerClasses)) {
                continue;
            }

            foreach ($providerClasses as $providerClass) {
                if (is_string($providerClass) && ! class_exists($providerClass)) {
                    $missingProviders[] = $providerClass;
                }
            }
        }

        return array_values(array_unique($missingProviders));
    }

    /**
     * @return list<string>
     */
    public function manifestRequiredTables(): array
    {
        $tables = $this->manifest()['database']['requiredTables'] ?? [];

        if (! is_array($tables)) {
            return [];
        }

        return array_values(array_filter($tables, is_string(...)));
    }

    /**
     * @return array<string, mixed>
     */
    private function manifest(): array
    {
        if ($this->manifest !== null) {
            return $this->manifest;
        }

        $manifestPath = dirname(__DIR__, 2) . '/capell.json';

        try {
            // capell-security-scan: local-stream reads this package's own manifest file
            $contents = file_get_contents($manifestPath);

            if ($contents === false) {
                return [];
            }

            $manifest = json_decode($contents, associative: true, flags: JSON_THROW_ON_ERROR);

            return is_array($manifest) ? $manifest : [];
        } catch (Throwable) {
            return [];
        }
    }
}
