<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Collection;

/**
 * An authenticated actor for package unit tests, which have no users table
 * with roles: null grants every site, a list grants only those sites.
 *
 * @param  list<int>|null  $siteIds
 */
function urlManagerActor(?array $siteIds = null): User
{
    $actor = new class extends User
    {
        /** @var list<int>|null */
        public ?array $grantedSiteIds = null;

        public function isGlobalAdmin(): bool
        {
            return $this->grantedSiteIds === null;
        }

        /** @return Collection<int, int> */
        public function getAssignedSiteIds(): Collection
        {
            return collect($this->grantedSiteIds ?? []);
        }
    };
    $actor->grantedSiteIds = $siteIds;
    $actor->forceFill(['id' => 1]);

    return $actor;
}

function urlManagerKey(Model $model): int
{
    $key = $model->getKey();

    throw_unless(is_int($key), RuntimeException::class, 'Expected an integer model key.');

    return $key;
}
