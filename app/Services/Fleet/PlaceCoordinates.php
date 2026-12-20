<?php

namespace App\Services\Fleet;

use App\Models\City;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Map point for a place the customer chose from the city / airport suggestion list (or typed), when the browser
 * did not send one because Google Places is not used on the form.
 *
 * Order: the city's own coordinates (Admin → Cities, plain city names only), then Google Geocoding on the server
 * with the fleet's Google key, restricted to India. Results are cached, so each place is looked up once.
 */
class PlaceCoordinates
{
    public function __construct(private readonly FleetSettings $settings) {}

    /** @return array{0: float, 1: float}|null */
    public function find(?string $place): ?array
    {
        $place = trim(preg_replace('/\s+/', ' ', (string) $place));
        if (mb_strlen($place) < 2) {
            return null;
        }

        // "Madurai" or "Pondicherry" → the city record. "Madurai, Madurai Airport (IXM)" is geocoded so the airport is used, not the city centre.
        if (! str_contains($place, ',') && ($city = City::resolve($place)) && $city->latitude !== null && $city->longitude !== null) {
            return [(float) $city->latitude, (float) $city->longitude];
        }

        return $this->geocode($place);
    }

    /** @return array{0: float, 1: float}|null */
    private function geocode(string $place): ?array
    {
        try {
            $key = $this->settings->googleMapsKey();
        } catch (\Throwable $e) {
            Log::warning('Fleet geocode: settings unavailable', ['error' => $e->getMessage()]);

            return null;
        }
        if ($key === '') {
            return null;
        }

        $cacheKey = 'fleet.geocode.'.md5(mb_strtolower($place));
        if (is_array($hit = Cache::get($cacheKey))) {
            return $hit;
        }

        try {
            $res = Http::timeout(6)->get('https://maps.googleapis.com/maps/api/geocode/json', [
                'address' => str_contains(mb_strtolower($place), 'india') ? $place : $place.', India',
                'components' => 'country:IN',
                'region' => 'in',
                'key' => $key,
            ]);
            $loc = $res->json('results.0.geometry.location');
            if ($res->json('status') !== 'OK' || ! isset($loc['lat'], $loc['lng'])) {
                Log::info('Fleet geocode: no result', ['place' => $place, 'status' => $res->json('status'), 'error' => $res->json('error_message')]);

                return null;
            }

            $point = [round((float) $loc['lat'], 7), round((float) $loc['lng'], 7)];
            Cache::put($cacheKey, $point, now()->addDays(30));

            return $point;
        } catch (\Throwable $e) {
            Log::warning('Fleet geocode failed', ['place' => $place, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
