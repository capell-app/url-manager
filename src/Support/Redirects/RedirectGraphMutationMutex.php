<?php

declare(strict_types=1);

namespace Capell\UrlManager\Support\Redirects;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

final class RedirectGraphMutationMutex
{
    public const string KEY = 'capell-url-manager.redirect-graph-mutation';

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function run(Closure $callback): mixed
    {
        throw_if(
            DB::connection()->transactionLevel() > 0,
            InvalidArgumentException::class,
            __('capell-url-manager::validation.redirect_graph_ambient_transaction'),
        );

        $lock = Cache::lock(
            self::KEY,
            $this->positiveConfigInteger(
                'capell-url-manager.import.lock_lease_seconds',
                300,
                60,
            ),
        );
        $acquired = $lock->block($this->positiveConfigInteger(
            'capell-url-manager.import.lock_wait_seconds',
            10,
        ));

        throw_unless($acquired === true, LogicException::class);

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    private function positiveConfigInteger(string $key, int $default, int $minimum = 1): int
    {
        $value = config($key, $default);

        return is_int($value) ? max($minimum, $value) : $default;
    }
}
