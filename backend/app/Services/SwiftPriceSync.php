<?php

namespace App\Services;

use App\Models\Service;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class SwiftPriceSync
{
    public const FLEET_URL = 'https://swift.rent/backend/api/fleet?language_id=en';

    public const TRANSFERS_URL = 'https://transfer.swift.rent/api/transfers?language_id=en';

    public function run(bool $dryRun = false): array
    {
        $responses = Http::pool(fn (Pool $pool) => [
            $pool->as('fleet')->acceptJson()->connectTimeout(5)->timeout(25)->withoutRedirecting()->get(self::FLEET_URL),
            $pool->as('transfers')->acceptJson()->connectTimeout(5)->timeout(25)->withoutRedirecting()->get(self::TRANSFERS_URL),
        ]);
        $fleet = $this->document($responses['fleet'] ?? null, 'products');
        $transfers = $this->document($responses['transfers'] ?? null, 'transferTypes');
        $rates = $this->rates($fleet, $transfers);

        return DB::transaction(function () use ($rates, $dryRun) {
            $services = Service::where('active', true)->where('supplier->code', 'swift')->lockForUpdate()->get();
            if ($services->isEmpty()) {
                throw new RuntimeException('No active imported services are configured for price synchronization.');
            }
            $plans = [];
            $seen = [];
            $stats = ['checked' => $services->count(), 'updated' => 0, 'changed_tariffs' => 0, 'applied' => ! $dryRun];
            foreach ($services as $service) {
                $reference = data_get($service->supplier, 'reference');
                $rate = $rates[$reference] ?? null;
                if (! $rate || isset($seen[$reference]) || $rate['type'] !== $service->type || $service->currency !== 'AMD') {
                    throw new RuntimeException('The complete current AMD price list could not be matched to the imported catalog.');
                }
                $seen[$reference] = true;
                $supplier = $service->supplier;
                $next = [...$supplier, 'tariffs' => $rate['tariffs']];
                if ($service->type === 'transport') {
                    $next['minimum_days'] = 7;
                    $next['deposit'] = $rate['deposit'];
                }
                foreach ($rate['tariffs'] as $tariff) {
                    $old = collect($supplier['tariffs'] ?? [])->firstWhere('key', $tariff['key']);
                    if (! $old || (float) $old['price'] !== $tariff['price']) {
                        $stats['changed_tariffs']++;
                    }
                }
                if ($next != $supplier || (float) $service->price_from !== $rate['price_from']) {
                    $next['synced_at'] = now()->toIso8601String();
                    $plans[] = [$service, $next, $rate['price_from']];
                }
            }
            // Validate every tracked item before writing any prices. Bookings are never updated.
            $stats['updated'] = count($plans);
            if (! $dryRun) {
                foreach ($plans as [$service, $supplier, $startingPrice]) {
                    $service->forceFill(['price_from' => $startingPrice, 'supplier' => $supplier])->saveOrFail();
                }
            }

            return $stats;
        });
    }

    private function document(mixed $response, string $collection): array
    {
        if (! $response instanceof Response || $response->status() !== 200) {
            throw new RuntimeException('The public price feed is unavailable; existing prices have been preserved.');
        }
        $data = $response->json();
        if (! is_array($data) || ($data['success'] ?? null) !== true || ! is_array($data[$collection] ?? null) || ! count($data[$collection])) {
            throw new RuntimeException('The public price feed is incomplete; existing prices have been preserved.');
        }
        if (isset($data['currency']) && $data['currency'] !== 'AMD') {
            throw new RuntimeException('The public price feed is not denominated in AMD.');
        }

        return $data;
    }

    private function rates(array $fleet, array $transfers): array
    {
        $rates = [];
        $carLabels = [
            'price1' => ['hy' => '1 օր', 'ru' => '1 день', 'en' => '1 day'],
            'price2_3' => ['hy' => '2–3 օր', 'ru' => '2–3 дня', 'en' => '2–3 days'],
            'price4_6' => ['hy' => '4–6 օր', 'ru' => '4–6 дней', 'en' => '4–6 days'],
            'price7' => ['hy' => '7+ օր', 'ru' => '7+ дней', 'en' => '7+ days'],
        ];
        foreach ($fleet['products'] as $car) {
            if (! is_array($car) || ! in_array($car['show_status'] ?? null, [0, 1, '0', '1'], true)) {
                throw new RuntimeException('Invalid vehicle status in the public price feed.');
            }
            if (! (int) $car['show_status']) {
                continue;
            }
            $reference = 'car:'.$this->integer($car['id'] ?? null, 1);
            $tariffs = [];
            foreach ($carLabels as $key => $label) {
                // Swift's public API already applies seasonal discounts. Never discount again.
                $tariffs[] = ['key' => $key, 'label' => $label, 'price' => $this->amount($car[$key] ?? null)];
            }
            $this->addRate($rates, $reference, [
                'type' => 'transport', 'price_from' => $this->amount($car['price7'] ?? null),
                'tariffs' => $tariffs, 'deposit' => $this->amount($car['deposit'] ?? null, true),
            ]);
        }
        $labels = [
            'standard' => ['hy' => 'Ստանդարտ', 'ru' => 'Стандарт', 'en' => 'Standard'],
            'minivan' => ['hy' => 'Մինիվեն', 'ru' => 'Минивэн', 'en' => 'Minivan'],
            '4X4-drive' => ['hy' => 'Ամենագնաց', 'ru' => 'Внедорожник', 'en' => 'SUV'],
        ];
        $categories = [];
        foreach ($transfers['categories'] ?? [] as $category) {
            $id = $this->integer($category['id'] ?? null, 1);
            if (isset($categories[$id]) || ! is_string($category['slug'] ?? null)) {
                throw new RuntimeException('Invalid transfer category in the public price feed.');
            }
            $categories[$id] = $category['slug'];
        }
        foreach ($transfers['transferTypes'] as $group) {
            if (! is_array($group) || ! in_array($group['show_status'] ?? null, [0, 1, '0', '1'], true) || ! is_array($group['transfers'] ?? null)) {
                throw new RuntimeException('Invalid route group in the public price feed.');
            }
            if (! (int) $group['show_status']) {
                continue;
            }
            foreach ($group['transfers'] as $route) {
                if (! is_array($route) || ! in_array($route['show_status'] ?? null, [0, 1, '0', '1'], true)) {
                    throw new RuntimeException('Invalid route status in the public price feed.');
                }
                if (! (int) $route['show_status']) {
                    continue;
                }
                if (! is_array($route['price'] ?? null) || ! count($route['price'])) {
                    throw new RuntimeException('Missing transfer class prices.');
                }
                $tariffs = [];
                foreach ($route['price'] as $id => $tariff) {
                    $key = $categories[$id] ?? null;
                    if (! $key || ! isset($labels[$key]) || ! is_array($tariff)) {
                        throw new RuntimeException('Unknown transfer class in the public price feed.');
                    }
                    $tariffs[] = [
                        'key' => $key, 'label' => $labels[$key], 'price' => $this->amount($tariff['price'] ?? null),
                        'passengers' => $this->integer($tariff['passengers'] ?? null, 1),
                        'luggage' => $this->integer($tariff['luggage'] ?? null, 0),
                    ];
                }
                usort($tariffs, fn ($a, $b) => $a['price'] <=> $b['price']);
                $this->addRate($rates, 'transfer:'.$this->integer($route['id'] ?? null, 1), [
                    'type' => 'transfer', 'price_from' => $tariffs[0]['price'], 'tariffs' => $tariffs,
                ]);
            }
        }

        return $rates;
    }

    private function addRate(array &$rates, string $reference, array $rate): void
    {
        if (isset($rates[$reference])) {
            throw new RuntimeException('Duplicate supplier reference in the public price feed.');
        }
        $rates[$reference] = $rate;
    }

    private function amount(mixed $value, bool $allowZero = false): float
    {
        if (! is_numeric($value) || ! is_finite((float) $value) || (float) $value < ($allowZero ? 0 : 0.01) || (float) $value > 99999999 || round((float) $value, 2) !== (float) $value) {
            throw new RuntimeException('Invalid AMD amount in the public price feed.');
        }

        return (float) $value;
    }

    private function integer(mixed $value, int $minimum): int
    {
        if (! is_numeric($value) || (int) $value != $value || (int) $value < $minimum || (int) $value > 1000000) {
            throw new RuntimeException('Invalid ID or capacity in the public price feed.');
        }

        return (int) $value;
    }
}
