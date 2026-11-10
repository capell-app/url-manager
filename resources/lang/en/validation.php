<?php

declare(strict_types=1);

return [
    'import_file_too_large' => 'The redirect import file may not be larger than :max KB.',
    'url_empty' => 'URL cannot be empty.',
    'path_must_start_with_slash' => 'Managed URL paths must start with a slash.',
    'self_redirect' => 'A redirect cannot point to itself.',
    'status_code_invalid' => 'Redirect status code must be one of the configured allowed redirect codes.',
    'regex_required' => 'Regex redirect sources must not be empty.',
    'regex_invalid' => 'Regex redirect sources must be valid PHP regular expressions.',
    'regex_too_long' => 'Regex redirect sources may not be longer than :max characters.',
    'absolute_target_host_not_allowed' => 'Absolute redirect targets to :host are not allowed.',
    'redirect_loop' => 'This redirect would create a redirect loop or chain cycle.',
    'not_found_opportunity_missing' => '404 opportunity was not found.',
    'not_found_opportunity_target_required' => 'A target URL is required to convert a 404 opportunity.',
    'csv_row_error' => 'Row :row: :message',
    'csv_required_field' => 'The :field field is required.',
    'csv_field_invalid' => 'The :field field has an invalid value.',
    'csv_temp_stream_failed' => 'Could not open a temporary CSV stream.',
    'import_source_value_invalid' => 'Redirect import source values must be strings, numbers, booleans, or null.',
    'import_duplicate_rule' => 'This rule duplicates row :row.',
    'import_competing_rule' => 'This rule competes with row :row for the same redirect source and scope.',
    'import_source_digest_mismatch' => 'The redirect import source changed after the plan was built.',
    'import_plan_digest_mismatch' => 'The redirect import plan was changed after validation.',
    'import_plan_invalid' => 'The redirect import plan contains validation errors.',
    'import_plan_stale' => 'Redirect rules changed after the import plan was built. Build a fresh plan before applying it.',
    'redirect_graph_ambient_transaction' => 'Redirect rules cannot be changed inside an existing database transaction.',
    'import_scope_not_found' => 'The :field scope ID :id must identify an existing record.',
    'import_review_required' => 'Review a non-empty CSV and resolve every row needing attention before applying.',
    'site_not_authorised' => 'You can only manage 404 opportunities for sites you are assigned to. Ask an administrator for access to this site.',
];
