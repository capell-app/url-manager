<?php

declare(strict_types=1);

namespace Capell\UrlManager\Filament\Pages\Tables;

use Capell\Core\Support\Permissions\SiteAccess;
use Capell\UrlManager\Actions\BuildNotFoundRedirectSuggestionsAction;
use Capell\UrlManager\Actions\ConvertNotFoundOpportunityToRedirectAction;
use Capell\UrlManager\Actions\ImportSeoSuiteBrokenLinksAction;
use Capell\UrlManager\Actions\PrepareRedirectRuleDataAction;
use Capell\UrlManager\Actions\SetNotFoundOpportunityStatusAction;
use Capell\UrlManager\Data\ConvertNotFoundOpportunityData;
use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Data\SeoSuiteBrokenLinkImportResultData;
use Capell\UrlManager\Enums\NotFoundOpportunityStatus;
use Capell\UrlManager\Enums\RedirectOutcome;
use Capell\UrlManager\Enums\UrlManagerPermission;
use Capell\UrlManager\Models\NotFoundOpportunity;
use Capell\UrlManager\Support\UrlManagerAbility;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;

final class NotFoundOpportunitiesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            // Site-scoped editors see only their sites' opportunities; install-wide
            // (site-less) opportunities are for editors with access to every site.
            ->query(fn (): Builder => SiteAccess::current()->scope(NotFoundOpportunity::query()))
            ->emptyStateHeading(__('capell-url-manager::generic.not_found_opportunities_empty'))
            ->emptyStateDescription(__('capell-url-manager::generic.not_found_opportunities_empty_description'))
            ->columns([
                TextColumn::make('source_url')
                    ->label(__('capell-url-manager::table.source_url'))
                    ->searchable()
                    ->sortable()
                    ->copyable(),
                TextColumn::make('suggested_target_url')
                    ->label(__('capell-url-manager::table.suggested_target_url'))
                    ->searchable()
                    ->copyable()
                    ->placeholder(__('capell-url-manager::generic.no_suggestion')),
                TextColumn::make('last_referrer_url')
                    ->label(__('capell-url-manager::table.last_referrer_url'))
                    ->searchable()
                    ->copyable()
                    ->copyableState(static fn (?string $state): ?string => $state)
                    ->formatStateUsing(static fn (?string $state): ?string => $state === null ? null : preg_replace('#^https?://#', '', $state))
                    ->limit(28)
                    ->tooltip(fn (NotFoundOpportunity $record): ?string => $record->last_referrer_url)
                    ->placeholder(__('capell-url-manager::generic.no_referrer')),
                TextColumn::make('status')
                    ->label(__('capell-url-manager::table.status'))
                    ->badge()
                    ->sortable(),
                TextColumn::make('hit_count')
                    ->label(__('capell-url-manager::table.hit_count'))
                    ->numeric()
                    ->sortable(),
                TextColumn::make('last_seen_at')
                    ->label(__('capell-url-manager::table.last_seen_at'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('capell-url-manager::table.status'))
                    ->options(NotFoundOpportunityStatus::class),
            ])
            ->headerActions([
                self::importBrokenLinksAction(),
                self::suggestTargetsAction(),
            ])
            ->recordActions([
                self::convertAction(),
                self::statusAction('ignoreOpportunity', __('capell-url-manager::action.ignore_opportunity'), NotFoundOpportunityStatus::Ignored),
                self::statusAction('reopenOpportunity', __('capell-url-manager::action.reopen_opportunity'), NotFoundOpportunityStatus::Open),
            ])
            ->toolbarActions([
                self::bulkStatusAction('ignoreOpportunities', __('capell-url-manager::action.ignore_opportunities'), NotFoundOpportunityStatus::Ignored),
                self::bulkStatusAction('reopenOpportunities', __('capell-url-manager::action.reopen_opportunities'), NotFoundOpportunityStatus::Open),
            ])
            ->defaultSort('hit_count', 'desc');
    }

    private static function suggestTargetsAction(): Action
    {
        return Action::make('suggestTargets')
            ->label(__('capell-url-manager::action.suggest_targets'))
            ->icon('heroicon-o-light-bulb')
            ->authorize(fn (): bool => self::canManageNotFoundOpportunities() && SiteAccess::current()->isGlobal())
            ->requiresConfirmation()
            ->modalDescription(__('capell-url-manager::action.suggest_targets_description'))
            ->action(function (): void {
                $updated = BuildNotFoundRedirectSuggestionsAction::run();

                Notification::make()
                    ->title(trans_choice('capell-url-manager::action.suggest_targets_result', $updated, ['count' => $updated]))
                    ->success()
                    ->send();
            });
    }

    private static function importBrokenLinksAction(): Action
    {
        return Action::make('importSeoSuiteBrokenLinks')
            ->label(__('capell-url-manager::action.import_broken_links'))
            ->icon('heroicon-o-arrow-down-tray')
            ->authorize(fn (): bool => self::canManageNotFoundOpportunities())
            ->visible(fn (): bool => ImportSeoSuiteBrokenLinksAction::isAvailable())
            ->requiresConfirmation()
            ->modalDescription(__('capell-url-manager::action.import_broken_links_description'))
            ->action(function (): void {
                $result = ImportSeoSuiteBrokenLinksAction::run(SiteAccess::current());

                Notification::make()
                    ->status($result->capacityReached ? 'warning' : 'success')
                    ->title((string) __('capell-url-manager::action.import_broken_links_result', [
                        'created' => $result->created,
                        'tracked' => $result->alreadyTracked,
                    ]))
                    ->body(self::importResultBody($result))
                    ->send();
            });
    }

    private static function importResultBody(SeoSuiteBrokenLinkImportResultData $result): ?string
    {
        $lines = array_filter([
            $result->skippedInvalid > 0 ? (string) __('capell-url-manager::action.import_broken_links_skipped_invalid', ['count' => $result->skippedInvalid]) : null,
            $result->skippedOtherSite > 0 ? (string) __('capell-url-manager::action.import_broken_links_skipped_other_site', ['count' => $result->skippedOtherSite]) : null,
            $result->capacityReached ? (string) __('capell-url-manager::action.import_broken_links_capacity_reached') : null,
        ]);

        return $lines === [] ? null : implode(' ', $lines);
    }

    private static function convertAction(): Action
    {
        return Action::make('convert_to_redirect')
            ->label(__('capell-url-manager::action.convert_to_redirect'))
            ->icon('heroicon-o-arrow-uturn-right')
            ->authorize(fn (): bool => self::canManageNotFoundOpportunities())
            ->visible(fn (NotFoundOpportunity $record): bool => $record->status !== NotFoundOpportunityStatus::Converted)
            ->schema([
                TextInput::make('target_url')
                    ->label(__('capell-url-manager::table.target_url'))
                    ->helperText(__('capell-url-manager::generic.target_url_help'))
                    ->default(fn (NotFoundOpportunity $record): ?string => $record->suggested_target_url)
                    ->required()
                    ->maxLength(2048)
                    ->rules([
                        fn (NotFoundOpportunity $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                            try {
                                PrepareRedirectRuleDataAction::run(new RedirectRuleData(
                                    sourceUrl: $record->source_url,
                                    targetUrl: is_string($value) ? $value : '',
                                    siteId: $record->site_id,
                                    languageId: $record->language_id,
                                ));
                            } catch (InvalidArgumentException $invalidArgumentException) {
                                $fail($invalidArgumentException->getMessage());
                            }
                        },
                    ]),
                Select::make('status_code')
                    ->label(__('capell-url-manager::table.status_code'))
                    ->options(array_map(
                        static fn (int $code): string => RedirectOutcome::forStatusCode($code)->getLabel($code),
                        [301 => 301, 302 => 302, 307 => 307, 308 => 308],
                    ))
                    ->default(301)
                    ->required(),
                TextInput::make('notes')
                    ->label(__('capell-url-manager::table.notes')),
            ])
            ->action(function (NotFoundOpportunity $record, array $data): void {
                ConvertNotFoundOpportunityToRedirectAction::run(new ConvertNotFoundOpportunityData(
                    opportunityId: (int) $record->getKey(),
                    targetUrl: is_string($data['target_url'] ?? null) ? $data['target_url'] : null,
                    statusCode: is_numeric($data['status_code'] ?? null) ? (int) $data['status_code'] : 301,
                    notes: is_string($data['notes'] ?? null) ? $data['notes'] : null,
                ), SiteAccess::current());

                Notification::make()
                    ->title(__('capell-url-manager::action.redirect_created'))
                    ->success()
                    ->send();
            });
    }

    private static function statusAction(string $name, string $label, NotFoundOpportunityStatus $status): Action
    {
        return Action::make($name)
            ->label($label)
            ->authorize(fn (): bool => self::canManageNotFoundOpportunities())
            ->visible(fn (NotFoundOpportunity $record): bool => $record->status !== NotFoundOpportunityStatus::Converted && $record->status !== $status)
            ->action(fn (NotFoundOpportunity $record): int => SetNotFoundOpportunityStatusAction::run($record, $status));
    }

    private static function bulkStatusAction(string $name, string $label, NotFoundOpportunityStatus $status): BulkAction
    {
        return BulkAction::make($name)
            ->label($label)
            ->requiresConfirmation()
            ->authorize(fn (): bool => self::canManageNotFoundOpportunities())
            ->action(fn (Collection $records): int => SetNotFoundOpportunityStatusAction::run($records, $status));
    }

    private static function canManageNotFoundOpportunities(): bool
    {
        return UrlManagerAbility::allows(UrlManagerPermission::ManageNotFoundOpportunities);
    }
}
