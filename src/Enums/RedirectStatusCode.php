<?php

declare(strict_types=1);

namespace Capell\UrlManager\Enums;

use Filament\Support\Contracts\HasLabel;

enum RedirectStatusCode: int implements HasLabel
{
    case MovedPermanently = 301;
    case Found = 302;
    case TemporaryRedirect = 307;
    case PermanentRedirect = 308;
    case Gone = 410;

    public function getLabel(): string
    {
        return (string) $this->value;
    }
}
