<?php

use App\Enums\CreepProvider;
use App\Enums\Plan;
use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Cashier\Subscription;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Turn billing on the way a configured install has it: a secret and a price
 * for each plan.
 */
function enableBilling(): void
{
    config([
        'billing.enabled' => true,
        'billing.prices.single' => 'price_single',
        'billing.prices.unlimited' => 'price_unlimited',
    ]);
}

/**
 * Put an account on a plan, the way Cashier's webhook would record it.
 *
 * @param  array<string, mixed>  $attributes
 */
function subscribe(User $user, Plan $plan, array $attributes = []): Subscription
{
    return $user->subscriptions()->create([
        'type' => 'default',
        'stripe_id' => 'sub_'.Str::random(10),
        'stripe_status' => 'active',
        'stripe_price' => $plan->priceId(),
        'quantity' => 1,
        ...$attributes,
    ]);
}

/**
 * Turn the landing page's sample creep on: an account, with a key, that the
 * install says is paying.
 */
function paySampleCreeps(): ApiKey
{
    $apiKey = ApiKey::factory()->provider(CreepProvider::OpenRouter)->create();

    config(['sample.key_owner' => $apiKey->user->email]);

    return $apiKey;
}
