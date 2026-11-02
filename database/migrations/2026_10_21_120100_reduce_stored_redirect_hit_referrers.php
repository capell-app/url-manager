<?php

declare(strict_types=1);

use Capell\UrlManager\Actions\ReduceStoredReferrersAction;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Earlier versions stored the raw Referer header, query string included. Reduce
     * every stored value to the referring page, exactly as new hits are recorded;
     * a value the rules reject is cleared. The work is chunked by id, one short
     * transaction per chunk, and can be repeated safely: `url-manager:reduce-referrers`
     * runs it again, which is needed once after a rolling deploy because release code
     * that predates this change can write raw values until it is switched out.
     */
    public function up(): void
    {
        resolve(ReduceStoredReferrersAction::class)->reduceRedirectHits();
    }

    /**
     * The original headers are not kept anywhere, so there is nothing to restore;
     * the reduced values stay as they are.
     *
     * @migration-forward-only Raw referrer query strings are permanently removed for privacy.
     */
    public function down(): void {}
};
