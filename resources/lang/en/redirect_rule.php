<?php

declare(strict_types=1);

return [
    'bulk_delete_modal' => [
        'heading' => 'Delete the selected redirects?',
        'description' => 'This permanently removes every selected redirect rule and its recorded visits. Requests to those old URLs will continue through the remaining routing and redirect rules and may return a 404 page. This cannot be undone.',
    ],
    'delete_modal' => [
        'heading' => 'Delete this redirect?',
        'description' => 'This permanently removes the redirect rule. Requests to the old URL will continue through the remaining routing and redirect rules and may return a 404 page. This cannot be undone.',
    ],
    'deleted_page_redirect_target' => 'Redirect visitors to',
    'deleted_page_redirect_target_help' => 'Visitors to the deleted page go here. Leave empty and the address answers 410 Gone, which tells search engines the page was removed on purpose.',
];
