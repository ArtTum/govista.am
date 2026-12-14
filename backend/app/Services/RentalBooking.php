<?php

namespace App\Services;

use App\Models\Service;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RentalBooking
{
    public function service(string $slug): Service
    {
        return Service::where('slug', $slug)->where('active', true)->where('supplier->code', 'swift')
            ->whereIn('type', ['transport', 'transfer'])->firstOrFail();
    }

    public function options(Service $service, string $locale, array $selection = []): array
    {
        $choices = Service::where('active', true)->where('type', $service->type)->where('supplier->code', 'swift')->orderBy('sort_order')->get()
            ->map(fn ($item) => ['slug' => $item->slug, 'title' => $item->toLocalizedArray($locale)['title']])->all();
        $result = ['service' => $service->toLocalizedArray($locale), 'choices' => $choices, 'locations' => [], 'additionals' => []];
        if ($service->type === 'transfer') {
            $endpoints = explode(' → ', $result['service']['location'], 2);

            return [...$result, 'origin' => $endpoints[0], 'destination' => $endpoints[1] ?? '', 'classes' => $service->supplier['tariffs']];
        }
        $data = $this->carData($service, $locale, $selection);

        return [...$result, 'locations' => $this->locations($data['locations'] ?? []), 'additionals' => $this->additionals($data, $locale)];
    }

    public function quote(Service $service, string $locale, array $selection): array
    {
        $start = $this->dateTime($selection['pickup_date'], $selection['pickup_time']);
        $needsReturn = $service->type === 'transport' || ($selection['round_trip'] ?? false);
        if ($start->isPast()) {
            throw ValidationException::withMessages(['pickup_date' => ['Pickup must be in the future.']]);
        }
        if ($needsReturn) {
            if (empty($selection['return_date']) || empty($selection['return_time'])) {
                throw ValidationException::withMessages(['return_date' => ['Choose the return date and time.']]);
            }
            if (! $this->dateTime($selection['return_date'], $selection['return_time'])->greaterThan($start)) {
                throw ValidationException::withMessages(['return_date' => ['Return must be after pickup.']]);
            }
        } else {
            unset($selection['return_date'], $selection['return_time']);
        }
        $selection = [...$selection, 'round_trip' => $service->type === 'transfer' && ($selection['round_trip'] ?? false), 'reverse' => $service->type === 'transfer' && ($selection['reverse'] ?? false)];
        $quote = $service->type === 'transfer'
            ? $this->transferQuote($service, $locale, $selection)
            : $this->carQuote($service, $locale, $selection);
        $token = Str::random(48);
        $expires = now()->addMinutes(15);
        Cache::put('rental-booking-quote:'.$token, ['service_id' => $service->id, 'type' => $service->type, 'selection' => $selection, 'quote' => $quote, 'calculated_at' => now()->toIso8601String()], $expires);

        return ['token' => $token, 'expires_at' => $expires->toIso8601String(), 'selection' => $selection, ...$quote];
    }

    public function attachToRequest(Service $service, array $data): array
    {
        $details = $data['request_details'];
        $cached = Cache::get('rental-booking-quote:'.$details['rental_quote_token']);
        if (! $cached || $cached['service_id'] !== $service->id || $cached['type'] !== $service->type) {
            throw ValidationException::withMessages(['request_details.rental_quote_token' => ['Refresh the price before sending your booking.']]);
        }
        Validator::make($details, [
            'first_name' => ['required', 'string', 'max:60'], 'last_name' => ['required', 'string', 'max:60'],
            'terms_accepted' => ['required', 'accepted'],
            'pickup_address' => ['nullable', 'string', 'max:500'], 'dropoff_address' => ['nullable', 'string', 'max:500'],
            'flight_number' => ['nullable', 'string', 'max:40'],
        ])->validate();
        Validator::make(['phone' => $data['phone'] ?? null], ['phone' => ['required', 'string', 'max:40']])->validate();
        $selection = $cached['selection'];
        $quote = $cached['quote'];
        foreach (['pickup', 'dropoff'] as $end) {
            if (($quote[$end.'_address_required'] ?? false) && ! filled($details[$end.'_address'] ?? null)) {
                throw ValidationException::withMessages(['request_details.'.$end.'_address' => ['Enter the exact address.']]);
            }
        }
        $name = trim($details['first_name'].' '.$details['last_name']);
        Validator::make(['name' => $name], ['name' => ['max:120']])->validate();
        if ((int) ($data['participants'] ?? 0) !== (int) $selection['passengers'] || ($data['start_date'] ?? '') !== $selection['pickup_date']) {
            throw ValidationException::withMessages(['request_details.rental_quote_token' => ['Your trip changed. Refresh the price.']]);
        }
        $snapshot = ['selection' => $selection, 'price' => $quote, 'calculated_at' => $cached['calculated_at']];
        unset($details['rental_quote_token']);

        return [...$data, 'name' => $name, 'end_date' => $selection['return_date'] ?? null,
            'total_price' => $quote['total'], 'currency' => 'AMD',
            'request_details' => [...$details, 'rental_booking' => $snapshot],
        ];
    }

    private function transferQuote(Service $service, string $locale, array &$selection): array
    {
        $options = $this->options($service, $locale);
        $tariff = collect($options['classes'])->firstWhere('key', $selection['class_key'] ?? '');
        if (! $tariff || $selection['passengers'] > $tariff['passengers'] || $selection['bags'] > $tariff['luggage']) {
            throw ValidationException::withMessages(['class_key' => ['Choose a vehicle with enough passenger and luggage capacity.']]);
        }
        $from = $selection['reverse'] ? $options['destination'] : $options['origin'];
        $to = $selection['reverse'] ? $options['origin'] : $options['destination'];
        $airportFirst = ($service->supplier['origin'] ?? '') === 'Zvartnots';

        return ['currency' => 'AMD', 'total' => (float) $tariff['price'] * ($selection['round_trip'] ? 2 : 1),
            'daily_rate' => null, 'days' => null, 'rental_total' => 0, 'location_fee' => 0, 'deposit' => 0,
            'origin' => $from, 'destination' => $to, 'class_label' => $tariff['label'][$locale],
            'passengers' => $tariff['passengers'], 'bags' => $tariff['luggage'], 'additionals' => [],
            'pickup_address_required' => ! $airportFirst || $selection['reverse'],
            'dropoff_address_required' => ! $airportFirst || ! $selection['reverse'],
        ];
    }

    private function carQuote(Service $service, string $locale, array &$selection): array
    {
        $data = $this->carData($service, $locale, $selection);
        $locations = $this->locations($data['locations'] ?? []);
        $pickup = collect($locations)->firstWhere('id', $selection['pickup_location'] ?? null);
        $dropoff = collect($locations)->firstWhere('id', $selection['dropoff_location'] ?? null);
        if (! $pickup || ! $dropoff) {
            throw ValidationException::withMessages(['pickup_location' => ['Choose valid pickup and drop-off locations.']]);
        }
        if ($selection['passengers'] > (int) ($data['product']['passenger_count'] ?? 0) || $selection['bags'] > (int) ($data['product']['luggage_count'] ?? 0)) {
            throw ValidationException::withMessages(['passengers' => ['The selected car does not have enough capacity.']]);
        }
        $available = collect($this->additionals($data, $locale))->keyBy('id');
        $selected = collect($selection['additionals'] ?? [])->keyBy('id');
        foreach ($selected as $id => $option) {
            if (! $available->has($id) || $option['quantity'] > $available[$id]['maximum']) {
                throw ValidationException::withMessages(['additionals' => ['Choose an available service and quantity.']]);
            }
        }
        foreach ($available as $id => $option) {
            if ($option['required']) $selected->put($id, ['id' => $id, 'quantity' => 1]);
        }
        if ($selected->has(10)) $selected = $selected->except([4, 6, 7]);
        $selection['additionals'] = $selected->values()->all();
        $general = [...$this->carSelection($selection), 'slug' => $this->sourceSlug($service), 'language_id' => $locale];
        $quote = $this->get('step-3', ['slugParams' => ['slug' => $this->sourceSlug($service)], 'language_id' => $locale, 'generalParams' => $general]);
        abort_unless(($quote['product']['id'] ?? null) === (int) explode(':', $service->supplier['reference'])[1], 503, 'Price calculation unavailable.');
        $days = (int) ($quote['daysDifference'] ?? 0);
        abort_unless($days > 0 && $days <= 366, 503, 'Price calculation unavailable.');
        $daily = $this->amount($quote['dayPrice'] ?? null);
        $total = $this->amount($quote['totalPrice'] ?? null);
        $pricedLocations = collect($this->locations($quote['locations'] ?? $data['locations']))->keyBy('id');
        abort_unless($pricedLocations->has($pickup['id']) && $pricedLocations->has($dropoff['id']), 503, 'Price calculation unavailable.');
        $fee = $this->amount($quote['extraFee'] ?? null, true) + $pricedLocations[$pickup['id']]['price'] + $pricedLocations[$dropoff['id']]['price'];
        $extras = collect($quote['additionalsInfo'] ?? [])->map(fn ($option) => [
            'id' => (int) $option['id'], 'title' => $this->text($option['title']),
            'total' => $this->amount($option['price'], true) * (int) $option['my_count'], 'quantity' => (int) $option['my_count'],
        ])->all();
        $expectedExtras = $selected->mapWithKeys(fn ($option) => [$option['id'] => (int) $option['quantity']])->sortKeys()->all();
        $pricedExtras = collect($extras)->mapWithKeys(fn ($option) => [$option['id'] => $option['quantity']])->sortKeys()->all();
        abort_unless(count($extras) === count($expectedExtras) && $pricedExtras === $expectedExtras, 503, 'Price calculation unavailable.');
        abort_unless(abs($daily * $days + $fee + array_sum(array_column($extras, 'total')) - $total) < 0.01, 503, 'Price calculation unavailable.');
        $deposit = $selected->has(10) ? 0 : $this->amount($data['product'][$selected->has(4) || $selected->has(7) ? 'kasko_deposit' : 'deposit'] ?? null, true);

        return ['currency' => 'AMD', 'total' => $total, 'daily_rate' => $daily, 'days' => $days,
            'rental_total' => round($daily * $days, 2), 'location_fee' => $fee, 'deposit' => $deposit,
            'origin' => $pickup['label'], 'destination' => $dropoff['label'], 'additionals' => $extras,
            'pickup_address_required' => $pickup['other'], 'dropoff_address_required' => $dropoff['other'],
        ];
    }

    private function carData(Service $service, string $locale, array $selection): array
    {
        $params = ['slugParams' => ['slug' => $this->sourceSlug($service)], 'language_id' => $locale, 'formData' => json_encode($this->carSelection($selection), JSON_THROW_ON_ERROR)];
        $data = $this->get('step-2', $params);
        abort_unless(($data['product']['id'] ?? null) === (int) explode(':', $service->supplier['reference'])[1], 503, 'Price calculation unavailable.');
        return $data;
    }

    private function sourceSlug(Service $service): string
    {
        $slug = basename(parse_url($service->supplier['url'] ?? '', PHP_URL_PATH) ?: '');
        abort_unless(preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug), 503, 'Price calculation unavailable.');
        return $slug;
    }

    private function carSelection(array $selection): array
    {
        return ['pick_up_date' => $selection['pickup_date'] ?? null, 'pick_up_time' => $selection['pickup_time'] ?? null,
            'drop_off_date' => $selection['return_date'] ?? null, 'drop_off_time' => $selection['return_time'] ?? null,
            'pick_up_location' => $selection['pickup_location'] ?? null, 'drop_off_location' => $selection['dropoff_location'] ?? null,
            'additionals' => array_map(fn ($option) => ['id' => $option['id'], 'my_count' => $option['quantity']], $selection['additionals'] ?? []),
        ];
    }

    private function get(string $step, array $params): array
    {
        try {
            $response = Http::acceptJson()->connectTimeout(4)->timeout(15)->withoutRedirecting()->get('https://swift.rent/backend/api/booking/'.$step, $params);
            $data = $response->json();
            abort_unless($response->ok() && is_array($data) && ($data['success'] ?? false) === true, 503, 'Price calculation unavailable.');
            return $data;
        } catch (\Illuminate\Http\Client\ConnectionException) {
            abort(503, 'Price calculation unavailable.');
        }
    }

    private function locations(array $groups): array
    {
        $locations = [];
        foreach ($groups as $group) foreach ($group['locations'] ?? [] as $location) {
            $locations[] = ['id' => (int) $location['id'], 'label' => $this->text($group['title'].' · '.$location['title']), 'price' => $this->amount($location['price'] ?? 0, true),
                'other' => (bool) preg_match('/other|друг|այլ/iu', $location['title']),
            ];
        }
        abort_unless(count($locations), 503, 'Pickup locations are unavailable.');
        return $locations;
    }

    private function additionals(array $data, string $locale): array
    {
        $onlyDriver = collect($data['product']['categories'] ?? [])->contains('slug', 'only-with-driver');
        $hy = [1 => 'Նորածնի նստատեղ', 2 => 'Շարժական Wi-Fi', 4 => 'Ընդլայնված ապահովագրություն', 5 => 'Վրաստան մուտքի թույլտվություն', 6 => 'Լրացուցիչ վարորդ', 7 => 'Ամբողջական ապահովագրություն', 8 => 'Բարձրացնող նստատեղ', 9 => 'Մանկական նստատեղ', 10 => 'Վարորդի ծառայություն', 11 => 'Կայանման փաթեթ'];
        return collect($data['additionals'] ?? [])->map(fn ($option) => [
            'id' => (int) $option['id'], 'title' => $locale === 'hy' ? ($hy[$option['id']] ?? $this->text($option['title'])) : $this->text($option['title']),
            'description' => $this->text($option['description'] ?? ''), 'price' => $this->amount($option['price'], true),
            'maximum' => max(1, min(10, (int) $option['count'])),
            'required' => ($onlyDriver && (int) $option['id'] === 10) || (($data['locationCheck'] ?? false) && (int) $option['id'] === 5),
        ])->all();
    }

    private function amount(mixed $value, bool $zero = false): float
    {
        abort_unless(is_numeric($value) && is_finite((float) $value) && (float) $value >= ($zero ? 0 : 0.01) && (float) $value <= 99999999, 503, 'Price calculation unavailable.');
        return round((float) $value, 2);
    }

    private function text(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', preg_replace('/swift(?:\s+rent)?/iu', 'GoVista', html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
    }

    private function dateTime(string $date, string $time): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d H:i', $date.' '.$time, 'Asia/Yerevan');
    }
}
