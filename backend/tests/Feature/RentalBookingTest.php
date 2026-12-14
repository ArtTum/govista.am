<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Service;
use App\Services\SwiftCatalogImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class RentalBookingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(SwiftCatalogImport::class)->run(json_decode(file_get_contents(database_path('data/swift-catalog.json')), true, 512, JSON_THROW_ON_ERROR), true);
        Http::preventStrayRequests();
    }

    private function trip(): array
    {
        return ['locale' => 'en', 'pickup_date' => now()->addDays(30)->toDateString(), 'pickup_time' => '10:00',
            'return_date' => now()->addDays(32)->toDateString(), 'return_time' => '12:00',
            'pickup_location' => 1, 'dropoff_location' => 2, 'round_trip' => false, 'reverse' => false,
            'passengers' => 2, 'bags' => 1, 'class_key' => 'standard', 'additionals' => [['id' => 1, 'quantity' => 1]],
        ];
    }

    private function fakeCar(): void
    {
        $product = ['id' => 10, 'passenger_count' => 5, 'luggage_count' => 2, 'deposit' => 100000, 'kasko_deposit' => 50000, 'categories' => []];
        Http::fake([
            'https://swift.rent/backend/api/booking/step-2*' => Http::response(['success' => true, 'product' => $product,
                'locations' => [['title' => 'Yerevan', 'locations' => [['id' => 1, 'title' => 'Downtown office', 'price' => 0], ['id' => 2, 'title' => 'Airport', 'price' => 8000], ['id' => 3, 'title' => 'Other location', 'price' => 5000]]]],
                'additionals' => [['id' => 1, 'title' => 'Infant seat', 'description' => '<p>Swift Rent seat</p>', 'count' => 3, 'price' => 2000]],
            ]),
            'https://swift.rent/backend/api/booking/step-3*' => Http::response(['success' => true, 'product' => $product, 'daysDifference' => 3,
                'dayPrice' => 15000, 'totalPrice' => 59000, 'extraFee' => 0,
                'additionalsInfo' => [['id' => 1, 'title' => 'Infant seat', 'price' => 6000, 'my_count' => 1]],
            ]),
        ]);
    }

    private function payload(Service $service, string $token, array $trip): array
    {
        return ['type' => $service->type, 'item_id' => $service->id, 'item_title' => 'Untrusted title',
            'name' => 'Jane Smith', 'email' => 'booking@example.test', 'phone' => '+37441000000',
            'start_date' => $trip['pickup_date'], 'end_date' => $trip['return_date'], 'participants' => $trip['passengers'], 'locale' => 'en',
            'submission_key' => (string) Str::uuid(), 'total_price' => 1,
            'request_details' => ['rental_quote_token' => $token, 'first_name' => 'Jane', 'last_name' => 'Smith', 'terms_accepted' => true,
                'flight_number' => 'FZ715', 'dropoff_address' => 'Hotel entrance, Tsaghkadzor', 'pickup_address' => 'Hotel lobby'],
        ];
    }

    public function test_car_dates_and_services_use_a_server_quote_without_exposing_supplier_or_creating_remote_orders(): void
    {
        $this->fakeCar();
        $options = $this->getJson('/api/v1/rental-booking/car-ford-fiesta/options?locale=en')->assertOk();
        $options->assertJsonCount(21, 'choices')->assertJsonPath('locations.2.other', true);
        $this->assertStringNotContainsString('swift', strtolower($options->getContent()));
        $trip = $this->trip();
        $quote = $this->postJson('/api/v1/rental-booking/car-ford-fiesta/quote', $trip)->assertOk()
            ->assertJsonPath('total', 59000)->assertJsonPath('days', 3)->assertJsonPath('location_fee', 8000);
        $service = Service::where('slug', 'car-ford-fiesta')->sole();
        $body = $this->payload($service, $quote['token'], $trip);
        $response = $this->postJson('/api/v1/bookings', $body)->assertCreated();
        $booking = Booking::where('reference', $response['reference'])->sole();
        $this->assertSame('59000.00', $booking->total_price);
        $this->assertSame('new', $booking->status);
        $this->assertSame('FZ715', $booking->request_details['flight_number']);
        $this->assertSame(59000, $booking->request_details['rental_booking']['price']['total']);
        $this->assertSame($service->title['en'], $booking->item_title);
        $this->assertArrayNotHasKey('rental_quote_token', $booking->request_details);
        $this->travel(1)->minutes();
        $this->postJson('/api/v1/bookings', $body)->assertCreated()->assertJsonPath('reference', $response['reference']);
        $this->assertDatabaseCount('bookings', 1);
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET' || str_contains($request->url(), 'booking@example.test') || str_contains($request->url(), 'Jane'));
    }

    public function test_transfer_direction_round_trip_capacity_and_full_vehicle_price_are_recorded(): void
    {
        $trip = [...$this->trip(), 'passengers' => 5, 'bags' => 5, 'class_key' => 'minivan', 'reverse' => true, 'round_trip' => true, 'additionals' => []];
        $response = $this->postJson('/api/v1/rental-booking/transfer-zvartnots-tsaghkadzor/quote', $trip)->assertOk()
            ->assertJsonPath('total', 60000)->assertJsonPath('origin', 'Tsaghkadzor')->assertJsonPath('destination', 'Zvartnots')
            ->assertJsonPath('pickup_address_required', true)->assertJsonPath('dropoff_address_required', false);
        $service = Service::where('slug', 'transfer-zvartnots-tsaghkadzor')->sole();
        $this->postJson('/api/v1/bookings', $this->payload($service, $response['token'], $trip))->assertCreated();
        $this->assertSame(5, Booking::sole()->participants);
        $this->assertSame('60000.00', Booking::sole()->total_price);
        $this->assertTrue(Booking::sole()->request_details['rental_booking']['selection']['round_trip']);
        Http::assertNothingSent();
    }

    public function test_invalid_capacity_and_dates_cannot_create_a_quote(): void
    {
        $trip = [...$this->trip(), 'passengers' => 5, 'class_key' => 'standard'];
        $this->postJson('/api/v1/rental-booking/transfer-zvartnots-tsaghkadzor/quote', $trip)->assertUnprocessable();
        $this->postJson('/api/v1/rental-booking/transfer-zvartnots-tsaghkadzor/quote', [...$trip, 'passengers' => 2, 'round_trip' => true, 'return_date' => $trip['pickup_date'], 'return_time' => '09:00'])->assertUnprocessable();
        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_expired_quotes_and_quotes_for_another_service_cannot_be_submitted(): void
    {
        $trip = $this->trip();
        $quote = $this->postJson('/api/v1/rental-booking/transfer-zvartnots-yerevan/quote', $trip)->assertOk();
        $wrong = Service::where('slug', 'transfer-zvartnots-tsaghkadzor')->sole();
        $this->postJson('/api/v1/bookings', $this->payload($wrong, $quote['token'], $trip))->assertUnprocessable();
        $this->travel(16)->minutes();
        $right = Service::where('slug', 'transfer-zvartnots-yerevan')->sole();
        $this->postJson('/api/v1/bookings', $this->payload($right, $quote['token'], $trip))->assertUnprocessable();
        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_contact_requirements_terms_and_exact_addresses_are_enforced(): void
    {
        $trip = $this->trip();
        $quote = $this->postJson('/api/v1/rental-booking/transfer-zvartnots-yerevan/quote', $trip)->assertOk();
        $service = Service::where('slug', 'transfer-zvartnots-yerevan')->sole();
        $body = $this->payload($service, $quote['token'], $trip);
        $body['request_details']['terms_accepted'] = false;
        $this->postJson('/api/v1/bookings', $body)->assertUnprocessable();
        $body['request_details']['terms_accepted'] = true;
        $body['request_details']['dropoff_address'] = '';
        $this->postJson('/api/v1/bookings', $body)->assertUnprocessable();
        $body['request_details']['dropoff_address'] = 'Hotel';
        $body['phone'] = '';
        $this->postJson('/api/v1/bookings', $body)->assertUnprocessable();
        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_source_outage_returns_unavailable_instead_of_an_invented_car_quote(): void
    {
        Http::fake(['https://swift.rent/backend/api/booking/*' => Http::response([], 503)]);
        $this->postJson('/api/v1/rental-booking/car-ford-fiesta/quote', $this->trip())->assertStatus(503);
        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_required_driver_and_border_services_are_priced_and_missing_extras_are_rejected(): void
    {
        $product = ['id' => 10, 'passenger_count' => 5, 'luggage_count' => 2, 'deposit' => 100000, 'kasko_deposit' => 50000, 'categories' => [['slug' => 'only-with-driver']]];
        $options = ['success' => true, 'product' => $product, 'locationCheck' => true,
            'locations' => [['title' => 'Tbilisi', 'locations' => [['id' => 4, 'title' => 'Airport']]]],
            'additionals' => [
                ['id' => 4, 'title' => 'Insurance', 'price' => 10000, 'count' => 1],
                ['id' => 5, 'title' => 'Entering Georgia', 'price' => 25000, 'count' => 1],
                ['id' => 10, 'title' => 'Chauffeur', 'price' => 15000, 'count' => 1],
            ],
        ];
        $price = ['success' => true, 'product' => $product, 'daysDifference' => 3, 'dayPrice' => 15000, 'totalPrice' => 115000, 'extraFee' => 0,
            'additionalsInfo' => [['id' => 5, 'title' => 'Entering Georgia', 'price' => 25000, 'my_count' => 1], ['id' => 10, 'title' => 'Chauffeur', 'price' => 45000, 'my_count' => 1]],
        ];
        $incomplete = [...$price, 'additionalsInfo' => [], 'totalPrice' => 45000];
        Http::fake(['*step-2*' => Http::response($options), '*step-3*' => Http::sequence()->push($price)->push($incomplete)]);
        $trip = [...$this->trip(), 'pickup_location' => 4, 'dropoff_location' => 4, 'additionals' => [['id' => 4, 'quantity' => 1]]];
        $quote = $this->postJson('/api/v1/rental-booking/car-ford-fiesta/quote', $trip)->assertOk()->assertJsonPath('deposit', 0)->assertJsonPath('total', 115000);
        $this->assertEqualsCanonicalizing([5, 10], array_column($quote['selection']['additionals'], 'id'));

        $this->postJson('/api/v1/rental-booking/car-ford-fiesta/quote', $trip)->assertStatus(503);
    }
}
