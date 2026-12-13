<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Service;
use App\Services\SwiftCatalogImport;
use App\Services\SwiftPriceSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SwiftPriceSyncTest extends TestCase
{
    use RefreshDatabase;

    private function prepareCatalog(): array
    {
        $manifest = json_decode(file_get_contents(database_path('data/swift-catalog.json')), true, 512, JSON_THROW_ON_ERROR);
        app(SwiftCatalogImport::class)->run($manifest, true);
        $fleet = ['success' => true, 'products' => []];
        $transfers = ['success' => true, 'categories' => [
            ['id' => 2, 'slug' => 'standard'], ['id' => 3, 'slug' => 'minivan'], ['id' => 5, 'slug' => '4X4-drive'],
        ], 'transferTypes' => [['show_status' => 1, 'transfers' => []]]];
        $categoryIds = ['standard' => 2, 'minivan' => 3, '4X4-drive' => 5];
        foreach ($manifest['records'] as $record) {
            $id = (int) explode(':', $record['supplier']['reference'])[1];
            $rates = $record['supplier']['tariffs'];
            if ($record['type'] === 'transport') {
                $fleet['products'][] = ['id' => $id, 'show_status' => 1, 'deposit' => $record['supplier']['deposit'], ...collect($rates)->pluck('price', 'key')->all()];
            } else {
                $price = [];
                foreach ($rates as $rate) {
                    $price[$categoryIds[$rate['key']]] = collect($rate)->only(['price', 'passengers', 'luggage'])->all();
                }
                $transfers['transferTypes'][0]['transfers'][] = ['id' => $id, 'show_status' => 1, 'price' => $price];
            }
        }

        return [$fleet, $transfers];
    }

    private function fakeFeeds(array $fleet, array $transfers): void
    {
        Http::preventStrayRequests();
        Http::fake([SwiftPriceSync::FLEET_URL => Http::response($fleet), SwiftPriceSync::TRANSFERS_URL => Http::response($transfers)]);
    }

    public function test_sync_uses_discounted_rates_exactly_and_preserves_bookings_manual_content_and_branding(): void
    {
        [$fleet, $transfers] = $this->prepareCatalog();
        $car = Service::where('supplier->reference', 'car:10')->sole();
        $transfer = Service::where('supplier->reference', 'transfer:5')->sole();
        $car->update(['title' => ['hy' => 'Իմ խմբագրած վերնագիրը', 'ru' => 'Своё название', 'en' => 'Custom title']]);
        $booking = Booking::create([
            'reference' => 'SYNC-PRESERVE', 'type' => 'transfer', 'item_id' => $transfer->id,
            'item_title' => 'Original inquiry', 'name' => 'Price sync QA', 'email' => 'sync@example.test',
            'participants' => 5, 'message' => 'Minivan · 30,000 AMD', 'status' => 'processing',
            'total_price' => 30000, 'currency' => 'AMD', 'request_details' => ['supplier' => $transfer->supplier],
        ]);
        $event = $booking->events()->create(['status' => 'processing', 'message' => 'Private reply draft', 'internal' => true]);
        $bookingBefore = $booking->fresh()->getRawOriginal();
        $eventBefore = $event->fresh()->getRawOriginal();
        $manualBefore = Service::whereNull('supplier')->get()->map->getRawOriginal()->all();
        $fleet['products'][0]['price7'] = 11025;
        $fleet['products'][0]['discount'] = 30;
        foreach ($transfers['transferTypes'][0]['transfers'] as &$route) {
            if ($route['id'] === 5) {
                $route['price'][2]['price'] = 25000;
                $route['price'][3]['price'] = 32000;
                $route['price'][5]['price'] = 28000;
            }
        }
        unset($route);
        $this->fakeFeeds($fleet, $transfers);
        $this->artisan('swift:sync-prices')->assertSuccessful();
        $this->assertSame('11025.00', $car->fresh()->price_from);
        $this->assertSame('25000.00', $transfer->fresh()->price_from);
        $this->assertSame(32000.0, (float) collect($transfer->fresh()->supplier['tariffs'])->firstWhere('key', 'minivan')['price']);
        $this->assertSame('Custom title', $car->fresh()->title['en']);
        $this->assertSame($bookingBefore, $booking->fresh()->getRawOriginal());
        $this->assertSame($eventBefore, $event->fresh()->getRawOriginal());
        $this->assertSame($manualBefore, Service::whereNull('supplier')->get()->map->getRawOriginal()->all());
        $this->assertSame(2, Cache::get('swift-prices:status')['updated']);
        $this->assertTrue(Cache::get('swift-prices:status')['success']);
        foreach (['hy', 'ru', 'en'] as $locale) {
            $response = $this->getJson('/api/v1/services/'.$transfer->slug.'?locale='.$locale)->assertOk();
            $this->assertDoesNotMatchRegularExpression('/swift(?:\\.rent|\\s+rent)/i', $response->getContent());
        }
        Http::assertSent(fn (Request $request) => $request->url() === SwiftPriceSync::FLEET_URL && $request->method() === 'GET' && $request->body() === '');
        Http::assertSentCount(2);
        $firstUpdate = $car->fresh()->updated_at;
        $this->travel(10)->minutes();
        $this->artisan('swift:sync-prices')->assertSuccessful();
        $this->assertSame(0, Cache::get('swift-prices:status')['updated']);
        $this->assertEquals($firstUpdate, $car->fresh()->updated_at);
    }

    public function test_dry_run_reports_differences_without_changing_services_or_status(): void
    {
        [$fleet, $transfers] = $this->prepareCatalog();
        $before = Service::all()->toJson();
        $fleet['products'][0]['price7'] = 11025;
        $this->fakeFeeds($fleet, $transfers);
        $this->artisan('swift:sync-prices --dry-run')->assertSuccessful();
        $this->assertSame($before, Service::all()->toJson());
        $this->assertNull(Cache::get('swift-prices:status'));
    }

    public function test_unavailable_feed_keeps_all_prices_and_records_failure(): void
    {
        [$fleet, $transfers] = $this->prepareCatalog();
        $before = Service::all()->toJson();
        Http::fake([SwiftPriceSync::FLEET_URL => Http::response($fleet), SwiftPriceSync::TRANSFERS_URL => Http::response([], 503)]);
        $this->artisan('swift:sync-prices')->assertFailed();
        $this->assertSame($before, Service::all()->toJson());
        $this->assertFalse(Cache::get('swift-prices:status')['success']);
    }

    public function test_partial_feed_cannot_apply_partial_updates(): void
    {
        [$fleet, $transfers] = $this->prepareCatalog();
        $before = Service::all()->toJson();
        $fleet['products'][0]['price7'] = 11025;
        $partial = $transfers;
        array_pop($partial['transferTypes'][0]['transfers']);
        $this->fakeFeeds($fleet, $partial);
        $this->artisan('swift:sync-prices')->assertFailed();
        $this->assertSame($before, Service::all()->toJson());
    }

    public function test_zero_price_feed_cannot_apply_partial_updates(): void
    {
        [$fleet, $transfers] = $this->prepareCatalog();
        $before = Service::all()->toJson();
        $fleet['products'][0]['price7'] = 11025;
        $transfers['transferTypes'][0]['transfers'][0]['price'][2]['price'] = 0;
        $this->fakeFeeds($fleet, $transfers);
        $this->artisan('swift:sync-prices')->assertFailed();
        $this->assertSame($before, Service::all()->toJson());
    }

    public function test_overlapping_command_does_not_fetch_or_apply_prices(): void
    {
        $this->prepareCatalog();
        Http::fake();
        $lock = Cache::lock('swift-prices:sync-lock', 180);
        $this->assertTrue($lock->get());
        try {
            $this->artisan('swift:sync-prices')->assertSuccessful();
            Http::assertNothingSent();
        } finally {
            $lock->release();
        }
    }

    public function test_other_currencies_are_rejected_without_touching_the_catalog(): void
    {
        [$fleet, $transfers] = $this->prepareCatalog();
        $before = Service::all()->toJson();
        $fleet['currency'] = 'USD';
        $this->fakeFeeds($fleet, $transfers);
        $this->artisan('swift:sync-prices')->assertFailed();
        $this->assertSame($before, Service::all()->toJson());
    }
}
