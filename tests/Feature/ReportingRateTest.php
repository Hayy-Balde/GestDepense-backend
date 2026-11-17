<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReportingRateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['EUR', 'USD', 'GNF', 'XOF'] as $code) {
            Currency::create(['code' => $code, 'name' => $code, 'symbol' => $code, 'decimal_places' => 2]);
        }
    }

    public function test_rates_are_expressed_in_the_profile_currency(): void
    {
        ExchangeRate::create(['from_currency' => 'USD', 'to_currency' => 'EUR', 'rate' => 0.9, 'fetched_at' => now()]);
        // Seul le taux inverse existe : il doit être inversé, sans arrondi.
        ExchangeRate::create(['from_currency' => 'EUR', 'to_currency' => 'GNF', 'rate' => 10000, 'fetched_at' => now()]);

        Sanctum::actingAs(User::factory()->create(['currency_code' => 'EUR']));

        $response = $this->getJson('/api/v1/reporting-rates')->assertOk();

        $response->assertJsonPath('currency', 'EUR');
        $this->assertEqualsWithDelta(1.0, $response->json('rates.EUR'), 1e-9);
        $this->assertEqualsWithDelta(0.9, $response->json('rates.USD'), 1e-9);
        $this->assertEqualsWithDelta(0.0001, $response->json('rates.GNF'), 1e-12);
        $this->assertSame(['XOF'], $response->json('missing'));
    }

    public function test_profile_currency_change_is_reflected(): void
    {
        ExchangeRate::create(['from_currency' => 'EUR', 'to_currency' => 'USD', 'rate' => 1.1, 'fetched_at' => now()]);

        Sanctum::actingAs(User::factory()->create(['currency_code' => 'USD']));

        $response = $this->getJson('/api/v1/reporting-rates')->assertOk();

        $response->assertJsonPath('currency', 'USD');
        $this->assertEqualsWithDelta(1.1, $response->json('rates.EUR'), 1e-9);
    }
}
