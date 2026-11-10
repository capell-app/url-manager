<?php

declare(strict_types=1);

return [
    'redirects' => [
        'allowed_status_codes' => [301, 302, 307, 308, 410],
        'absolute_target_allowed_hosts' => [
            //
        ],
        'allow_app_url_host' => true,
        'max_chain_depth' => 10,
        'regex' => [
            'cache_ttl_seconds' => 300,
            'max_pattern_length' => 512,
            'max_rules_checked' => 100,
        ],
        'create_prefix_redirect_on_parent_move' => true,
    ],

    'hit_recording' => [
        'defer' => true,
        'queue' => false,
        'retention_days' => 365,
    ],

    'not_found' => [
        'capture_middleware_enabled' => true,
        'retention_days' => 180,
        // Misses one client address may record per minute; further misses still
        // return 404 but are not counted, so a scanner cannot flood the table.
        'max_recordings_per_client_per_minute' => 30,
        // Distinct missed URLs kept at most; existing URLs keep counting once full.
        'max_tracked_urls' => 10000,
        'ignored_path_prefixes' => [
            '/admin',
            '/livewire',
            '/_debugbar',
            '/_clockwork',
            '/storage',
        ],
    ],

    // Deprecated: read only by the deprecated BuildCanonicalUrlAction, which no
    // public render uses. Kept so existing published config and direct callers
    // keep working; removed with that action in the next major release.
    'canonical' => [
        'enabled' => true,
        'scheme' => null,
        'host' => null,
        'lowercase_path' => true,
        'trailing_slash' => 'remove',
        'strip_query_keys' => [
            'utm_source',
            'utm_medium',
            'utm_campaign',
            'utm_term',
            'utm_content',
            'gclid',
            'fbclid',
        ],
    ],
];
