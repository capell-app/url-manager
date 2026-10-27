<?php

declare(strict_types=1);

use Capell\Admin\Support\AdminPanelEntrypoint;
use Capell\UrlManager\Actions\PrepareMixedOpportunitiesScreenshotAction;
use Capell\UrlManager\Actions\PrepareOpenOpportunityScreenshotAction;
use Capell\UrlManager\Actions\PrepareRedirectHealthScreenshotAction;
use Capell\UrlManager\Actions\PrepareSavedRuleScreenshotAction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth'])->get('/screenshot-fixtures/url-manager/saved-rule', static function (): RedirectResponse {
    resolve(PrepareSavedRuleScreenshotAction::class)->handle();

    return redirect('/' . trim(AdminPanelEntrypoint::path(), '/') . '/url-manager/redirects');
});

Route::middleware('web')->get('/screenshot-fixtures/url-manager/public-gone', static fn (): Response => response()->view('capell-url-manager::public.gone', [], Response::HTTP_GONE));

Route::middleware(['web', 'auth'])->get('/screenshot-fixtures/url-manager/health-records', static function (): RedirectResponse {
    resolve(PrepareRedirectHealthScreenshotAction::class)->handle();

    return redirect('/' . trim(AdminPanelEntrypoint::path(), '/') . '/url-manager/redirects');
});

Route::middleware(['web', 'auth'])->get('/screenshot-fixtures/url-manager/open-opportunity', static function (): RedirectResponse {
    resolve(PrepareOpenOpportunityScreenshotAction::class)->handle();

    return redirect('/' . trim(AdminPanelEntrypoint::path(), '/') . '/url-manager/not-found-opportunities');
});

Route::middleware(['web', 'auth'])->get('/screenshot-fixtures/url-manager/mixed-opportunities', static function (): RedirectResponse {
    resolve(PrepareMixedOpportunitiesScreenshotAction::class)->handle();

    return redirect('/' . trim(AdminPanelEntrypoint::path(), '/') . '/url-manager/not-found-opportunities');
});
