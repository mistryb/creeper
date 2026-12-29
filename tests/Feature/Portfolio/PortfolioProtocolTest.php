<?php

namespace Tests\Feature\Portfolio;

use App\Mcp\Portfolio\Contract;
use App\Mcp\Portfolio\PortfolioServer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Portfolio\CallsPortfolio;
use Tests\Support\Portfolio\ExamplePortfolio;
use Tests\TestCase;

/**
 * The shared part of the portfolio MCP server: who gets in, and how it speaks
 * MCP. The same in every app.
 */
class PortfolioProtocolTest extends TestCase
{
    use CallsPortfolio;

    protected function setUp(): void
    {
        parent::setUp();

        config(['portfolio.definition' => ExamplePortfolio::class]);
        $this->usePortfolioToken();
        ExamplePortfolio::createTables();
    }

    protected function tearDown(): void
    {
        ExamplePortfolio::dropTables();

        parent::tearDown();
    }

    /**
     * @return array<string, array{?string, ?string}>
     */
    public static function refused(): array
    {
        $good = 'fake-portfolio-token-0123456789a';

        return [
            'no token' => [$good, null],
            'an empty token' => [$good, 'Bearer '],
            'a wrong token' => [$good, 'Bearer '.str_repeat('x', 32)],
            'part of the token' => [$good, 'Bearer '.substr($good, 0, 31)],
            'another scheme' => [$good, 'Basic '.$good],
            'no server token' => [null, 'Bearer '.$good],
            'no server token and an empty one' => [null, 'Bearer '],
            'an empty server token' => ['', 'Bearer '],
            'a blank server token' => [str_repeat(' ', 40), 'Bearer '.str_repeat(' ', 40)],
            'a server token that is too short' => [substr($good, 0, 31), 'Bearer '.substr($good, 0, 31)],
        ];
    }

    #[DataProvider('refused')]
    public function test_every_refusal_is_the_same_401(?string $serverToken, ?string $header): void
    {
        config(['portfolio.token' => $serverToken]);

        foreach (['initialize', 'tools/list', 'tools/call', 'no/such/method'] as $method) {
            $response = $this->sendRaw(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method]), ['Authorization' => $header]);

            $response->assertStatus(401)->assertHeader('WWW-Authenticate', 'Bearer')->assertExactJson(['message' => 'Unauthorized.']);
        }
    }

    public function test_an_app_can_have_no_route_at_all_until_there_is_a_token(): void
    {
        foreach ([null, '', '   '] as $nothing) {
            config(['portfolio.token' => $nothing]);
            PortfolioServer::mount('mcp/optional', onlyWithToken: true);
            $this->assertFalse($this->hasRoute('mcp/optional'));
        }

        // Too short is a mistake to be told about, not a server that is off.
        config(['portfolio.token' => 'short']);
        PortfolioServer::mount('mcp/optional', onlyWithToken: true);
        $body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        $this->sendRaw($body, ['Authorization' => 'Bearer short'], '/mcp/optional')->assertStatus(401);

        $this->usePortfolioToken();
        $this->sendRaw($body, ['Authorization' => "Bearer {$this->token}"], '/mcp/optional')->assertOk();
        $this->sendRaw($body, uri: '/mcp/optional')->assertStatus(401);
    }

    public function test_the_token_is_only_read_from_the_header(): void
    {
        $body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);

        $this->sendRaw($body, uri: "/mcp/portfolio?token={$this->token}&access_token={$this->token}")->assertStatus(401);
        $this->sendRaw($body, ['Authorization' => "bearer {$this->token}"])->assertOk();
    }

    public function test_the_token_is_checked_before_anything_else_answers(): void
    {
        $this->rpc('tools/list', token: 'wrong', headers: ['MCP-Protocol-Version' => '1999-01-01'])->assertStatus(401);
        $this->sendRaw('not json')->assertStatus(401);
    }

    public function test_failed_attempts_are_limited_per_address_without_locking_out_the_client(): void
    {
        foreach (range(1, 10) as $attempt) {
            $this->rpc('tools/list', token: 'wrong')->assertStatus(401);
        }

        $blocked = $this->rpc('tools/list', token: 'wrong')->assertStatus(429);
        $this->assertGreaterThan(0, (int) $blocked->headers->get('Retry-After'));
        $this->assertLessThanOrEqual(60, (int) $blocked->headers->get('Retry-After'));

        // Same address, right token.
        $this->rpc('tools/list')->assertOk();

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->rpc('tools/list', token: 'wrong')->assertStatus(401);
        $this->travel(61)->seconds();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->rpc('tools/list', token: 'wrong')->assertStatus(401);
    }

    public function test_a_valid_token_gets_120_requests_a_minute(): void
    {
        foreach (range(1, 120) as $request) {
            $this->rpc('ping')->assertOk();
        }

        $this->rpc('ping')->assertStatus(429)->assertHeader('Retry-After');
        $this->travel(61)->seconds();
        $this->rpc('ping')->assertOk();
    }

    public function test_get_and_delete_are_not_allowed(): void
    {
        $this->get('/mcp/portfolio')->assertStatus(405);
        $this->delete('/mcp/portfolio')->assertStatus(405);
    }

    public function test_it_lists_exactly_the_five_read_only_tools_of_the_contract(): void
    {
        $contract = json_decode(file_get_contents(Contract::path()));
        $expected = array_map(function ($tool) {
            unset($tool->outputSchema);

            return $tool;
        }, $contract->tools);

        // Even when a caller asks for smaller pages.
        foreach ([null, ['per_page' => 2], ['cursor' => base64_encode('{"offset":3}')]] as $params) {
            $result = json_decode($this->rpc('tools/list', $params)->assertOk()->getContent())->result;

            $this->assertObjectNotHasProperty('nextCursor', $result);
            $this->assertEquals($expected, $result->tools);
        }

        $this->assertSame(
            ['app_info', 'metrics_overview', 'metrics_timeseries', 'search_records', 'get_record'],
            array_map(fn ($tool) => $tool->name, $result->tools),
        );

        foreach ($result->tools as $tool) {
            $this->assertTrue($tool->annotations->readOnlyHint, $tool->name);
            $this->assertFalse($tool->annotations->destructiveHint, $tool->name);
        }
    }

    public function test_the_contract_check_in_these_tests_can_fail(): void
    {
        $info = json_encode([...$this->tool('app_info'), 'extra' => true]);

        $this->expectException(AssertionFailedError::class);
        $this->assertMatchesContract('app_info_output', $info);
    }

    public function test_no_tool_writes_to_the_database(): void
    {
        DB::table('example_people')->insert(['name' => 'Ann', 'created_at' => now()->subDay()]);
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = $query->sql;
        });

        $this->tool('app_info');
        $this->assertSame([], $statements, 'app_info should not query the database.');

        $this->tool('metrics_overview');
        $this->tool('metrics_timeseries', ['metric' => 'users_new']);
        $this->tool('search_records', ['type' => 'person']);
        $this->tool('get_record', ['type' => 'person', 'id' => '1']);

        $this->assertNotEmpty($statements);

        foreach ($statements as $sql) {
            $this->assertStringStartsWith('select', strtolower($sql));
        }
    }

    public function test_app_info_does_not_wake_the_database_when_the_cache_lives_there(): void
    {
        $path = sys_get_temp_dir().'/portfolio-'.Str::random(8);
        config(['cache.default' => 'database', 'cache.stores.file.path' => $path, 'cache.stores.file.lock_path' => $path]);
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $this->tool('app_info');
        $this->rpc('tools/list', token: 'wrong')->assertStatus(401);

        $this->assertSame(0, $queries);
        app('files')->deleteDirectory($path);
    }

    public function test_it_is_stateless_and_sits_outside_the_session(): void
    {
        $response = $this->rpc('tools/call', ['name' => 'app_info', 'arguments' => (object) []], headers: ['Mcp-Session-Id' => 'made-up']);

        $response->assertOk()->assertJsonPath('jsonrpc', '2.0')->assertJsonPath('id', 1);
        $this->assertSame([], $response->headers->getCookies());

        // Without arguments at all.
        $this->rpc('tools/call', ['name' => 'app_info'])->assertOk()->assertJsonPath('result.isError', false);
    }

    public function test_it_answers_initialize_and_notifications(): void
    {
        $this->rpc('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1']])
            ->assertOk()
            ->assertJsonPath('result.protocolVersion', '2025-06-18')
            ->assertJsonPath('result.serverInfo.name', 'Example App portfolio')
            ->assertJsonPath('result.capabilities', ['tools' => ['listChanged' => false]]);

        $response = $this->sendRaw('{"jsonrpc":"2.0","method":"notifications/initialized"}', ['Authorization' => "Bearer {$this->token}"]);
        $response->assertStatus(202);
        $this->assertSame('', $response->getContent());
    }

    public function test_unknown_methods_are_not_found(): void
    {
        foreach (['no/such/method', 'resources/list', 'prompts/list', 'subscriptions/listen', 'completion/complete'] as $method) {
            $this->rpc($method)->assertJsonPath('error.code', -32601);
        }
    }

    public function test_malformed_messages_get_json_rpc_errors(): void
    {
        config(['app.debug' => true]);
        $auth = ['Authorization' => "Bearer {$this->token}"];

        $this->sendRaw('{', $auth)->assertJsonPath('error.code', -32700);

        foreach (['5', '"x"', 'null', '[]', '[{"jsonrpc":"2.0","id":1,"method":"tools/list"}]', '{"jsonrpc":"2.0","id":null,"method":"tools/list"}'] as $body) {
            $this->sendRaw($body, $auth)->assertJsonPath('error.code', -32600);
        }

        foreach ([['name' => 'delete_everything'], ['name' => ['app_info']], ['arguments' => (object) []], ['name' => 'app_info', 'arguments' => [1, 2]], ['name' => 'app_info', 'arguments' => 'x']] as $params) {
            $this->rpc('tools/call', $params)->assertJsonPath('error.code', -32602);
        }
    }

    public function test_undeclared_inputs_are_refused(): void
    {
        $this->toolError('app_info', ['verbose' => true], 'invalid_input', 'verbose');
        $this->toolError('metrics_overview', ['days' => 7], 'invalid_input', 'days');
        $this->toolError('metrics_timeseries', ['metric' => 'users_new', 'period' => 'x'], 'invalid_input', 'period');
        $this->toolError('search_records', ['type' => 'person', 'offset' => 3], 'invalid_input', 'offset');
        $this->toolError('get_record', ['type' => 'person', 'id' => '1', 'fields' => 'secret'], 'invalid_input', 'fields');

        $error = $this->toolError('app_info', [str_repeat('X', 200) => 1], 'invalid_input');
        $this->assertArrayNotHasKey('field', $error);
    }

    public function test_bad_inputs_get_the_error_object(): void
    {
        $this->toolError('metrics_timeseries', [], 'invalid_input', 'metric');
        $this->toolError('metrics_timeseries', ['metric' => 'users_new', 'bucket' => 'hour'], 'invalid_input', 'bucket');
        $this->toolError('metrics_timeseries', ['metric' => 5], 'invalid_input', 'metric');
        $this->toolError('metrics_timeseries', ['metric' => "users_new\n"], 'invalid_input', 'metric');
        $this->toolError('search_records', [], 'invalid_input', 'type');
        $this->toolError('search_records', ['type' => 'person', 'limit' => 0], 'invalid_input', 'limit');
        $this->toolError('search_records', ['type' => 'person', 'limit' => 51], 'invalid_input', 'limit');
        $this->toolError('search_records', ['type' => 'person', 'limit' => '5'], 'invalid_input', 'limit');
        $this->toolError('search_records', ['type' => 'person', 'limit' => 2.5], 'invalid_input', 'limit');
        $this->toolError('search_records', ['type' => 'article', 'query' => ''], 'invalid_input', 'query');
        $this->toolError('search_records', ['type' => 'article', 'query' => str_repeat('é', 201)], 'invalid_input', 'query');
        $this->toolError('search_records', ['type' => 'article', 'query' => "a\0b"], 'invalid_input', 'query');
        $this->toolError('search_records', ['type' => 'article', 'filters' => ['title']], 'invalid_input', 'filters');
        $this->toolError('search_records', ['type' => 'article', 'filters' => 'title'], 'invalid_input', 'filters');
        $this->toolError('get_record', ['type' => 'person'], 'invalid_input', 'id');
        $this->toolError('get_record', ['type' => 'person', 'id' => 1], 'invalid_input', 'id');
        $this->toolError('get_record', ['type' => 'person', 'id' => 'a b'], 'invalid_input', 'id');

        $error = $this->toolError('metrics_timeseries', ['metric' => 'signups'], 'unknown_metric', 'metric');
        $this->assertContains('users_new', $error['allowed']);
        $this->assertSame(['person', 'article'], $this->toolError('search_records', ['type' => 'invoice'], 'unknown_type', 'type')['allowed']);
        $this->toolError('get_record', ['type' => 'invoice', 'id' => '1'], 'unknown_type', 'type');
    }

    public function test_an_internal_error_says_nothing_about_the_inside(): void
    {
        config(['app.debug' => true]);
        DB::statement('drop table example_people');

        $error = $this->toolError('search_records', ['type' => 'person'], 'internal_error');

        $this->assertStringNotContainsStringIgnoringCase('example_people', json_encode($error));
        $this->assertStringNotContainsStringIgnoringCase('sql', json_encode($error));
    }
}
