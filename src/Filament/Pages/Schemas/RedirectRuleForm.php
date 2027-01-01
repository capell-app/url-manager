<?php

declare(strict_types=1);

namespace Capell\UrlManager\Filament\Pages\Schemas;

use BackedEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\UrlManager\Actions\NormalizeManagedUrlAction;
use Capell\UrlManager\Actions\PrepareRedirectRuleDataAction;
use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Enums\RedirectMatchType;
use Capell\UrlManager\Enums\RedirectOutcome;
use Capell\UrlManager\Enums\RedirectRuleStatus;
use Capell\UrlManager\Enums\RedirectStatusCode;
use Capell\UrlManager\Models\RedirectRule;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

final class RedirectRuleForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(['default' => 1, 'lg' => 2])
            ->schema([
                TextInput::make('source_url')
                    ->label(__('capell-url-manager::table.source_url'))
                    ->helperText(__('capell-url-manager::generic.source_url_help'))
                    ->required()
                    ->maxLength(2048)
                    ->rules([
                        fn (Get $get, ?RedirectRule $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
                            $matchType = RedirectMatchType::from(self::backedEnumValue($get('match_type'), RedirectMatchType::Exact->value));
                            $value = is_string($value) ? $value : '';

                            try {
                                $sourceUrl = $matchType === RedirectMatchType::Regex
                                    ? PrepareRedirectRuleDataAction::make()->normalizeRegexSource($value)
                                    : NormalizeManagedUrlAction::run($value);
                            } catch (InvalidArgumentException $invalidArgumentException) {
                                $fail($invalidArgumentException->getMessage());

                                return;
                            }

                            $taken = RedirectRule::query()
                                ->where('site_scope_key', $record instanceof RedirectRule ? $record->site_id ?? 0 : self::nullableInt($get('site_id')) ?? 0)
                                ->where('language_scope_key', $record instanceof RedirectRule ? $record->language_id ?? 0 : self::nullableInt($get('language_id')) ?? 0)
                                ->where('source_hash', hash('sha256', $sourceUrl))
                                ->where('match_type', $matchType->value)
                                ->when($record instanceof RedirectRule, fn (Builder $query): Builder => $query->whereKeyNot($record?->getKey()))
                                ->exists();

                            if ($taken) {
                                $fail((string) __('capell-url-manager::validation.redirect_already_exists'));
                            }
                        },
                    ])
                    ->columnSpanFull(),
                Select::make('outcome')
                    ->label(__('capell-url-manager::table.outcome'))
                    ->enum(RedirectOutcome::class)
                    ->options(function (Get $get): array {
                        $statusCode = self::nullableInt($get('status_code')) ?? 301;
                        $selected = RedirectOutcome::forStatusCode($statusCode);
                        $options = [];
                        foreach (RedirectOutcome::cases() as $outcome) {
                            $options[$outcome->value] = $outcome->getLabel($outcome === $selected ? $statusCode : null);
                        }

                        return $options;
                    })
                    ->helperText(fn (Get $get): string => (string) __('capell-url-manager::generic.' . RedirectOutcome::forStatusCode(self::nullableInt($get('status_code')) ?? 301)->value . '_helper'))
                    ->default(RedirectOutcome::PermanentMove->value)
                    ->afterStateHydrated(function (Select $component, Get $get): void {
                        $component->state(RedirectOutcome::forStatusCode(self::nullableInt($get('status_code')) ?? 301)->value);
                    })
                    ->live()
                    ->afterStateUpdated(function (RedirectOutcome|string|null $state, Set $set): void {
                        $outcome = $state instanceof RedirectOutcome ? $state : (RedirectOutcome::tryFrom($state ?? '') ?? RedirectOutcome::PermanentMove);
                        $set('status_code', $outcome->defaultStatusCode());
                    })
                    ->dehydrated(false)
                    ->required()
                    ->columnSpanFull(),
                TextInput::make('target_url')
                    ->label(__('capell-url-manager::table.target_url'))
                    ->helperText(__('capell-url-manager::generic.target_url_help'))
                    ->required(fn (Get $get): bool => self::nullableInt($get('status_code')) !== 410)
                    ->visible(fn (Get $get): bool => self::nullableInt($get('status_code')) !== 410)
                    ->maxLength(2048)
                    ->rules([
                        fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                            try {
                                PrepareRedirectRuleDataAction::run(self::redirectRuleDataFromFormState($get));
                            } catch (InvalidArgumentException $invalidArgumentException) {
                                $fail($invalidArgumentException->getMessage());
                            }
                        },
                    ])
                    ->columnSpanFull(),
                Select::make('site_id')
                    ->label(__('capell-url-manager::generic.site_scope'))
                    ->options(fn (): array => SiteAccess::current()->query(Site::class)->orderBy('name')->pluck('name', 'id')->all())
                    ->placeholder(fn (): string => (string) __('capell-url-manager::generic.all_sites'))
                    ->helperText(fn (string $operation): string => $operation === 'create' ? (string) __('capell-url-manager::generic.site_scope_help') : (string) __('capell-url-manager::generic.scope_fixed_help'))
                    ->required(fn (): bool => ! SiteAccess::current()->isGlobal())
                    ->disabled(fn (string $operation): bool => $operation !== 'create')
                    ->dehydrated(fn (string $operation): bool => $operation === 'create')
                    ->default(fn (): ?int => ($ids = SiteAccess::current()->allowedSiteIds()) !== null && count($ids) === 1 ? $ids[0] : null),
                Select::make('language_id')
                    ->label(__('capell-url-manager::generic.language_scope'))
                    ->options(fn (): array => Language::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->placeholder(fn (): string => (string) __('capell-url-manager::generic.all_languages'))
                    ->helperText(fn (string $operation): string => $operation === 'create' ? (string) __('capell-url-manager::generic.language_scope_help') : (string) __('capell-url-manager::generic.scope_fixed_help'))
                    ->disabled(fn (string $operation): bool => $operation !== 'create')
                    ->dehydrated(fn (string $operation): bool => $operation === 'create'),
                Section::make(__('capell-url-manager::generic.advanced'))
                    ->collapsed()
                    ->columns(['default' => 1, 'lg' => 2])
                    ->columnSpanFull()
                    ->schema([
                        Select::make('status_code')
                            ->label(__('capell-url-manager::table.status_code'))
                            ->options(RedirectStatusCode::class)
                            ->default(RedirectStatusCode::MovedPermanently->value)
                            ->live()
                            ->afterStateUpdated(function (mixed $state, Set $set): void {
                                $set('outcome', RedirectOutcome::forStatusCode(self::nullableInt($state) ?? 301)->value);
                            })
                            ->required(),
                        Select::make('match_type')
                            ->label(__('capell-url-manager::table.match_type'))
                            ->helperText(__('capell-url-manager::generic.match_type_help'))
                            ->options(RedirectMatchType::class)
                            ->default(RedirectMatchType::Exact->value)
                            ->required(),
                        Select::make('status')
                            ->label(__('capell-url-manager::table.status'))
                            ->helperText(__('capell-url-manager::generic.status_help'))
                            ->options(RedirectRuleStatus::class)
                            ->default(RedirectRuleStatus::Active->value)
                            ->required(),
                        TextInput::make('priority')
                            ->label(__('capell-url-manager::table.priority'))
                            ->integer()
                            ->default(0)
                            ->minValue(-1000)
                            ->maxValue(1000)
                            ->helperText(__('capell-url-manager::generic.priority_help')),
                        Toggle::make('preserve_query')
                            ->label(__('capell-url-manager::table.preserve_query'))
                            ->helperText(__('capell-url-manager::generic.preserve_query_help'))
                            ->default(true),
                        Textarea::make('notes')
                            ->label(__('capell-url-manager::table.notes'))
                            ->helperText(__('capell-url-manager::generic.notes_help'))
                            ->rows(3)
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    private static function redirectRuleDataFromFormState(Get $get): RedirectRuleData
    {
        $matchType = self::backedEnumValue($get('match_type'), RedirectMatchType::Exact->value);
        $status = self::backedEnumValue($get('status'), RedirectRuleStatus::Active->value);

        return new RedirectRuleData(
            sourceUrl: (string) ($get('source_url') ?? ''),
            targetUrl: (string) ($get('target_url') ?? ''),
            siteId: self::nullableInt($get('site_id')),
            languageId: self::nullableInt($get('language_id')),
            statusCode: self::nullableInt($get('status_code')) ?? 301,
            matchType: RedirectMatchType::from($matchType),
            status: RedirectRuleStatus::from($status),
            priority: self::nullableInt($get('priority')) ?? 0,
            preserveQuery: (bool) ($get('preserve_query') ?? true),
            notes: is_string($get('notes')) && trim($get('notes')) !== '' ? $get('notes') : null,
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
}
