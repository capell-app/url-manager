<?php

declare(strict_types=1);

namespace Capell\UrlManager\Enums;

use Filament\Support\Contracts\HasLabel;
use Override;

enum RedirectOutcome: string implements HasLabel
{
    case PermanentMove = 'permanent_move';
    case TemporaryMove = 'temporary_move';
    case Gone = 'gone';

    public static function forStatusCode(int $statusCode): self
    {
        return match ($statusCode) {
            302, 307 => self::TemporaryMove,
            410 => self::Gone,
            default => self::PermanentMove,
        };
    }

    #[Override]
    public function getLabel(?int $statusCode = null): string
    {
        return (string) __('capell-url-manager::generic.' . $this->value, [
            'code' => $statusCode ?? $this->defaultStatusCode(),
        ]);
    }

    public function defaultStatusCode(): int
    {
        return match ($this) {
            self::PermanentMove => 301,
            self::TemporaryMove => 302,
            self::Gone => 410,
        };
    }
}
