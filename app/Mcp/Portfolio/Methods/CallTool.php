<?php

namespace App\Mcp\Portfolio\Methods;

use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\Server\Contracts\Method;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\ToolInvoker;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

/**
 * Finds the tool and calls it. The package's own version breaks on a name
 * that isn't a string (1.1) and on the contract's input schemas (1.4).
 */
final class CallTool implements Method
{
    public function handle(JsonRpcRequest $request, ServerContext $context): \Generator|JsonRpcResponse
    {
        $name = $request->params['name'] ?? null;

        if (! is_string($name)) {
            throw new JsonRpcException('Invalid params: The [name] member must be a string.', -32602, $request->id);
        }

        $tool = $context->tools()->first(fn (Tool $tool) => $tool->name() === $name)
            ?? throw new JsonRpcException("Tool [{$name}] not found.", -32602, $request->id);

        return (new ToolInvoker)->invoke($tool, $request);
    }
}
