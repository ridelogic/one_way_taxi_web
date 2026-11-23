<?php

namespace Tests\Feature\Fleet;

use App\Models\City;
use App\Models\TaxiRoute;
use App\Models\VehicleCategory;
use App\Services\Fleet\FleetMongo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** Route cards, route pages and booking cards use live fleet fares instead of the typed-in starting fare. */
class LiveRoutePricesTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private TaxiRoute $route;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['fleet.enabled' => true, 'fleet.google_maps_key' => '']);

        // Outstation (Zone fares off) — common One Way packages per model, like the UAT data.
        $this->app->instance(FleetMongo::class, new FakeFleetMongo([
            'siteinfo' => [['_id' => 1, 'tax' => '0', 'zonefare_available_status' => 0, 'min_outstation_kms' => '60', 'default_oneway_trip_duration' => '24']],
            'motor_model' => [
                ['_id' => 1, 'model_name' => 'SUV', 'model_size' => 7, 'model_status' => 'A', 'enable_outstation' => 1],
                ['_id' => 3, 'model_name' => 'Sedan', 'model_size' => 4, 'model_status' => 'A', 'enable_outstation' => 1],
            ],
            'package_plans' => [
                ['_id' => 21, 'package_type' => '2', 'os_type' => '1', 'taxi_modelid' => 1, 'plan_status' => 'A', 'plan_duration' => 0, 'distance' => 600, 'base_fare' => 9000, 'additional_fare_per_distance' => 18, 'driver_beta' => '500', 'distance_unit' => 'km'],
                ['_id' => 26, 'package_type' => '2', 'os_type' => '1', 'taxi_modelid' => 3, 'plan_status' => 'A', 'plan_duration' => 0, 'distance' => 600, 'base_fare' => 6500, 'additional_fare_per_distance' => 13, 'driver_beta' => '300', 'distance_unit' => 'km'],
            ],
        ]));

        VehicleCategory::where('slug', 'suv')->update(['fleet_model_id' => 1]);
        VehicleCategory::where('slug', 'economy-sedan')->update(['fleet_model_id' => 3]);

        // Chennai → Coimbatore: ~420 km straight line, 505 km by road in Admin → Routes.
        City::where('slug', 'chennai')->update(['latitude' => 13.0827, 'longitude' => 80.2707]);
        City::where('slug', 'coimbatore')->update(['latitude' => 11.0168, 'longitude' => 76.9558]);
        $this->route = TaxiRoute::whereHas('origin', fn ($q) => $q->where('slug', 'chennai'))
            ->whereHas('destination', fn ($q) => $q->where('slug', 'coimbatore'))->firstOrFail();
        $this->route->update(['distance_km' => 505, 'duration_minutes' => 510, 'is_sample_fare' => true]);
    }

    public function test_route_price_is_the_cheapest_live_fleet_fare(): void
    {
        $live = $this->route->fresh()->livePrice();

        // Sedan: ₹6,500 up to 600 km + ₹300 beta = ₹6,800; SUV: ₹9,000 + ₹500 = ₹9,500.
        $this->assertSame(6800.0, $live['total']);
        $this->assertSame('Sedan', $live['vehicle']);
        $this->assertSame(9500.0, $live['models'][1]['total']);
        $this->assertFalse($this->route->fresh()->showsSamplePrice()); // a live price is never a "sample"
    }

    public function test_route_page_shows_live_prices_and_book_links_carry_map_points(): void
    {
        $this->get(route('routes.show', $this->route->slug))->assertOk()
            ->assertSee('₹6,800')
            ->assertSee('₹9,500')
            ->assertSee('pickup_lat=13.0827', false)
            ->assertSee('name="pickup_lat" value="13.0827', false)           // booking card prefilled with the map point
            ->assertSee('data-packages-url=', false);                         // booking card has the fleet features
    }

    public function test_falls_back_to_the_typed_fare_without_city_coordinates(): void
    {
        City::where('slug', 'coimbatore')->update(['latitude' => null, 'longitude' => null]);
        $route = $this->route->fresh();

        $this->assertNull($route->livePrice());
        $this->assertSame(inr($route->base_fare), $route->priceFormatted());
        $this->assertTrue($route->showsSamplePrice());
    }

    public function test_service_page_booking_card_uses_the_admin_vehicle_list(): void
    {
        $html = $this->get('/services/one-way-taxi')->getContent();
        $this->assertStringContainsString('data-fleet-vehicles=', $html);
        $this->assertStringContainsString('data-place="pickup"', $html);
        $this->assertStringNotContainsString('Innova Crysta · 7 seats', $html); // website-only vehicles hidden while the fleet is on
    }
}
