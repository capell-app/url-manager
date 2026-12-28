<?php

declare(strict_types=1);

namespace Capell\UrlManager\Support;

use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Core\Enums\Install\InstallMode;
use Capell\UrlManager\Enums\UrlManagerPermission;
use Illuminate\Support\Facades\Gate;

/** Asks for one of this package's permissions: Capell's roles in an application's own panel, the Gate everywhere else. */
final class UrlManagerAbility
{
    public static function allows(UrlManagerPermission $permission): bool
    {
        return InstallMode::isEmbedded() ? CapellAbility::allows($permission->value) : Gate::allows($permission->value);
    }
}
