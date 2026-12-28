<?php

namespace Tests\Feature\Portfolio;

use App\Enums\DigestFrequency;
use App\Enums\Plan;
use App\Models\ApiKey;
use App\Models\Business;
use App\Models\Competitor;
use App\Models\CompetitorDiscovery;
use App\Models\Digest;
use App\Models\LoginCode;
use App\Models\SampleCreep;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Portfolio\CallsPortfolio;
use Tests\TestCase;

/**
 * What this app itself shows on the portfolio MCP server: the metrics,
 * records and fields in App\Mcp\AppPortfolio. The rest of the server is
 * tested by the other files in this folder, which are the same in every app.
 */
class AppPortfolioTest extends TestCase
{
    use CallsPortfolio, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->usePortfolioToken();
        $this->travelTo(Carbon::parse('2026-12-20 12:00:00', 'UTC'));
    }

    /**
     * One row for every record type, filled in as far as possible. Exactly one in each
     * table of shownColumns(), so give factories this user instead of letting them make their own.
     */
    private function seedOneOfEach(): void
    {
        $user = User::factory()->create(['name' => 'Planted Person', 'email' => 'planted.person@planted-mail.com']);
        $key = ApiKey::factory()->for($user)->create();
        $business = Business::factory()->for($user)->create(['name' => 'Planted Trading', 'api_key_id' => $key->id, 'last_digest_at' => now()]);
        Competitor::factory()->for($business)->discovered()->create();
        CompetitorDiscovery::factory()->for($business)->create(['api_key_id' => $key->id]);
        Digest::factory()->for($business)->sent()->create(['api_key_id' => $key->id]);

        // Next to them: ways in, what people pay with, and what visitors asked for.
        LoginCode::factory()->create();
        DB::table('sessions')->insert(['id' => 'x', 'user_id' => $user->id, 'payload' => 'x', 'last_activity' => now()->timestamp]);
        $subscription = subscribe($user, Plan::Single);
        $subscription->items()->create(['stripe_id' => 'si_fake', 'stripe_product' => 'prod_fake', 'stripe_price' => 'price_fake', 'quantity' => 1]);
        $sample = SampleCreep::factory()->succeeded()->create();
        $sample->requests()->forceCreate(['host' => $sample->host, 'visitor' => 'x', 'fresh' => true]);
    }

    /**
     * The columns a caller may see something of, by table. Everything else in these tables must stay hidden.
     * Add the tables behind every record type, and the ones next to them that hold secrets.
     *
     * @return array<string, list<string>>
     */
    private function shownColumns(): array
    {
        return [
            'users' => ['id', 'name', 'email', 'created_at'],
            'businesses' => ['id', 'user_id', 'name', 'digest_frequency', 'last_digest_at', 'created_at'],
            'digests' => ['id', 'business_id', 'status', 'period_start', 'period_end', 'sent_at', 'created_at'],
            'competitors' => [],
            'competitor_discoveries' => [],
            'api_keys' => [],
            'login_codes' => [],
            'sessions' => [],
            'subscriptions' => [],
            'subscription_items' => [],
            // Not shown either, but the key between these two can't be overwritten.
            'sample_creeps' => ['id'],
            'sample_creep_requests' => ['sample_creep_id'],
        ];
    }

    /**
     * The whole allowlist. Showing something new has to be a decision, so it has to be made here too.
     */
    public function test_only_these_records_and_fields_are_shown(): void
    {
        $info = $this->tool('app_info');
        $fields = array_map(fn (array $type) => array_column($type['fields'], 'masking', 'key'), array_column($info['record_types'], null, 'key'));

        $this->assertStringNotContainsString('TODO', json_encode($info));
        $this->assertSame('creeper', $info['app']['key']);
        $this->assertSame('digests_written', $info['key_metric']);
        $this->assertSame(['users_total', 'users_new', 'users_active', 'revenue', 'digests_written'], array_column($info['metrics'], 'key'));
        $this->assertSame([
            'user' => ['name' => 'name', 'email' => 'email', 'created_at' => 'none'],
            'business' => [
                'name' => 'name', 'user_id' => 'none', 'digest_frequency' => 'none',
                'competitors_count' => 'none', 'last_digest_at' => 'none', 'created_at' => 'none',
            ],
            'digest' => [
                'business_id' => 'none', 'status' => 'none', 'period_start' => 'none',
                'period_end' => 'none', 'sent_at' => 'none', 'created_at' => 'none',
            ],
        ], $fields);
    }

    public function test_new_users_in_the_last_30_days_match_the_database(): void
    {
        // The period is exactly 30 x 24 hours, so it began on 20 November at 12:00.
        foreach (['2025-01-01 10:00:00', '2026-11-20 11:59:59', '2026-11-20 12:00:00', '2026-12-01 10:00:00', '2026-12-19 23:59:59'] as $time) {
            User::factory()->create(['created_at' => $time]);
        }

        $metrics = $this->tool('metrics_overview')['metrics'];

        $this->assertSame(3, $metrics['users_new']['value']);
        $this->assertSame(DB::table('users')->where('created_at', '>=', now()->subDays(30))->count(), $metrics['users_new']['value']);
        $this->assertSame(DB::table('users')->count(), $metrics['users_total']['value']);
        $this->assertSame('not_tracked', $metrics['users_active']['reason']);
    }

    public function test_the_numbers_match_the_admin_panel(): void
    {
        config(['auth.admin_emails' => 'admin@example.com']);
        $admin = User::factory()->create(['email' => 'admin@example.com', 'created_at' => now()->subYear()]);
        $business = Business::factory()->for($admin)->create();

        Digest::factory()->for($business)->count(2)->create(['created_at' => now()->subDays(2)]);
        Digest::factory()->for($business)->create(['created_at' => now()->subDays(8)]);
        Digest::factory()->for($business)->failed()->create(['created_at' => now()->subDay()]);
        Digest::factory()->for($business)->queued()->create(['created_at' => now()->subDay()]);

        $overview = $this->tool('metrics_overview', ['start' => now()->subWeek()->toIso8601ZuluString()]);

        $this->actingAs($admin)->get(route('admin.overview'))->assertOk()->assertInertia(fn ($page) => $page
            ->where('digestsThisWeek', $overview['key_metric']['result']['value'])
            ->where('accounts', $overview['metrics']['users_total']['value']));
        $this->assertSame(2, $overview['key_metric']['result']['value']);
        $this->assertSame(3, $this->tool('metrics_overview')['key_metric']['result']['value']);
    }

    public function test_revenue_is_unavailable_and_never_zero(): void
    {
        $this->assertSame('not_applicable', $this->tool('metrics_overview')['metrics']['revenue']['reason']);

        enableBilling();
        subscribe(User::factory()->create(), Plan::Unlimited);

        $this->assertSame('not_tracked', $this->tool('metrics_overview')['metrics']['revenue']['reason']);
    }

    public function test_businesses_are_masked_and_say_only_how_many_competitors_they_have(): void
    {
        $business = Business::factory()->create([
            'name' => 'Jane Doe Consulting', 'digest_frequency' => DigestFrequency::Daily, 'created_at' => '2026-12-01 10:00:00',
        ]);
        Competitor::factory()->for($business)->count(2)->create(['name' => fn () => 'Rival '.fake()->unique()->numerify('####')]);
        $record = $this->tool('get_record', ['type' => 'business', 'id' => (string) $business->id])['record'];

        $this->assertSame([
            'name' => 'J*** C***',
            'user_id' => (string) $business->user_id,
            'digest_frequency' => 'daily',
            'competitors_count' => 2,
            'last_digest_at' => null,
            'created_at' => '2026-12-01T10:00:00Z',
        ], $record['fields']);

        $this->toolError('search_records', ['type' => 'business', 'query' => 'Jane'], 'invalid_input', 'query');
        $this->toolError('search_records', ['type' => 'business', 'filters' => ['name' => 'Jane Doe Consulting']], 'invalid_input', 'filters.name');
        $this->toolError('search_records', ['type' => 'business', 'filters' => ['url' => $business->url]], 'unknown_field', 'filters.url');
        $this->toolError('search_records', ['type' => 'competitor'], 'unknown_type', 'type');
    }

    public function test_digests_say_how_they_went_and_not_what_they_said(): void
    {
        $sent = Digest::factory()->sent()->create();
        Digest::factory()->for($sent->business)->failed('The provider said something private.')->create();

        $found = $this->tool('search_records', ['type' => 'digest', 'filters' => ['status' => 'failed', 'business_id' => (string) $sent->business_id]]);

        $this->assertSame(1, $found['total']);
        $this->assertNull($found['records'][0]['fields']['sent_at']);
        $this->toolError('search_records', ['type' => 'digest', 'filters' => ['error' => 'x']], 'unknown_field', 'filters.error');
        $this->toolError('search_records', ['type' => 'digest', 'filters' => ['report' => 'x']], 'unknown_field', 'filters.report');
    }

    public function test_users_are_masked_and_cannot_be_looked_up(): void
    {
        $user = User::factory()->create(['name' => 'Jane van Doe', 'email' => 'jane@bbc.co.uk', 'created_at' => '2026-12-01 10:00:00']);

        $this->assertSame(
            ['name' => 'J*** D***', 'email' => 'j***@b***.uk', 'created_at' => '2026-12-01T10:00:00Z'],
            $this->tool('get_record', ['type' => 'user', 'id' => (string) $user->id])['record']['fields'],
        );

        foreach (['name', 'email'] as $field) {
            $this->toolError('search_records', ['type' => 'user', 'filters' => [$field => 'jane@bbc.co.uk']], 'invalid_input', "filters.{$field}");
        }

        $this->toolError('search_records', ['type' => 'user', 'query' => 'jane@bbc.co.uk'], 'invalid_input', 'query');
        $this->toolError('search_records', ['type' => 'user', 'filters' => ['password' => 'x']], 'unknown_field', 'filters.password');
    }

    public function test_every_metric_can_be_read(): void
    {
        $this->seedOneOfEach();

        foreach ($this->tool('app_info')['metrics'] as $metric) {
            $result = $this->tool('metrics_timeseries', ['metric' => $metric['key']])['result'];
            $this->assertNotSame('temporarily_unavailable', $result['reason'] ?? null, $metric['key']);
        }

        $this->assertNotSame('temporarily_unavailable', $this->tool('metrics_overview')['key_metric']['result']['reason'] ?? null);
    }

    public function test_every_declared_sort_and_filter_works(): void
    {
        $this->seedOneOfEach();
        $examples = ['boolean' => true, 'integer' => 1, 'number' => 1.5];

        foreach ($this->tool('app_info')['record_types'] as $type) {
            foreach ($type['fields'] as $field) {
                if ($field['sortable']) {
                    $this->tool('search_records', ['type' => $type['key'], 'sort' => $field['key']]);
                    $this->tool('search_records', ['type' => $type['key'], 'sort' => "-{$field['key']}"]);
                }

                if ($field['searchable']) {
                    $this->tool('search_records', ['type' => $type['key'], 'query' => 'a']);
                }

                if ($field['filterable']) {
                    $value = in_array($field['type'], ['date', 'datetime'], true)
                        ? ['start' => '2020-01-01', 'end' => '2030-01-01']
                        : $examples[$field['type']] ?? $field['values'][0] ?? '1';
                    $this->tool('search_records', ['type' => $type['key'], 'filters' => [$field['key'] => $value]]);
                }
            }
        }
    }

    /**
     * Fill every column that isn't shown with something recognisable, then ask for everything.
     * New columns are covered too, because the list comes from the database.
     */
    public function test_nothing_planted_in_a_hidden_column_comes_out(): void
    {
        $this->seedOneOfEach();
        $planted = 0;

        foreach ($this->shownColumns() as $table => $shown) {
            $this->assertSame(1, DB::table($table)->count(), "Seed one row in {$table}.");

            foreach (Schema::getColumns($table) as $column) {
                $text = str_contains($column['type_name'], 'char') || str_contains($column['type_name'], 'text') || str_contains($column['type_name'], 'json');
                // MySQL and Postgres refuse a value that is too long. A column too short for the word can't be tested this way.
                $length = preg_match('/char[a-z ]*\((\d+)\)/', $column['type'], $match) === 1 ? (int) $match[1] : PHP_INT_MAX;

                if ($text && $length >= strlen('PLANTED') && ! in_array($column['name'], $shown, true)) {
                    $value = json_encode(['PLANTED' => $column['name']]);
                    DB::table($table)->update([$column['name'] => strlen($value) <= $length ? $value : 'PLANTED']);
                    $planted++;
                }
            }
        }

        $this->assertGreaterThan(0, $planted);
        $answers = [$info = $this->tool('app_info'), $this->tool('metrics_overview')];

        foreach ($info['metrics'] as $metric) {
            $answers[] = $this->tool('metrics_timeseries', ['metric' => $metric['key']]);
        }

        foreach ($info['record_types'] as $type) {
            $answers[] = $found = $this->tool('search_records', ['type' => $type['key'], 'limit' => 50]);
            $this->assertNotEmpty($found['records'], "Seed a {$type['key']} that is shown.");
            $answers[] = $this->tool('get_record', ['type' => $type['key'], 'id' => $found['records'][0]['id']]);
        }

        foreach ($answers as $answer) {
            $this->assertStringNotContainsStringIgnoringCase('planted', json_encode($answer, JSON_UNESCAPED_SLASHES));
        }
    }
}
