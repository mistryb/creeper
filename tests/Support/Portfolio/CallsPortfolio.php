<?php

namespace Tests\Support\Portfolio;

use App\Mcp\Portfolio\Contract;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

/**
 * Calls the portfolio MCP server over HTTP the way a client does, and checks
 * every answer against the contract's JSON Schema. The same in every app.
 */
trait CallsPortfolio
{
    // Obviously fake, and exactly as long as the contract asks for.
    protected string $token = 'fake-portfolio-token-0123456789a';

    protected function usePortfolioToken(): void
    {
        config(['portfolio.token' => $this->token]);

        // An app that mounts the route only with a token has none yet, so read its routes again.
        if (! $this->hasRoute('mcp/portfolio')) {
            Route::group([], base_path('routes/ai.php'));
        }
    }

    protected function hasRoute(string $uri): bool
    {
        return collect(Route::getRoutes()->getRoutes())->contains(fn (\Illuminate\Routing\Route $route) => $route->uri() === $uri);
    }

    /**
     * @param  array<string, string>  $headers
     */
    protected function rpc(string $method, mixed $params = null, ?string $token = null, array $headers = []): TestResponse
    {
        $body = ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, ...$params === null ? [] : ['params' => $params]];

        return $this->sendRaw(json_encode($body), ['Authorization' => 'Bearer '.($token ?? $this->token), ...$headers]);
    }

    /**
     * @param  array<string, string|null>  $headers
     */
    protected function sendRaw(string $body, array $headers = [], string $uri = '/mcp/portfolio'): TestResponse
    {
        return $this->call('POST', $uri, server: $this->transformHeadersToServerVars(array_filter([
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
            ...$headers,
        ], fn (?string $value) => $value !== null)), content: $body);
    }

    /**
     * Call a tool that should answer.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function tool(string $name, array $arguments = []): array
    {
        $result = $this->callTool($name, $arguments);

        $this->assertFalse($result['isError'], $result['content'][0]['text']);
        $this->assertMatchesContract("{$name}_output", $result['content'][0]['text']);

        return $result['structuredContent'];
    }

    /**
     * Call a tool that should fail.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function toolError(string $name, array $arguments, string $code, ?string $field = null): array
    {
        $result = $this->callTool($name, $arguments);

        $this->assertTrue($result['isError'], $result['content'][0]['text']);
        $this->assertMatchesContract('error_output', $result['content'][0]['text']);

        $error = $result['structuredContent']['error'];
        $this->assertSame($code, $error['code'], $error['message']);

        if ($field !== null) {
            $this->assertSame($field, $error['field'] ?? null);
        }

        return $error;
    }

    protected function assertMatchesContract(string $definition, string $json): void
    {
        $validator = new Validator;
        $validator->resolver()->registerRaw(file_get_contents(Contract::path()), 'urn:portfolio-mcp:contract:v1');
        $result = $validator->validate(json_decode($json), "urn:portfolio-mcp:contract:v1#/\$defs/{$definition}");

        $this->assertTrue($result->isValid(), $result->isValid() ? '' : json_encode((new ErrorFormatter)->format($result->error()), JSON_PRETTY_PRINT));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function callTool(string $name, array $arguments): array
    {
        $response = $this->rpc('tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
        $response->assertOk()->assertHeader('Content-Type', 'application/json');
        $result = $response->json('result');

        $this->assertCount(1, $result['content']);
        $this->assertSame('text', $result['content'][0]['type']);
        $this->assertEquals($result['structuredContent'], json_decode($result['content'][0]['text'], true));
        $this->assertLessThanOrEqual(Contract::limit('max_result_bytes'), strlen(json_encode($result['structuredContent'])));

        return $result;
    }
}
