<?php

namespace App\Mcp\Portfolio\Methods;

use Laravel\Mcp\Server\Contracts\Method;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

/**
 * Every tool on one page. The package's own version lets a caller ask for
 * smaller pages, and the contract has none.
 */
final class ListTools implements Method
{
    public function handle(JsonRpcRequest $request, ServerContext $context): JsonRpcResponse
    {
        return JsonRpcResponse::result($request->id, ['tools' => $context->tools()->values()->toArray()]);
    }
}
