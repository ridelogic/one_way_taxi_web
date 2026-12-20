<?php

namespace App\Services\Fleet;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Fleet backend data (shared by the OnewayTaxi admin, driver app and passenger app), reached only through the
 * admin's web API: POST {FLEET_ADMIN_URL}/webapi/db with header X-Web-Key: {FLEET_API_KEY}.
 *
 * The website has no MongoDB connection and needs no PHP mongodb extension — every read, insert and update is
 * run by the admin on its own connection. Documents come back as plain arrays.
 */
class FleetMongo
{
    /** Read results within one web request, so the same lookup is not sent twice. */
    private array $memo = [];

    /** After a failed call the API is not tried again for this many seconds; pages use the website's own fares meanwhile. */
    private const PAUSE_SECONDS = 60;

    private const PAUSE_KEY = 'fleet.api_paused';

    /** Whether fleet integration is switched on, the admin API is configured, and it has not just failed. */
    public function available(): bool
    {
        return (bool) config('fleet.enabled')
            && config('fleet.admin_url') !== ''
            && (string) config('fleet.api_key') !== ''
            && ! Cache::has(self::PAUSE_KEY);
    }

    /** @return array<string, mixed>|null */
    public function findOne(string $collection, array $filter, array $options = []): ?array
    {
        $doc = $this->call('findOne', $collection, ['filter' => $filter, 'options' => $options], true);

        return is_array($doc) ? $doc : null;
    }

    /** @return array<int, array<string, mixed>> */
    public function find(string $collection, array $filter = [], array $options = []): array
    {
        return (array) $this->call('find', $collection, ['filter' => $filter, 'options' => $options], true);
    }

    public function count(string $collection, array $filter): int
    {
        return (int) $this->call('count', $collection, ['filter' => $filter], true);
    }

    /** @return array<int, array<string, mixed>> */
    public function aggregate(string $collection, array $pipeline): array
    {
        return (array) $this->call('aggregate', $collection, ['pipeline' => $pipeline], true);
    }

    /** Next integer _id for collections that use auto-increment style ids (passengers, passengers_logs). */
    public function nextId(string $collection): int
    {
        return (int) $this->call('nextId', $collection, []);
    }

    public function insertOne(string $collection, array $doc): void
    {
        $this->memo = [];
        $this->call('insertOne', $collection, ['doc' => $doc]);
    }

    /** Field update ($set) of one document, matched by _id. */
    public function updateOne(string $collection, array $filter, array $update): void
    {
        $this->memo = [];
        $this->call('updateOne', $collection, ['filter' => $filter, 'update' => $update]);
    }

    /** A date field value for insertOne / updateOne; the admin stores it as a MongoDB date. */
    public function date(\DateTimeInterface $at): array
    {
        return ['$date' => $at->getTimestamp() * 1000];
    }

    private function call(string $op, string $collection, array $args, bool $cacheable = false): mixed
    {
        $payload = ['op' => $op, 'collection' => $collection] + $args;
        $memoKey = $cacheable ? md5(json_encode($payload)) : null;
        if ($memoKey && array_key_exists($memoKey, $this->memo)) {
            return $this->memo[$memoKey];
        }

        if (Cache::has(self::PAUSE_KEY)) {
            throw new RuntimeException('Fleet API paused after a recent failure');
        }

        try {
            $res = Http::connectTimeout(5)
                ->timeout((int) config('fleet.api_timeout', 10))
                ->withHeaders(['X-Web-Key' => (string) config('fleet.api_key')])
                ->acceptJson()
                ->withBody(json_encode($payload, JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'application/json')
                ->post(config('fleet.admin_url').'/webapi/db');
        } catch (ConnectionException $e) {
            $this->pause('unreachable: '.$e->getMessage());
            throw new RuntimeException("Fleet API {$op} {$collection} failed: ".$e->getMessage(), 0, $e);
        }

        if (! $res->successful() || (int) $res->json('status') !== 1) {
            // 400 / 403 concern this one query; anything else (bad key, server error, not deployed) affects every call.
            if (! in_array($res->status(), [400, 403], true)) {
                $this->pause("HTTP {$res->status()}");
            }
            throw new RuntimeException("Fleet API {$op} {$collection} failed: HTTP {$res->status()} ".($res->json('error') ?? substr($res->body(), 0, 200)));
        }

        $result = $res->json('result');

        return $memoKey ? ($this->memo[$memoKey] = $result) : $result;
    }

    private function pause(string $reason): void
    {
        Cache::put(self::PAUSE_KEY, true, self::PAUSE_SECONDS);
        Log::error('Fleet API failed — using website fares for '.self::PAUSE_SECONDS.' seconds', ['reason' => $reason, 'url' => config('fleet.admin_url')]);
    }
}
