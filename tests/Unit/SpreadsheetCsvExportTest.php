<?php

declare(strict_types=1);

use Capell\UrlManager\Actions\BuildRedirectRulesCsvAction;
use Capell\UrlManager\Actions\ParseRedirectRulesCsvAction;
use Capell\UrlManager\Models\RedirectRule;

it('protects redirect CSV notes without losing import export fidelity', function (string $notes): void {
    $row = [
        'source_url' => '/old', 'source_hash' => hash('sha256', '/old'), 'target_url' => '/new', 'target_hash' => hash('sha256', '/new'), 'site_id' => null, 'language_id' => null,
        'status_code' => 301, 'match_type' => 'exact', 'status' => 'active', 'priority' => 0,
        'preserve_query' => true, 'notes' => $notes,
    ];
    RedirectRule::query()->create($row);
    $csv = BuildRedirectRulesCsvAction::run();
    $lines = array_map(static fn (string $line): array => str_getcsv($line, escape: ''), explode("\n", trim($csv)));
    expect($lines[1][9])->toBe("'" . $notes)
        ->and(ParseRedirectRulesCsvAction::run($csv)[0]['notes'])->toBe($notes)
        ->and(ParseRedirectRulesCsvAction::run($csv)[0]['target_url'])->toBe('/new');
})->with([' =1+1', "'=literal", "'ordinary"]);

it('retains the backslash CSV dialect of unmarked legacy redirect exports', function (): void {
    $stream = fopen('php://temp', 'r+');
    throw_if($stream === false, RuntimeException::class, 'CSV fixture stream is unavailable.');
    $notes = 'Legacy \\"quoted\\" note';
    fputcsv($stream, ['source_url', 'target_url', 'notes'], escape: '\\');
    fputcsv($stream, ['/old', '/new', $notes], escape: '\\');
    rewind($stream);
    $csv = stream_get_contents($stream);
    fclose($stream);
    throw_if($csv === false, RuntimeException::class, 'CSV fixture could not be read.');

    expect(ParseRedirectRulesCsvAction::run($csv)[0]['notes'])->toBe($notes);
});
