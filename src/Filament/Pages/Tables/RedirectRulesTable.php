<?php

declare(strict_types=1);

namespace Capell\UrlManager\Filament\Pages\Tables;

use BackedEnum;
use Capell\Admin\Filament\Resources\Redirects\RedirectResource;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\UrlManager\Actions\BindRedirectRulesCsvUploadAction;
use Capell\UrlManager\Actions\BuildRedirectRulesCsvAction;
use Capell\UrlManager\Actions\BuildRedirectRulesCsvTemplateAction;
use Capell\UrlManager\Actions\CountRedirectRegexRulesBeyondLimitAction;
use Capell\UrlManager\Actions\DeleteRedirectRuleAction;
use Capell\UrlManager\Actions\ResolveRedirectRulesCsvContentsAction;
use Capell\UrlManager\Actions\SetRedirectRuleStatusAction;
use Capell\UrlManager\Actions\UpdateRedirectRuleAction;
use Capell\UrlManager\Actions\UpsertRedirectRuleAction;
use Capell\UrlManager\Data\PlannedRedirectImportRowData;
use Capell\UrlManager\Data\RedirectImportPlanData;
use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Enums\RedirectMatchType;
use Capell\UrlManager\Enums\RedirectOutcome;
use Capell\UrlManager\Enums\RedirectRuleStatus;
use Capell\UrlManager\Enums\UrlManagerPermission;
use Capell\UrlManager\Filament\Pages\RedirectRulesPage;
use Capell\UrlManager\Filament\Pages\Schemas\RedirectRuleForm;
use Capell\UrlManager\Models\RedirectRule;
use Capell\UrlManager\Support\UrlManagerAbility;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class RedirectRulesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            // Site-scoped editors see and manage only their sites' rules. Rules with no site apply everywhere, so only
            // users with access to every site see them.
            ->query(fn (): Builder => SiteAccess::current()->scope(RedirectRule::query()))
            ->emptyStateHeading(fn (HasTable $livewire): string => $livewire->hasTableSearch() || $livewire->getTable()->isFiltered() ? __('capell-url-manager::generic.redirects_empty') : __('capell-url-manager::generic.redirects_none'))
            ->emptyStateDescription(fn (HasTable $livewire): string => $livewire->hasTableSearch() || $livewire->getTable()->isFiltered() ? __('capell-url-manager::generic.redirects_empty_description') : __('capell-url-manager::generic.redirects_none_description'))
            ->columns([
                TextColumn::make('source_url')
                    ->label(__('capell-url-manager::table.route'))
                    ->description(fn (RedirectRule $record): string => $record->status_code === 410 ? RedirectOutcome::Gone->getLabel() : $record->target_url)
                    ->wrap()
                    ->searchable(['source_url', 'target_url'])
                    ->sortable()
                    ->copyable(),
                TextColumn::make('target_url')
                    ->label(__('capell-url-manager::table.target_url'))
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->searchable()
                    ->sortable()
                    ->copyable(),
                TextColumn::make('status_code')
                    ->label(__('capell-url-manager::table.outcome'))
                    ->formatStateUsing(fn (RedirectRule $record): string => RedirectOutcome::forStatusCode($record->status_code)->getLabel($record->status_code))
                    ->description(fn (RedirectRule $record): string => $record->status->getLabel())
                    ->wrap()
                    ->badge()
                    ->alignCenter()
                    ->sortable(),
                TextColumn::make('match_type')
                    ->label(__('capell-url-manager::table.match_type'))
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->badge()
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('capell-url-manager::table.status'))
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->badge()
                    ->sortable(),
                TextColumn::make('priority')
                    ->label(__('capell-url-manager::table.priority'))
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('hit_count')
                    ->label(__('capell-url-manager::table.activity'))
                    ->description(fn (RedirectRule $record): string => $record->last_hit_at?->diffForHumans() ?? __('capell-url-manager::generic.no_hits'))
                    ->numeric()
                    ->sortable(),
                TextColumn::make('last_hit_at')
                    ->label(__('capell-url-manager::table.last_hit_at'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('capell-url-manager::table.status'))
                    ->options(RedirectRuleStatus::class),
            ])
            ->recordActions([
                EditAction::make('edit')
                    ->label(__('capell-url-manager::action.edit_redirect'))
                    ->schema(fn (Schema $schema): Schema => RedirectRuleForm::configure($schema))
                    ->using(fn (RedirectRule $record, array $data): RedirectRule => self::warnWhenRegexLimitReached(UpdateRedirectRuleAction::run($record, self::redirectRuleDataFromFormData([
                        ...$data,
                        'site_id' => $record->site_id,
                        'language_id' => $record->language_id,
                    ]))))
                    ->authorize(fn (): bool => self::canManageRedirectRules())
                    ->successNotificationTitle(__('capell-url-manager::action.redirect_updated')),
                ActionGroup::make([
                    self::statusAction('activateRedirectRule', __('capell-url-manager::action.activate_redirect'), RedirectRuleStatus::Active),
                    self::statusAction('disableRedirectRule', __('capell-url-manager::action.disable_redirect'), RedirectRuleStatus::Inactive),
                    DeleteAction::make('delete')
                        // Redirects are changed one at a time under a lock, which a transaction of somebody else would outlive.
                        ->databaseTransaction(false)
                        ->modalHeading(__('capell-url-manager::redirect_rule.delete_modal.heading'))
                        ->modalDescription(__('capell-url-manager::redirect_rule.delete_modal.description'))
                        ->label(__('capell-url-manager::action.delete_redirect'))
                        ->authorize(fn (): bool => self::canManageRedirectRules())
                        ->using(function (RedirectRule $record): bool {
                            DeleteRedirectRuleAction::run($record);

                            return true;
                        }),
                ])
                    ->color('gray'),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label(__('capell-url-manager::action.create_redirect'))
                    ->model(RedirectRule::class)
                    ->schema(fn (Schema $schema): Schema => RedirectRuleForm::configure($schema))
                    ->using(fn (array $data): RedirectRule => self::warnWhenRegexLimitReached(UpsertRedirectRuleAction::run(self::assertScopeAllowed(self::redirectRuleDataFromFormData($data)), replaceExisting: false)))
                    ->authorize(fn (): bool => self::canManageRedirectRules())
                    ->successNotificationTitle(__('capell-url-manager::action.redirect_created')),
                // Core keeps the redirects it makes when a page moves on its own screen, which this one replaces in the menu.
                Action::make('viewMovedPageRedirects')
                    ->label(__('capell-url-manager::action.moved_page_redirects'))
                    ->color('gray')
                    ->visible(fn (): bool => RedirectResource::canAccess())
                    ->url(fn (): string => RedirectResource::getUrl()),
                ActionGroup::make([
                    self::importAction(),
                    Action::make('exportRedirectRules')
                        ->label(__('capell-url-manager::action.export_redirects'))
                        ->authorize(fn (): bool => self::canViewRedirectRules() && SiteAccess::current()->isGlobal())
                        ->action(fn (): StreamedResponse => response()->streamDownload(
                            function (): void {
                                echo BuildRedirectRulesCsvAction::run();
                            },
                            'redirect-rules-' . now()->format('Y-m-d-His') . '.csv',
                            ['Content-Type' => 'text/csv'],
                        )),
                    Action::make('downloadRedirectImportTemplate')
                        ->label(__('capell-url-manager::action.download_import_template'))
                        ->authorize(fn (): bool => self::canViewRedirectRules())
                        ->action(fn (): StreamedResponse => response()->streamDownload(
                            function (): void {
                                echo BuildRedirectRulesCsvTemplateAction::run();
                            },
                            'redirect-rules-template.csv',
                            ['Content-Type' => 'text/csv'],
                        )),
                ])
                    ->label(__('capell-url-manager::action.import_export'))
                    ->button()
                    ->color('gray'),
                Action::make('retryImportCacheInvalidation')
                    ->label(__('capell-url-manager::action.retry_import_cache'))
                    ->color('warning')
                    ->visible(fn (RedirectRulesPage $livewire): bool => ($livewire->redirectImportReceipt['runtimeCacheInvalidationPending'] ?? false) === true)
                    ->authorize(fn (): bool => self::canManageRedirectRules())
                    ->action(function (RedirectRulesPage $livewire): void {
                        $livewire->retryImportCacheInvalidation();
                    }),
            ])
            ->toolbarActions([
                self::bulkStatusAction('activateRedirectRules', __('capell-url-manager::action.activate_redirects'), RedirectRuleStatus::Active),
                self::bulkStatusAction('disableRedirectRules', __('capell-url-manager::action.disable_redirects'), RedirectRuleStatus::Inactive),
                BulkAction::make('deleteRedirectRules')
                    ->label(__('capell-url-manager::action.delete_redirects'))
                    ->requiresConfirmation()
                    ->modalHeading(__('capell-url-manager::redirect_rule.bulk_delete_modal.heading'))
                    ->modalDescription(__('capell-url-manager::redirect_rule.bulk_delete_modal.description'))
                    ->authorize(fn (): bool => self::canManageRedirectRules())
                    ->action(function (Collection $records): void {
                        foreach ($records as $record) {
                            if ($record instanceof RedirectRule) {
                                DeleteRedirectRuleAction::run($record);
                            }
                        }
                    }),
            ])
            ->defaultSort('hit_count', 'desc');
    }

    /**
     * A rule's scope must be one the editor may manage: a site-less rule applies to every site, so it needs access to all of them.
     */
    private static function assertScopeAllowed(RedirectRuleData $data): RedirectRuleData
    {
        $access = SiteAccess::current();
        $allowed = $data->siteId === null ? $access->isGlobal() : $access->canSiteId($data->siteId);

        throw_unless($allowed, ValidationException::withMessages([
            'site_id' => (string) __('capell-url-manager::validation.redirect_site_not_authorised'),
        ]));

        return $data;
    }

    private static function warnWhenRegexLimitReached(RedirectRule $rule): RedirectRule
    {
        if ($rule->match_type !== RedirectMatchType::Regex || $rule->status !== RedirectRuleStatus::Active) {
            return $rule;
        }

        $counter = CountRedirectRegexRulesBeyondLimitAction::make();
        $unreachable = $counter->handle($rule->site_id, $rule->language_id);

        if ($unreachable > 0) {
            Notification::make()
                ->warning()
                ->title((string) __('capell-url-manager::generic.regex_cap_warning', [
                    'count' => $counter->poolSize($rule->site_id, $rule->language_id),
                    'max' => CountRedirectRegexRulesBeyondLimitAction::limit(),
                ]))
                ->send();
        }

        return $rule;
    }

    private static function statusAction(string $name, string $label, RedirectRuleStatus $status): Action
    {
        return Action::make($name)
            ->label($label)
            ->authorize(fn (): bool => self::canManageRedirectRules())
            ->visible(fn (RedirectRule $record): bool => $record->status !== $status)
            ->action(fn (RedirectRule $record): int => self::applyStatus($record, $status));
    }

    private static function bulkStatusAction(string $name, string $label, RedirectRuleStatus $status): BulkAction
    {
        return BulkAction::make($name)
            ->label($label)
            ->requiresConfirmation()
            ->authorize(fn (): bool => self::canManageRedirectRules())
            ->action(fn (Collection $records): int => self::applyStatus($records, $status));
    }

    /**
     * @param  RedirectRule|Collection<int, RedirectRule>  $records
     */
    private static function applyStatus(RedirectRule|Collection $records, RedirectRuleStatus $status): int
    {
        try {
            return SetRedirectRuleStatusAction::run($records, $status);
        } catch (InvalidArgumentException $invalidArgumentException) {
            Notification::make()
                ->danger()
                ->title(__('capell-url-manager::action.redirect_status_refused'))
                ->body($invalidArgumentException->getMessage())
                ->send();

            return 0;
        }
    }

    private static function importAction(): Action
    {
        return Action::make('importRedirectRules')
            ->label(__('capell-url-manager::action.import_redirects'))
            ->authorize(fn (): bool => self::canManageRedirectRules() && SiteAccess::current()->isGlobal())
            ->beforeFormFilled(function (RedirectRulesPage $livewire): void {
                $livewire->redirectImportReview = null;
            })
            ->modalSubmitActionLabel(__('capell-url-manager::action.apply_reviewed_import'))
            ->steps([
                Step::make(__('capell-url-manager::action.upload_import'))
                    ->schema([
                        FileUpload::make('csv')
                            ->label(__('capell-url-manager::table.csv_file'))
                            ->disk('local')
                            ->directory(BindRedirectRulesCsvUploadAction::STAGING_DIRECTORY)
                            ->maxSize(ResolveRedirectRulesCsvContentsAction::MAX_KILOBYTES)
                            ->acceptedFileTypes(['text/csv', 'text/plain'])
                            // A computer with Excel calls a CSV file an Excel file, which the line above refuses.
                            ->mimeTypeMap(['csv' => 'text/csv'])
                            ->live()
                            ->afterStateUpdated(function (Set $set, RedirectRulesPage $livewire): void {
                                $set('csv_contents', '');
                                $livewire->redirectImportReview = null;
                            }),
                        Textarea::make('csv_contents')
                            ->label(__('capell-url-manager::table.csv_contents'))
                            ->helperText(__('capell-url-manager::generic.import_csv_help', ['max' => ResolveRedirectRulesCsvContentsAction::MAX_KILOBYTES]))
                            ->rows(10)
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (RedirectRulesPage $livewire): void {
                                $livewire->redirectImportReview = null;
                            }),
                    ])
                    ->afterValidation(function (Step $component, Get $get, Set $set, RedirectRulesPage $livewire): void {
                        if (blank($get('csv_contents'))) {
                            foreach ($component->getChildSchema()?->getComponents() ?? [] as $field) {
                                if ($field instanceof FileUpload) {
                                    $field->saveUploadedFiles();
                                }
                            }
                        }

                        $csv = self::csvToReview($component, [
                            'csv' => $get('csv'),
                            'csv_contents' => $get('csv_contents'),
                        ]);
                        $set('csv', null);
                        $set('csv_contents', $csv);
                        $livewire->reviewImport($csv);
                    }),
                Step::make(__('capell-url-manager::action.review_import'))
                    ->schema([
                        TextEntry::make('import_review')
                            ->label(__('capell-url-manager::action.review_import'))
                            ->state(fn (RedirectRulesPage $livewire): string => self::importReviewSummary($livewire))
                            ->listWithLineBreaks(),
                        TextEntry::make('import_errors')
                            ->label(__('capell-url-manager::generic.needs_attention'))
                            ->state(fn (RedirectRulesPage $livewire): array => $livewire->importReview()->errors ?? [])
                            ->listWithLineBreaks(),
                        TextEntry::make('import_rows')
                            ->label(__('capell-url-manager::table.route'))
                            ->state(fn (RedirectRulesPage $livewire): array => array_map(
                                static fn (PlannedRedirectImportRowData $row): string => __('capell-url-manager::generic.import_row', [
                                    'row' => $row->rowNumber,
                                    'source' => $row->sourceUrl,
                                    'target' => $row->targetUrl,
                                    'code' => $row->statusCode,
                                ]),
                                $livewire->importReview()->rows ?? [],
                            ))
                            ->listWithLineBreaks(),
                        TextEntry::make('resolve_help')
                            ->hiddenLabel()
                            ->state(__('capell-url-manager::generic.import_resolve_help')),
                    ])
                    ->afterValidation(fn (RedirectRulesPage $livewire): RedirectImportPlanData => $livewire->assertImportReady()),
                Step::make(__('capell-url-manager::action.apply_import'))
                    ->schema([
                        TextEntry::make('apply_summary')
                            ->label(__('capell-url-manager::action.apply_reviewed_import'))
                            ->state(fn (RedirectRulesPage $livewire): string => self::importReviewSummary($livewire)),
                    ]),
            ])
            ->action(function (array $data, RedirectRulesPage $livewire): void {
                $receipt = $livewire->applyImport(is_string($data['csv_contents'] ?? null) ? $data['csv_contents'] : '');
                Notification::make()
                    ->status($receipt->runtimeCacheInvalidationPending ? 'warning' : 'success')
                    ->title(__('capell-url-manager::action.redirect_imported', ['imported' => $receipt->imported(), 'skipped' => 0]))
                    ->body($receipt->runtimeCacheInvalidationPending ? (string) __('capell-url-manager::action.redirect_import_cache_pending') : null)
                    ->send();
            });
    }

    private static function importReviewSummary(RedirectRulesPage $livewire): string
    {
        $plan = $livewire->importReview();

        return __('capell-url-manager::generic.import_summary', [
            'create' => trans_choice('capell-url-manager::generic.import_summary_create', count($plan->createRowNumbers ?? [])),
            'update' => trans_choice('capell-url-manager::generic.import_summary_update', count($plan->updateRowNumbers ?? [])),
            'attention' => trans_choice('capell-url-manager::generic.import_summary_attention', count($plan->invalidRowNumbers ?? [])),
        ]);
    }

    /**
     * The text to review. Without any, or with too much, the reason stands at the field.
     *
     * @param  array<string, mixed>  $data
     */
    private static function csvToReview(Step $step, array $data): string
    {
        try {
            return ResolveRedirectRulesCsvContentsAction::run(self::bindUploadedCsv($data));
        } catch (RuntimeException) {
            $reason = (string) __('capell-url-manager::validation.import_csv_missing');
        } catch (ValidationException $validationException) {
            $reason = $validationException->getMessage();
        }

        throw ValidationException::withMessages([
            ($step->getChildSchema()?->getStatePath() ?? 'mountedActions.0.data') . '.csv_contents' => $reason,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function bindUploadedCsv(array $data): array
    {
        $contents = $data['csv_contents'] ?? null;

        if (is_string($contents) && trim($contents) !== '') {
            return $data;
        }

        return BindRedirectRulesCsvUploadAction::run($data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function redirectRuleDataFromFormData(array $data): RedirectRuleData
    {
        $matchType = self::backedEnumValue($data['match_type'] ?? null, RedirectMatchType::Exact->value);
        $status = self::backedEnumValue($data['status'] ?? null, RedirectRuleStatus::Active->value);

        return new RedirectRuleData(
            sourceUrl: (string) ($data['source_url'] ?? ''),
            targetUrl: (string) ($data['target_url'] ?? ''),
            siteId: self::nullableInt($data['site_id'] ?? null),
            languageId: self::nullableInt($data['language_id'] ?? null),
            statusCode: self::nullableInt($data['status_code'] ?? null) ?? 301,
            matchType: RedirectMatchType::from($matchType),
            status: RedirectRuleStatus::from($status),
            priority: self::nullableInt($data['priority'] ?? null) ?? 0,
            preserveQuery: (bool) ($data['preserve_query'] ?? true),
            notes: is_string($data['notes'] ?? null) && trim($data['notes']) !== '' ? $data['notes'] : null,
        );
    }

    private static function backedEnumValue(mixed $value, string $default): string
    {
        if ($value instanceof BackedEnum) {
            return (string) $value->value;
        }

        return is_string($value) && $value !== '' ? $value : $default;
    }

    private static function nullableInt(mixed $value): ?int
    {
        if ($value instanceof BackedEnum) {
            $value = $value->value;
        }

        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        return is_numeric($value) ? (int) $value : null;
    }

    private static function canViewRedirectRules(): bool
    {
        if (self::userCan(UrlManagerPermission::ViewRedirectRulesPage)) {
            return true;
        }

        return self::canManageRedirectRules();
    }

    private static function canManageRedirectRules(): bool
    {
        return self::userCan(UrlManagerPermission::ManageRedirectRules);
    }

    private static function userCan(UrlManagerPermission $permission): bool
    {
        return UrlManagerAbility::allows($permission);
    }
}
