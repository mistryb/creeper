<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class UmamiSignupsTest extends TestCase
{
    use RefreshDatabase;

    private string $token = 'test-token-0123456789abcdef0123456789';

    // Set to the route's full path, e.g. '/api/umami/signups'.
    private string $url = '/api/umami/signups';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.umami_signups.token' => $this->token]);
    }

    public function test_it_refuses_a_missing_or_wrong_token(): void
    {
        $query = '?start_at=2026-01-01T00:00:00Z&end_at=2026-01-31T00:00:00Z';

        $this->getJson($this->url.$query)->assertUnauthorized();
        $this->getJson($this->url.$query, ['Authorization' => 'Bearer nope'])->assertUnauthorized();
    }

    public function test_it_refuses_every_request_when_no_token_is_configured(): void
    {
        config(['services.umami_signups.token' => null]);

        $this->getJson($this->url.'?start_at=2026-01-01T00:00:00Z&end_at=2026-01-31T00:00:00Z', [
            'Authorization' => 'Bearer ',
        ])->assertUnauthorized();
    }

    public function test_it_counts_sign_ups_in_utc_buckets(): void
    {
        User::factory()->create(['created_at' => Carbon::parse('2025-12-20 09:00:00', 'UTC')]);
        User::factory()->create(['created_at' => Carbon::parse('2026-01-10 14:05:00', 'UTC')]);
        User::factory()->create(['created_at' => Carbon::parse('2026-01-10 14:55:00', 'UTC')]);
        User::factory()->create(['created_at' => Carbon::parse('2026-01-11 08:00:00', 'UTC')]);
        User::factory()->create(['created_at' => Carbon::parse('2026-02-05 08:00:00', 'UTC')]);

        $this->getJson(
            $this->url.'?start_at=2026-01-01T00:00:00.000Z&end_at=2026-01-31T23:59:59.999Z&bucket=hour',
            ['Authorization' => 'Bearer '.$this->token],
        )
            ->assertOk()
            ->assertExactJson([
                'version' => 1,
                'total' => 4,
                'signups' => [
                    ['t' => '2026-01-10T14:00:00Z', 'n' => 2],
                    ['t' => '2026-01-11T08:00:00Z', 'n' => 1],
                ],
            ]);

        $this->getJson(
            $this->url.'?start_at=2026-01-01T00:00:00Z&end_at=2026-01-31T23:59:59Z&bucket=day',
            ['Authorization' => 'Bearer '.$this->token],
        )
            ->assertOk()
            ->assertJsonPath('signups', [
                ['t' => '2026-01-10T00:00:00Z', 'n' => 2],
                ['t' => '2026-01-11T00:00:00Z', 'n' => 1],
            ]);
    }

    public function test_it_leaves_out_admins(): void
    {
        config(['auth.admin_emails' => 'boss@example.com']);

        User::factory()->create(['email' => 'boss@example.com', 'created_at' => Carbon::parse('2026-01-10 14:05:00', 'UTC')]);
        User::factory()->create(['created_at' => Carbon::parse('2026-01-10 14:55:00', 'UTC')]);

        $this->getJson(
            $this->url.'?start_at=2026-01-01T00:00:00Z&end_at=2026-01-31T23:59:59Z&bucket=day',
            ['Authorization' => 'Bearer '.$this->token],
        )
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('signups', [
                ['t' => '2026-01-10T00:00:00Z', 'n' => 1],
            ]);
    }

    public function test_it_rejects_a_bad_range(): void
    {
        $this->getJson(
            $this->url.'?start_at=2026-02-01T00:00:00Z&end_at=2026-01-01T00:00:00Z',
            ['Authorization' => 'Bearer '.$this->token],
        )->assertUnprocessable();
    }
}
