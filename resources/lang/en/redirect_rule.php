<?php

declare(strict_types=1);

return [
    'bulk_delete_modal' => [
        'heading' => 'Delete the selected redirects?',
        'description' => 'This permanently removes every selected redirect rule and its recorded visits. Requests to those old URLs then use the remaining rules and routing, and may return a 404. This cannot be undone.',
    ],
    'delete_modal' => [
        'heading' => 'Delete this redirect?',
        'description' => 'This permanently removes the redirect rule. Requests to the old URL then use the remaining rules and routing, and may return a 404. This cannot be undone.',
    ],
    'deleted_page_redirect_target' => 'Redirect visitors to',
    'deleted_page_redirect_target_help' => 'Where visitors to the deleted page go. If empty, it returns 410 Gone, telling search engines the removal is deliberate.',
];
