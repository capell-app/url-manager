<?php

declare(strict_types=1);

namespace Capell\UrlManager\Support;

use Capell\Admin\Filament\Actions\Page\DeletePageAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Page;
use Filament\Forms\Components\TextInput;

/**
 * Adds the redirect question to the page delete dialog: where visitors of the
 * deleted address should go, prefilled with the nearest published ancestor.
 * Left empty, the address answers 410 Gone.
 */
final class DeletePageRedirectDialog
{
    public const string FIELD = 'redirect_target';

    public static function configure(DeletePageAction $action): void
    {
        $action
            ->fillForm(static fn (Pageable $record): array => [
                self::FIELD => $record instanceof Page ? DeletedPageRedirectOffer::for($record) : null,
            ])
            ->schema([
                TextInput::make(self::FIELD)
                    ->label(__('capell-url-manager::redirect_rule.deleted_page_redirect_target'))
                    ->helperText(__('capell-url-manager::redirect_rule.deleted_page_redirect_target_help'))
                    ->maxLength(2048)
                    ->regex('/^\/(?!\/)[^\s]*$/')
                    ->placeholder('/'),
            ])
            ->before(static function (array $data, Pageable $record): void {
                if (! $record instanceof Page) {
                    return;
                }

                $target = $data[self::FIELD] ?? null;

                resolve(DeletedPageRedirectChoice::class)->remember(
                    DeletedPageRedirectChoice::keyFor($record),
                    is_string($target) ? $target : null,
                    DeletedPageRedirectOffer::for($record),
                );
            });
    }
}
