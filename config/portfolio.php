<?php

use App\Mcp\AppPortfolio;

/*
|--------------------------------------------------------------------------
| Portfolio MCP server
|--------------------------------------------------------------------------
|
| The read-only MCP server at /mcp/portfolio that the operator's own agents
| read this app through. It is the same in every app: what this app
| shows is declared in the definition class.
|
*/

return [

    // Random, at least 32 characters, used for nothing else. While it is unset or too short every request gets a 401.
    'token' => env('PORTFOLIO_MCP_TOKEN'),

    // The one class that differs per app: app info, metrics and record types.
    'definition' => AppPortfolio::class,

    // Cache store for the rate limits. Null uses the app's default store, or `file` if that one is
    // the database, so a health check through app_info never wakes a sleeping database.
    'rate_limit_store' => env('PORTFOLIO_MCP_RATE_LIMIT_STORE'),

];
