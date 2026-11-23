<?php

namespace App\Services\Fleet;

use App\Models\TaxiRoute;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Live "From ₹X" price for an intercity route: the cheapest fleet One Way fare across the vehicle models, calculated
 * with the same rules as the admin Add Booking screen (zone fares, outstation packages, tax) from the road distance
 * between the two city centres. Cached; null when the fleet connection, city coordinates or a fare are missing, so
 * callers fall back to the route's own starting fare from Admin → Routes.
 */
class RoutePriceService
{
    private const TTL = 21600;       // 6 hours

    private const TTL_MISS = 1800;   // retry a route without a price after 30 minutes

    /** @var array<int, array|null> */
    private array $memo = [];

    public function __construct(private readonly FleetFareService $fares, private readonly RouteMetrics $metrics) {}

    /**
     * @return array{total: float, formatted: string, vehicle: string, distance_km: float, models: array<int, array{total: float, formatted: string}>}|null
     */
    public function forRoute(TaxiRoute $route): ?array
    {
        if (array_key_exists($route->id, $this->memo)) {
            return $this->memo[$route->id];
        }
        if (! $this->fares->available()) {
            return $this->memo[$route->id] = null;
        }

        $route->loadMissing(['origin', 'destination']);
        $o = $route->origin;
        $d = $route->destination;
        if (! $o?->latitude || ! $d?->latitude) {
            return $this->memo[$route->id] = null;
        }

        $version = Cache::rememberForever('fleet.route_prices.version', fn () => 1);
        $key = "fleet.route_price.{$version}.{$route->id}.".optional($route->updated_at)->timestamp.'.'.md5($o->latitude.$o->longitude.$d->latitude.$d->longitude);

        $cached = Cache::get($key);
        if ($cached !== null) {
            return $this->memo[$route->id] = ($cached['none'] ?? false) ? null : $cached;
        }

        $price = $this->calculate($route, (float) $o->latitude, (float) $o->longitude, (float) $d->latitude, (float) $d->longitude);
        Cache::put($key, $price ?? ['none' => true], $price ? self::TTL : self::TTL_MISS);

        return $this->memo[$route->id] = $price;
    }

    /** Drop every cached route price (e.g. after fares change in the fleet admin). */
    public function flush(): void
    {
        Cache::forever('fleet.route_prices.version', (int) Cache::get('fleet.route_prices.version', 1) + 1);
        $this->memo = [];
    }

    private function calculate(TaxiRoute $route, float $oLat, float $oLng, float $dLat, float $dLng): ?array
    {
        try {
            $road = $this->metrics->resolve($oLat, $oLng, $dLat, $dLng,
                $route->distance_km ? (float) $route->distance_km : null,
                $route->duration_minutes ? (int) $route->duration_minutes * 60 : null);
            if (! $road) {
                return null;
            }

            $best = null;
            $perModel = [];
            foreach ($this->fares->models(FleetFareService::OUTSTATION) as $model) {
                $r = $this->fares->estimate(new FleetTrip(
                    tripType: FleetFareService::OUTSTATION,
                    modelId: $model['model_id'],
                    pickupLat: $oLat, pickupLng: $oLng, dropLat: $dLat, dropLng: $dLng,
                    distanceKm: $road['km'], durationSec: $road['sec'],
                    pickupAt: CarbonImmutable::now(config('fleet.timezone')),
                ));
                if (! $r['available']) {
                    continue;
                }
                $perModel[$model['model_id']] = ['total' => (float) $r['total'], 'formatted' => Money::format($r['total'])];
                if ($best === null || (float) $r['total'] < $best['total']) {
                    $best = ['total' => (float) $r['total'], 'formatted' => Money::format($r['total']), 'vehicle' => $model['model_name'], 'distance_km' => $road['km']];
                }
            }

            return $best ? $best + ['models' => $perModel] : null;
        } catch (\Throwable $e) {
            Log::warning('Live route price failed', ['route' => $route->id, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
