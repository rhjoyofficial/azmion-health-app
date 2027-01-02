<?php

declare(strict_types=1);

return [

    /*
    | Where a table (a report, the list for the bank) is written before it is handed over: App\Core\Sheets\SheetFolder. A folder of its own,
    | because everything in it that is older than an hour is taken away.
    */
    'folder' => storage_path('framework/cache/sheets'),

];
