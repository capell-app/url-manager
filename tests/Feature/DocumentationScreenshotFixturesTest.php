<?php

declare(strict_types=1);

use Capell\UrlManager\Providers\UrlManagerServiceProvider;
use Illuminate\View\Factory;
use Illuminate\View\View;

beforeEach(function (): void {
    app()->register(UrlManagerServiceProvider::class, force: true);
    require dirname(__DIR__, 4) . '/workbench/routes/screenshot-fixtures-docs-repairs.php';
    require dirname(__DIR__, 2) . '/workbench/routes/screenshot-fixtures.php';
});

it('registers package views through its service provider', function (): void {
    expect(resolve(Factory::class)->make('capell-url-manager::public.gone'))
        ->toBeInstanceOf(View::class);
});

it('renders documentation fixtures without authoring surfaces', function (): void {
    $screens = [
        '/screenshot-fixtures/url-manager/create-edit-redirect-form',
        '/screenshot-fixtures/url-manager/redirect-import-workflow',
        '/screenshot-fixtures/url-manager/redirect-export-workflow',
        '/screenshot-fixtures/url-manager/redirect-health-snapshot-output',
        '/screenshot-fixtures/url-manager/not-found-opportunities-table',
        '/screenshot-fixtures/url-manager/convert-not-found-opportunity-action',
        '/screenshot-fixtures/url-manager/redirect-conflict-validation-error',
        '/screenshot-fixtures/url-manager/public-redirect-and-gone-output',
        '/screenshot-fixtures/wordpress-importer/wordpress-import-completed-report',
        '/screenshot-fixtures/wordpress-importer/wordpress-import-validation-errors',
        '/screenshot-fixtures/wordpress-importer/wordpress-import-rollback',
        '/screenshot-fixtures/docs-repairs/frontend-optimizer/prune-command-output',
        '/screenshot-fixtures/media-ai/batch-run-output',
        '/screenshot-fixtures/live-chat/after-hours',
    ];

    foreach ($screens as $path) {
        $html = (string) $this->get($path)
            ->assertOk()
            ->assertSee('data-docs-repair-screenshot-fixture', false)
            ->getContent();

        expect($html)
            ->not->toContain('wire:')
            ->not->toContain('filament')
            ->not->toContain('signed')
            ->not->toContain('authoring');
    }
});

it('rejects unknown documentation fixture screens', function (): void {
    $this->get('/screenshot-fixtures/url-manager/unknown')->assertNotFound();
});

it('renders the public Gone screenshot fixture with an authentic 410 response', function (): void {
    $this->get('/screenshot-fixtures/url-manager/public-gone')
        ->assertStatus(410)
        ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
        ->assertSee('This page is no longer available.')
        ->assertDontSee('ticket');
});
