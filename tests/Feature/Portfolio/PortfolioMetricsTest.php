<?php

namespace Tests\Feature\Portfolio;

use App\Mcp\Portfolio\Metrics\Metric;
use App\Mcp\Portfolio\Portfolio;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Support\Portfolio\CallsPortfolio;
use Tests\Support\Portfolio\ExamplePortfolio;
use Tests\TestCase;

/**
 * The shared part of the portfolio MCP server: periods, buckets, money and
 * unavailable metrics. The same in every app.
 */
class PortfolioMetricsTest extends TestCase
{
    use CallsPortfolio;

    protected function setUp(): void
    {
        parent::setUp();

        config(['portfolio.definition' => ExamplePortfolio::class]);
        $this->usePortfolioToken();
        ExamplePortfolio::createTables();
        $this->travelTo(Carbon::parse('2026-03-18 14:05:09.750', 'UTC'));
    }

    protected function tearDown(): void
    {
        ExamplePortfolio::dropTables();

        parent::tearDown();
    }

    public function test_the_default_period_is_the_last_30_days_to_the_second(): void
    {
        $this->people('2026-02-16 14:05:08', '2026-02-16 14:05:09', '2026-03-18 14:05:08', '2026-03-18 14:05:09');

        $answer = $this->tool('metrics_overview');

        $this->assertSame('2026-03-18T14:05:09Z', $answer['generated_at']);
        $this->assertSame(['start' => '2026-02-16T14:05:09Z', 'end' => '2026-03-18T14:05:09Z'], $answer['period']);
        // The start is in, the end is out.
        $this->assertSame(2, $answer['metrics']['users_new']['value']);
        $this->assertSame(3, $answer['metrics']['users_total']['value']);
    }

    public function test_periods_are_checked(): void
    {
        // An end in the future becomes now, and the default start follows it.
        $this->assertSame(
            ['start' => '2026-02-16T14:05:09Z', 'end' => '2026-03-18T14:05:09Z'],
            $this->tool('metrics_overview', ['end' => '2030-01-01'])['period'],
        );
        $this->assertSame(
            ['start' => '2026-01-01T00:00:00Z', 'end' => '2026-01-31T12:30:00Z'],
            $this->tool('metrics_overview', ['start' => '2026-01-01', 'end' => '2026-01-31T12:30:00Z'])['period'],
        );

        foreach (['2026-02-31', '2025-02-29', '2026-13-01', '2026-00-10', '2026-01-01T24:00:00Z', '2026-01-01T10:60:00Z', '2026-01-01T10:00:00', '2026-01-01T10:00:00+02:00', "2026-01-01\n", 'yesterday', ''] as $time) {
            $this->toolError('metrics_overview', ['start' => $time], 'invalid_input', 'start');
        }

        $this->toolError('metrics_overview', ['start' => null], 'invalid_input', 'start');
        $this->toolError('metrics_overview', ['start' => '2026-02-01', 'end' => '2026-02-01'], 'invalid_input', 'start');
        $this->toolError('metrics_overview', ['start' => '2026-02-02', 'end' => '2026-02-01'], 'invalid_input', 'start');
        $this->toolError('metrics_overview', ['start' => '2027-01-01', 'end' => '2027-02-01'], 'invalid_input', 'start');
        $this->tool('metrics_overview', ['start' => '2016-03-01', 'end' => '2026-03-09']);
        $this->toolError('metrics_overview', ['start' => '2016-03-01', 'end' => '2026-03-10'], 'invalid_input', 'start');
    }

    public function test_weekly_buckets_start_on_monday_and_are_all_there(): void
    {
        // 2026-02-25 is a Wednesday; its week starts on Monday the 23rd.
        $this->people('2026-02-24 23:59:59', '2026-02-25 00:00:00', '2026-03-01 23:59:59', '2026-03-02 00:00:00', '2026-03-17 08:00:00');

        $answer = $this->tool('metrics_timeseries', ['metric' => 'users_new', 'bucket' => 'week', 'start' => '2026-02-25', 'end' => '2026-03-18']);

        $this->assertSame('week', $answer['bucket']);
        $this->assertSame([
            ['start' => '2026-02-23T00:00:00Z', 'partial' => true, 'value' => 2],
            ['start' => '2026-03-02T00:00:00Z', 'partial' => false, 'value' => 1],
            ['start' => '2026-03-09T00:00:00Z', 'partial' => false, 'value' => 0],
            ['start' => '2026-03-16T00:00:00Z', 'partial' => true, 'value' => 1],
        ], $answer['points']);
    }

    public function test_daily_and_monthly_buckets(): void
    {
        $this->people('2025-12-31 23:59:59', '2026-01-01 00:00:00', '2026-02-28 23:59:59', '2026-03-01 00:00:00');

        $months = $this->tool('metrics_timeseries', ['metric' => 'users_new', 'bucket' => 'month', 'start' => '2025-12-01', 'end' => '2026-03-15']);
        $this->assertSame([
            ['start' => '2025-12-01T00:00:00Z', 'partial' => false, 'value' => 1],
            ['start' => '2026-01-01T00:00:00Z', 'partial' => false, 'value' => 1],
            ['start' => '2026-02-01T00:00:00Z', 'partial' => false, 'value' => 1],
            ['start' => '2026-03-01T00:00:00Z', 'partial' => true, 'value' => 1],
        ], $months['points']);

        $days = $this->tool('metrics_timeseries', ['metric' => 'users_new', 'start' => '2026-02-28T12:00:00Z', 'end' => '2026-03-02']);
        $this->assertSame('day', $days['bucket']);
        $this->assertSame([
            ['start' => '2026-02-28T00:00:00Z', 'partial' => true, 'value' => 1],
            ['start' => '2026-03-01T00:00:00Z', 'partial' => false, 'value' => 1],
        ], $days['points']);
    }

    public function test_buckets_add_up_to_the_overview_for_every_size(): void
    {
        mt_srand(4);

        for ($i = 0; $i < 300; $i++) {
            $this->people(Carbon::parse('2025-11-01', 'UTC')->addSeconds(mt_rand(0, 137 * 86_400))->format('Y-m-d H:i:s'));
        }

        $period = ['start' => '2025-11-12T07:00:00Z', 'end' => '2026-03-11T19:30:00Z'];
        $overview = $this->tool('metrics_overview', $period);

        foreach (['day', 'week', 'month'] as $bucket) {
            $new = $this->tool('metrics_timeseries', ['metric' => 'users_new', 'bucket' => $bucket, ...$period]);
            $this->assertSame($overview['metrics']['users_new'], $new['result']);
            $this->assertSame($overview['metrics']['users_new']['value'], array_sum(array_column($new['points'], 'value')));

            // Every bucket holds what a period of just that bucket holds.
            foreach (array_slice($new['points'], 1, 3) as $index => $point) {
                $this->assertSame($point['value'], $this->tool('metrics_overview', [
                    'start' => $point['start'], 'end' => $new['points'][$index + 2]['start'],
                ])['metrics']['users_new']['value']);
            }

            // A snapshot ends at the total.
            $total = $this->tool('metrics_timeseries', ['metric' => 'users_total', 'bucket' => $bucket, ...$period]);
            $this->assertSame($overview['metrics']['users_total']['value'], end($total['points'])['value']);
        }
    }

    public function test_buckets_are_utc_when_the_app_stores_local_times(): void
    {
        config(['app.timezone' => 'America/Toronto']);

        // Laravel writes local wall-clock times: these are 04:59:59 and 05:00:00 UTC in winter, 03:59:59 and 04:00:00 in summer time.
        $this->people('2026-01-09 18:59:59', '2026-01-09 19:00:00', '2026-03-10 19:59:59', '2026-03-10 20:00:00');

        $winter = $this->tool('metrics_timeseries', ['metric' => 'users_new', 'start' => '2026-01-09', 'end' => '2026-01-11']);
        $this->assertSame([1, 1], array_column($winter['points'], 'value'));

        $summer = $this->tool('metrics_timeseries', ['metric' => 'users_new', 'start' => '2026-03-10', 'end' => '2026-03-12']);
        $this->assertSame([1, 1], array_column($summer['points'], 'value'));
        $this->assertSame('2026-03-10T00:00:00Z', $summer['points'][0]['start']);

        $records = $this->tool('search_records', ['type' => 'person', 'filters' => ['created_at' => ['start' => '2026-01-10', 'end' => '2026-01-11']]]);
        $this->assertSame(['2026-01-10T00:00:00Z'], array_column(array_column($records['records'], 'fields'), 'created_at'));
    }

    public function test_there_are_at_most_400_buckets(): void
    {
        $longest = $this->tool('metrics_timeseries', ['metric' => 'users_new', 'start' => '2025-01-31', 'end' => '2026-03-07']);
        $this->assertCount(400, $longest['points']);

        $error = $this->toolError('metrics_timeseries', ['metric' => 'users_new', 'start' => '2025-01-30', 'end' => '2026-03-07'], 'invalid_input', 'bucket');
        $this->assertStringContainsString('"week"', $error['message']);

        $error = $this->toolError('metrics_timeseries', ['metric' => 'users_new', 'start' => '2017-01-01', 'bucket' => 'week'], 'invalid_input', 'bucket');
        $this->assertStringContainsString('"month"', $error['message']);
    }

    public function test_a_snapshot_is_the_state_at_the_end_of_each_bucket(): void
    {
        $this->people('2020-05-05 00:00:00', '2026-03-01 10:00:00', '2026-03-03 00:00:00');

        $answer = $this->tool('metrics_timeseries', ['metric' => 'users_total', 'start' => '2026-02-28', 'end' => '2026-03-04']);

        $this->assertSame([1, 2, 2, 3], array_column($answer['points'], 'value'));
        $this->assertSame(3, $answer['result']['value']);
    }

    public function test_distinct_counts_each_person_once_per_bucket_and_once_in_total(): void
    {
        foreach ([[1, '2026-03-01 08:00:00'], [1, '2026-03-01 09:00:00'], [2, '2026-03-01 10:00:00'], [1, '2026-03-02 08:00:00']] as [$person, $at]) {
            DB::table('example_visits')->insert(['person_id' => $person, 'visited_at' => $at]);
        }

        $answer = $this->tool('metrics_timeseries', ['metric' => 'visitors', 'start' => '2026-03-01', 'end' => '2026-03-03']);

        $this->assertSame([2, 1], array_column($answer['points'], 'value'));
        $this->assertSame(2, $answer['result']['value']);
    }

    public function test_a_period_before_the_data_starts_has_no_history(): void
    {
        $answer = $this->tool('metrics_timeseries', ['metric' => 'visitors', 'start' => '2026-01-09T23:59:59Z', 'end' => '2026-02-01']);
        $this->assertSame('no_history', $answer['result']['reason']);
        $this->assertSame([], $answer['points']);
        $this->assertArrayNotHasKey('value', $answer['result']);

        $this->assertSame('available', $this->tool('metrics_timeseries', ['metric' => 'visitors', 'start' => '2026-01-10', 'end' => '2026-02-01'])['result']['status']);
    }

    public function test_current_only_metrics_answer_for_now_and_nothing_else(): void
    {
        DB::table('example_people')->insert([
            ['plan' => 'paid', 'last_seen_at' => '2026-03-18 14:00:00', 'created_at' => '2025-01-01 00:00:00'],
            ['plan' => 'free', 'last_seen_at' => '2026-03-01 14:00:00', 'created_at' => '2025-01-01 00:00:00'],
            ['plan' => 'paid', 'last_seen_at' => '2025-12-01 14:00:00', 'created_at' => '2025-01-01 00:00:00'],
        ]);

        foreach ([[], ['end' => '2026-03-18T14:00:09Z']] as $period) {
            $answer = $this->tool('metrics_overview', $period);
            $this->assertSame(2, $answer['metrics']['users_active']['value']);
            $this->assertSame(['key' => 'paying_now', 'result' => ['status' => 'available', 'unit' => 'count', 'value' => 2]], $answer['key_metric']);
        }

        $answer = $this->tool('metrics_overview', ['end' => '2026-03-18T14:00:08Z']);
        $this->assertSame('no_history', $answer['metrics']['users_active']['reason']);
        $this->assertSame('no_history', $answer['key_metric']['result']['reason']);
        $this->assertSame('available', $answer['metrics']['users_total']['status']);

        foreach (['users_active', 'paying_now'] as $metric) {
            $answer = $this->tool('metrics_timeseries', ['metric' => $metric]);
            $this->assertSame(2, $answer['result']['value']);
            $this->assertSame([], $answer['points']);

            $answer = $this->tool('metrics_timeseries', ['metric' => $metric, 'end' => '2026-03-18T14:00:08Z']);
            $this->assertSame('no_history', $answer['result']['reason']);
            $this->assertSame([], $answer['points']);
        }
    }

    public function test_money_is_reported_per_currency_ever_taken(): void
    {
        // Before the first payment: the default currency, and zero.
        $this->assertSame([['currency' => 'USD', 'amount_minor' => 0]], $this->tool('metrics_overview')['metrics']['revenue']['amounts']);

        DB::table('example_payments')->insert([
            ['amount' => 5000, 'currency' => 'usd', 'paid_at' => '2026-03-02 10:00:00'],
            ['amount' => 700, 'currency' => null, 'paid_at' => '2026-03-03 10:00:00'],
            ['amount' => 9900, 'currency' => 'cad', 'paid_at' => '2025-03-02 10:00:00'],
        ]);
        DB::table('example_refunds')->insert([
            ['amount' => 5900, 'currency' => 'USD', 'refunded_at' => '2026-03-03 11:00:00'],
            ['amount' => 100, 'currency' => 'EUR', 'refunded_at' => '2026-03-03 11:00:00'],
        ]);

        $period = ['start' => '2026-03-02', 'end' => '2026-03-04'];
        $revenue = $this->tool('metrics_overview', $period)['metrics']['revenue'];
        $this->assertSame([
            ['currency' => 'CAD', 'amount_minor' => 0],
            ['currency' => 'EUR', 'amount_minor' => -100],
            ['currency' => 'USD', 'amount_minor' => -200],
        ], $revenue['amounts']);

        $series = $this->tool('metrics_timeseries', ['metric' => 'revenue', ...$period]);
        $this->assertSame($revenue, $series['result']);
        $this->assertSame([[0, 0, 5000], [0, -100, -5200]], array_map(fn ($point) => array_column($point['amounts'], 'amount_minor'), $series['points']));
    }

    public function test_rounded_amounts_still_add_up(): void
    {
        // 0.4 of a cent a day: every day alone rounds to nothing, together they are 2 cents.
        foreach (range(1, 5) as $day) {
            DB::table('example_usage')->insert(['units' => 40, 'used_at' => "2026-03-0{$day} 12:00:00"]);
        }

        $answer = $this->tool('metrics_timeseries', ['metric' => 'usage', 'start' => '2026-03-01', 'end' => '2026-03-06']);

        $this->assertSame(2, $answer['result']['amounts'][0]['amount_minor']);
        $this->assertSame(2, array_sum(array_map(fn ($point) => $point['amounts'][0]['amount_minor'], $answer['points'])));

        // Half a cent rounds away from zero, both ways.
        DB::table('example_usage')->delete();
        DB::table('example_usage')->insert(['units' => -250, 'used_at' => '2026-03-01 12:00:00']);
        $this->assertSame(-3, $this->tool('metrics_timeseries', ['metric' => 'usage'])['result']['amounts'][0]['amount_minor']);
    }

    public function test_a_date_counts_as_midnight_utc_whatever_the_timezone(): void
    {
        DB::table('example_bills')->insert(array_map(fn (string $date) => ['total' => 1, 'currency' => 'CAD', 'billed_on' => $date], ['2026-01-31', '2026-02-01', '2026-03-01']));

        foreach (['UTC', 'America/Toronto', 'Asia/Tokyo'] as $timezone) {
            config(['app.timezone' => $timezone]);
            $cents = fn (array $arguments) => array_map(
                fn (array $point) => $point['amounts'][0]['amount_minor'],
                $this->tool('metrics_timeseries', ['metric' => 'billed', ...$arguments])['points'],
            );

            $this->assertSame([100, 100, 100], $cents(['bucket' => 'month', 'start' => '2026-01-01', 'end' => '2026-03-02']), $timezone);
            $this->assertSame([100, 0], $cents(['start' => '2026-02-01', 'end' => '2026-02-03']), $timezone);
            // Midnight is over by the time this one starts, and not yet there when the other ends.
            $this->assertSame([0], $cents(['start' => '2026-02-01T00:00:01Z', 'end' => '2026-02-02']), $timezone);
            $this->assertSame([100, 100], $cents(['start' => '2026-01-31', 'end' => '2026-02-01T00:00:01Z']), $timezone);
        }
    }

    public function test_the_default_currency_can_be_a_setting_and_have_no_cents(): void
    {
        $billed = fn () => $this->tool('metrics_timeseries', ['metric' => 'billed'])['result']['amounts'];
        $this->assertSame([['currency' => 'CAD', 'amount_minor' => 0]], $billed());

        DB::table('example_people')->insert(['plan' => 'JPY']);
        $this->assertSame([['currency' => 'JPY', 'amount_minor' => 0]], $billed());

        DB::table('example_bills')->insert([
            ['total' => 1500, 'currency' => null, 'billed_on' => '2026-03-01'],
            ['total' => 12.34, 'currency' => 'USD', 'billed_on' => '2026-03-01'],
        ]);
        $this->assertSame([['currency' => 'JPY', 'amount_minor' => 1500], ['currency' => 'USD', 'amount_minor' => 1234]], $billed());
    }

    public function test_an_unavailable_metric_is_never_zero(): void
    {
        $answer = $this->tool('metrics_timeseries', ['metric' => 'downloads']);

        $this->assertSame(['status' => 'unavailable', 'reason' => 'not_tracked', 'message' => 'Downloads are not recorded.'], $answer['result']);
        $this->assertSame([], $answer['points']);
    }

    public function test_a_total_about_too_few_people_is_withheld(): void
    {
        $payment = ['amount' => 5100, 'currency' => 'USD', 'paid_at' => '2026-03-01 10:00:00'];
        DB::table('example_payments')->insert([$payment, $payment]);

        $answer = $this->tool('metrics_timeseries', ['metric' => 'given']);
        $this->assertSame(['status' => 'unavailable', 'reason' => 'not_exposed', 'message' => 'Shown from three payments on.'], $answer['result']);

        DB::table('example_payments')->insert($payment);

        $answer = $this->tool('metrics_timeseries', ['metric' => 'given']);
        $this->assertSame([['currency' => 'USD', 'amount_minor' => 15300]], $answer['result']['amounts']);
        $this->assertSame([], $answer['points']);
    }

    public function test_only_a_current_total_can_be_withheld_by_a_check(): void
    {
        $this->expectException(LogicException::class);
        Metric::count('gifts', 'Gifts', 'Gifts.')->sum(fn () => DB::table('example_payments'), 'paid_at')->withheldUnless(fn () => true, 'No.');
    }

    public function test_one_failing_source_leaves_the_other_metrics_alone(): void
    {
        $this->people('2026-03-01 00:00:00');
        DB::statement('drop table example_payments');

        $metrics = $this->tool('metrics_overview')['metrics'];

        $this->assertSame('temporarily_unavailable', $metrics['revenue']['reason']);
        $this->assertStringNotContainsString('example_', $metrics['revenue']['message']);
        $this->assertSame(1, $metrics['users_new']['value']);
        $this->assertSame('temporarily_unavailable', $this->tool('metrics_timeseries', ['metric' => 'broken'])['result']['reason']);
    }

    public function test_the_definition_must_cover_the_shared_metrics(): void
    {
        $without = new class extends ExamplePortfolio
        {
            public function metrics(): array
            {
                return array_slice(parent::metrics(), 1);
            }
        };

        $this->expectException(LogicException::class);
        new Portfolio($without);
    }

    public function test_money_needs_an_amount_column(): void
    {
        $this->expectException(LogicException::class);
        Metric::money('takings', 'Takings', 'Money.', 'USD')->sum(fn () => DB::table('example_payments'), 'paid_at');
    }

    private function people(string ...$createdAt): void
    {
        DB::table('example_people')->insert(array_map(fn (string $time) => ['created_at' => $time], $createdAt));
    }
}
