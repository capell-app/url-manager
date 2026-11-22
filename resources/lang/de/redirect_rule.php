<?php

declare(strict_types=1);

return [
    'bulk_delete_modal' => [
        'heading' => 'Ausgewählte Weiterleitungen löschen?',
        'description' => 'Dadurch werden alle ausgewählten Weiterleitungsregeln und deren aufgezeichnete Besuche dauerhaft entfernt. Anfragen an diese alten URLs durchlaufen weiterhin die übrigen Routing- und Weiterleitungsregeln und können eine 404-Seite zurückgeben. Dies kann nicht rückgängig gemacht werden.',
    ],
    'delete_modal' => [
        'heading' => 'Diese Weiterleitung löschen?',
        'description' => 'Dadurch wird die Weiterleitungsregel dauerhaft entfernt. Anfragen an die alte URL durchlaufen weiterhin die übrigen Routing- und Weiterleitungsregeln und können eine 404-Seite zurückgeben. Dies kann nicht rückgängig gemacht werden.',
    ],
    'deleted_page_redirect_target' => 'Besucher weiterleiten zu',
    'deleted_page_redirect_target_help' => 'Besucher der gelöschten Seite werden hierhin geleitet. Wenn Sie das Feld leer lassen, antwortet die Adresse mit 410 Gone. Das teilt Suchmaschinen mit, dass die Seite absichtlich entfernt wurde.',
];
