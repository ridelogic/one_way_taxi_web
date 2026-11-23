<?php

namespace App\Console\Commands;

use App\Models\City;
use App\Services\Fleet\FleetSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Fill in city centre coordinates (needed for live route prices). Tries Google Geocoding with the fleet admin's
 * key; when that key is browser-only, falls back to OpenStreetMap Nominatim (1 request per second, city name only).
 * Coordinates can be corrected in Admin → Booking cities.
 */
class GeocodeCities extends Command
{
    protected $signature = 'cities:geocode {--force : Also refresh cities that already have coordinates}';

    protected $description = 'Fill in latitude/longitude for booking cities';

    public function handle(): int
    {
        $cities = City::query()->when(! $this->option('force'), fn ($q) => $q->whereNull('latitude'))->orderBy('id')->get();
        if ($cities->isEmpty()) {
            $this->info('All cities already have coordinates.');

            return self::SUCCESS;
        }

        $key = rescue(fn () => app(FleetSettings::class)->googleMapsKey(), (string) config('fleet.google_maps_key'), false);
        $useGoogle = $key !== '';
        $done = 0;

        foreach ($cities as $city) {
            $query = trim($city->name.', '.($city->state ?: 'Tamil Nadu').', India');
            try {
                $point = $useGoogle ? $this->google($query, $key) : null;
            } catch (\Throwable $e) {
                $this->warn('Google Geocoding failed ('.$e->getMessage().') — using OpenStreetMap instead.');
                $useGoogle = false;
                $point = null;
            }
            if ($point === false) {   // key not usable from a server: switch to OpenStreetMap for the rest
                $useGoogle = false;
                $point = null;
                $this->warn('Google Geocoding is not available with this key — using OpenStreetMap instead.');
            }
            try {
                $point ??= $this->nominatim($query);
            } catch (\Throwable $e) {
                $this->error("{$city->name}: lookup failed — ".$e->getMessage());

                continue;
            }

            if ($point) {
                $city->forceFill(['latitude' => $point[0], 'longitude' => $point[1]])->save();
                $done++;
                $this->line(sprintf('%-28s %.5f, %.5f', $city->name, $point[0], $point[1]));
            } else {
                $this->warn("{$city->name}: not found — set it in Admin → Booking cities.");
            }
        }

        app(\App\Services\Fleet\RoutePriceService::class)->flush(); // re-price routes with the new coordinates
        $this->info("{$done} of {$cities->count()} cities updated.");

        return self::SUCCESS;
    }

    /** @return array{0: float, 1: float}|null|false  false = this key cannot be used here */
    private function google(string $query, string $key): array|null|false
    {
        $res = Http::timeout(10)->get('https://maps.googleapis.com/maps/api/geocode/json', ['address' => $query, 'region' => 'in', 'key' => $key]);
        $status = $res->json('status');
        if ($status === 'REQUEST_DENIED') {
            return false;
        }
        $loc = $res->json('results.0.geometry.location');

        return $status === 'OK' && $loc ? [(float) $loc['lat'], (float) $loc['lng']] : null;
    }

    /** @return array{0: float, 1: float}|null */
    private function nominatim(string $query): ?array
    {
        usleep(1_100_000); // Nominatim usage policy: at most 1 request per second
        $res = Http::timeout(15)->withHeaders(['User-Agent' => 'TaxiWebsiteGeocoder/1.0'])
            ->get('https://nominatim.openstreetmap.org/search', ['q' => $query, 'format' => 'json', 'limit' => 1, 'countrycodes' => 'in']);
        $hit = $res->json('0');

        return $hit ? [(float) $hit['lat'], (float) $hit['lon']] : null;
    }
}
