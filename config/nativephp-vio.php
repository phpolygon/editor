<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Local bridge
    |--------------------------------------------------------------------------
    |
    | Lets the MCP server (`php artisan mcp:start editor`) drive the running
    | editor window: loopback only, authenticated with a per-run token kept in
    | a per-user file. The driver forwards bridge requests to this one path.
    | EDITOR_MCP_WINDOW=false turns both ends off.
    |
    */

    'bridge' => [
        'enabled' => (bool) env('EDITOR_MCP_WINDOW', true),
        'path' => 'api/editor/external',
    ],

];
