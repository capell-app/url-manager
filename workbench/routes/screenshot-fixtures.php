<?php

declare(strict_types=1);

use Capell\Admin\Support\AdminPanelEntrypoint;
use Capell\UrlManager\Actions\PrepareSavedRuleScreenshotAction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth'])->get('/screenshot-fixtures/url-manager/saved-rule', static function (): RedirectResponse {
    app(PrepareSavedRuleScreenshotAction::class)->handle();

    return redirect('/' . trim(AdminPanelEntrypoint::path(), '/') . '/url-manager/redirects');
});
