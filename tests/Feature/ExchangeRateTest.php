<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Services\CurrencyConverter;
use App\Services\ExchangeRateService;
use Database\Seeders\ExchangeRateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ExchangeRateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['EUR', 'USD', 'GNF'] as $code) {
            Currency::create(['code' => $code, 'name' => $code, 'symbol' => $code, 'decimal_places' => 2]);
        }
    }

    public function test_conversion_without_rate_is_refused(): void
    {
        $this->expectException(BusinessException::class);

        app(CurrencyConverter::class)->convert(100, 'EUR', 'USD');
    }

    public function test_refresh_stores_every_cross_pair_from_the_provider(): void
    {
        config(['services.exchange_rates.url' => 'https://rates.test/latest', 'services.exchange_rates.base' => 'EUR']);

        Http::fake([
            'rates.test/latest/EUR' => Http::response(['result' => 'success', 'rates' => [
                'EUR' => 1, 'USD' => 1.25, 'GNF' => 10000, 'JPY' => 160,
            ]]),
        ]);

        $count = app(ExchangeRateService::class)->refresh();

        // 3 devises connues -> 6 paires orientées ; JPY est ignoré (inconnu).
        $this->assertSame(6, $count);
        $this->assertSame(6, ExchangeRate::count());

        $converter = app(CurrencyConverter::class);
        $this->assertSame(125.0, $converter->convert(100, 'EUR', 'USD'));
        $this->assertSame(80.0, $converter->convert(100, 'USD', 'EUR'));
        // Paire croisée, sans passer par l'inverse : 1 USD = 8000 GNF.
        $this->assertSame(800000.0, $converter->convert(100, 'USD', 'GNF'));
    }

    public function test_refresh_updates_existing_pairs_instead_of_duplicating(): void
    {
        config(['services.exchange_rates.url' => 'https://rates.test/latest']);

        Http::fakeSequence('rates.test/*')
            ->push(['rates' => ['EUR' => 1, 'USD' => 1.10, 'GNF' => 9000]])
            ->push(['rates' => ['EUR' => 1, 'USD' => 1.20, 'GNF' => 9000]]);

        $service = app(ExchangeRateService::class);
        $service->refresh();
        $service->refresh();

        $this->assertSame(6, ExchangeRate::count());
        $this->assertSame(120.0, app(CurrencyConverter::class)->convert(100, 'EUR', 'USD'));
    }

    public function test_provider_failure_keeps_previous_rates(): void
    {
        config(['services.exchange_rates.url' => 'https://rates.test/latest']);
        app(ExchangeRateService::class)->storeFromBase('EUR', ['USD' => 1.10, 'GNF' => 9000]);

        Http::fake(['rates.test/*' => Http::response([], 503)]);

        $this->artisan('exchange-rates:refresh')->assertFailed();

        $this->assertSame(110.0, app(CurrencyConverter::class)->convert(100, 'EUR', 'USD'));
    }

    public function test_seeder_only_fills_missing_pairs(): void
    {
        app(ExchangeRateService::class)->storeFromBase('EUR', ['USD' => 1.50]);

        $this->seed(ExchangeRateSeeder::class);

        // La paire EUR->USD réelle n'est pas écrasée par le taux de référence.
        $this->assertSame(150.0, app(CurrencyConverter::class)->convert(100, 'EUR', 'USD'));
        // Les paires absentes (GNF) sont désormais disponibles.
        $this->assertGreaterThan(0, app(CurrencyConverter::class)->convert(1, 'EUR', 'GNF'));
    }
}
