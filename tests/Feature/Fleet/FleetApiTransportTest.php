<?php

namespace Tests\Feature\Fleet;

use App\Services\Fleet\FleetMongo;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/** The website reads and writes fleet data through the admin's /webapi/db endpoint. */
class FleetApiTransportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['fleet.enabled' => true, 'fleet.admin_url' => 'https://admin.test', 'fleet.api_key' => 'secret']);
    }

    public function test_reads_go_to_the_admin_api_with_the_key_and_are_reused_within_a_request(): void
    {
        Http::fake(['admin.test/webapi/db' => Http::response(['status' => 1, 'result' => [['_id' => 3, 'model_name' => 'Sedan']]])]);
        $mongo = new FleetMongo;

        $this->assertTrue($mongo->available());
        $rows = $mongo->find('motor_model', ['model_status' => 'A'], ['sort' => ['_id' => 1]]);
        $mongo->find('motor_model', ['model_status' => 'A'], ['sort' => ['_id' => 1]]);

        $this->assertSame('Sedan', $rows[0]['model_name']);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://admin.test/webapi/db'
            && $r->header('X-Web-Key')[0] === 'secret'
            && $r['op'] === 'find' && $r['collection'] === 'motor_model'
            && $r['filter'] === ['model_status' => 'A'] && $r['options'] === ['sort' => ['_id' => 1]]);
    }

    public function test_writes_send_dates_as_milliseconds_and_keep_empty_objects(): void
    {
        Http::fake(['admin.test/webapi/db' => Http::response(['status' => 1, 'result' => true])]);
        $mongo = new FleetMongo;
        $at = CarbonImmutable::parse('2026-12-18 10:00:00', 'UTC');

        $mongo->insertOne('passengers_logs', ['_id' => 7, 'pickup_time' => $mongo->date($at), 'transaction_info' => (object) []]);

        Http::assertSent(function (Request $r) use ($at) {
            $body = $r->body();

            return $r['op'] === 'insertOne'
                && $r['doc']['pickup_time'] === ['$date' => $at->getTimestamp() * 1000]
                && str_contains($body, '"transaction_info":{}');
        });
    }

    public function test_api_errors_are_raised_so_callers_fall_back(): void
    {
        Http::fake(['admin.test/webapi/db' => Http::response(['status' => 0, 'error' => 'Invalid key'], 401)]);

        $this->expectException(RuntimeException::class);
        (new FleetMongo)->count('people', ['phone' => '9999999999']);
    }

    public function test_an_unreachable_api_is_paused_so_pages_do_not_wait_on_every_call(): void
    {
        $attempts = 0;
        Http::fake(['admin.test/webapi/db' => function () use (&$attempts) {
            $attempts++;
            throw new \Illuminate\Http\Client\ConnectionException('cURL error 60');
        }]);
        $mongo = new FleetMongo;

        try {
            $mongo->find('motor_model');
        } catch (RuntimeException) {
        }

        $this->assertFalse($mongo->available());
        try {
            $mongo->find('package_plans');
            $this->fail('Expected the paused API to refuse the call');
        } catch (RuntimeException) {
        }
        $this->assertSame(1, $attempts);

        $this->travel(61)->seconds();
        $this->assertTrue($mongo->available());
    }

    public function test_a_rejected_query_does_not_pause_the_api(): void
    {
        Http::fake(['admin.test/webapi/db' => Http::response(['status' => 0, 'error' => 'Collection not allowed'], 403)]);

        try {
            (new FleetMongo)->find('people');
        } catch (RuntimeException) {
        }

        $this->assertTrue((new FleetMongo)->available());
    }

    public function test_not_available_without_admin_url_or_key(): void
    {
        config(['fleet.api_key' => '']);
        $this->assertFalse((new FleetMongo)->available());
    }
}
