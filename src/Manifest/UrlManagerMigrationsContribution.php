<?php

declare(strict_types=1);

namespace Capell\UrlManager\Manifest;

use Capell\Core\Contracts\Extensions\ExtensionContribution;
use Capell\Core\Contracts\Extensions\RunsExtensionMigration;
use Override;

final class UrlManagerMigrationsContribution implements ExtensionContribution, RunsExtensionMigration
{
    #[Override]
    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }
}
