<?php

namespace App\Services\PriceComparison;

use App\Contracts\PriceFetcherInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class NumistaFetcher implements PriceFetcherInterface
{
    private const BASE_URL = 'https://api.numista.com/v3';

    private const CACHE_TTL_HOURS = 24;

    private const MAX_TYPES = 3;

    // USD per gram (approximate spot prices)
    private const SILVER_USD_PER_GRAM = 1.00;

    private const GOLD_USD_PER_GRAM = 97.0;

    private const PLATINUM_USD_PER_GRAM = 31.0;

    // Collector premium multiplier over melt value
    private const SILVER_COLLECTOR_MULTIPLIER = 2.5;

    private const GOLD_COLLECTOR_MULTIPLIER = 1.5;

    public function __construct(
        private readonly string $apiKey,
    ) {}

    public function platform(): string
    {
        return 'numista';
    }

    public function search(string $query, ?int $analysisId = null): array
    {
        try {
            $cacheKey = 'numista_search_'.md5($query);

            $cached = Cache::get($cacheKey);

            if ($cached !== null) {
                Log::info('Numista results from cache');

                return $cached;
            }

            Log::info("Searching Numista for: {$query}");

            $types = $this->searchTypes($query);

            if (empty($types)) {
                Log::info('Numista: no coin types found');

                return [];
            }

            $results = [];

            foreach (array_slice($types, 0, self::MAX_TYPES) as $type) {
                $details = $this->fetchTypeDetails($type['id']);

                if ($details === null) {
                    continue;
                }

                $price = $this->estimatePrice($details);

                if ($price === null) {
                    continue;
                }

                $results[] = [
                    'title' => $details['title'] ?? $type['title'] ?? $query,
                    'price_usd' => $price,
                    'currency' => 'USD',
                    'url' => 'https://en.numista.com/catalogue/pieces/'.$type['id'].'.html',
                ];
            }

            Cache::put($cacheKey, $results, now()->addHours(self::CACHE_TTL_HOURS));

            return $results;
        } catch (\Exception $e) {
            Log::error('Numista search error: '.$e->getMessage());

            return [];
        }
    }

    private function estimatePrice(array $details): ?float
    {
        $weight = (float) ($details['weight'] ?? 0);
        $compositionText = $details['composition']['text'] ?? '';

        if ($weight <= 0 || empty($compositionText)) {
            return null;
        }

        $text = strtolower($compositionText);

        // Extract fineness: Silver (.900) → 0.9, Gold (.585) → 0.585
        $fineness = 1.0;
        if (preg_match('/\(\.(\d+)\)/', $text, $m)) {
            $fineness = (float) ('0.'.$m[1]);
        } elseif (preg_match('/(\d+)%/', $text, $m)) {
            $fineness = (float) $m[1] / 100;
        }

        if (str_contains($text, 'silver')) {
            $melt = $weight * $fineness * self::SILVER_USD_PER_GRAM;

            return round($melt * self::SILVER_COLLECTOR_MULTIPLIER, 2);
        }

        if (str_contains($text, 'gold')) {
            $melt = $weight * $fineness * self::GOLD_USD_PER_GRAM;

            return round($melt * self::GOLD_COLLECTOR_MULTIPLIER, 2);
        }

        if (str_contains($text, 'platinum')) {
            $melt = $weight * $fineness * self::PLATINUM_USD_PER_GRAM;

            return round($melt * self::GOLD_COLLECTOR_MULTIPLIER, 2);
        }

        // Base metal coins (copper, nickel, brass, aluminum) — minimal collector value
        return null;
    }

    private function httpClient(): PendingRequest
    {
        return Http::timeout(15)
            ->withOptions(['curl' => [CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4]])
            ->withHeaders(['Numista-API-Key' => $this->apiKey]);
    }

    private function searchTypes(string $query): array
    {
        $response = $this->httpClient()
            ->get(self::BASE_URL.'/types', [
                'q' => $query,
                'category' => 'coin',
                'lang' => 'en',
                'count' => self::MAX_TYPES,
            ]);

        if (! $response->successful()) {
            Log::warning('Numista /types failed: '.$response->status());

            return [];
        }

        return $response->json('types', []);
    }

    private function fetchTypeDetails(int $typeId): ?array
    {
        $cacheKey = 'numista_type_'.$typeId;

        $cached = Cache::get($cacheKey);

        if ($cached !== null) {
            return $cached;
        }

        $response = $this->httpClient()
            ->get(self::BASE_URL."/types/{$typeId}");

        if (! $response->successful()) {
            return null;
        }

        $data = $response->json();
        Cache::put($cacheKey, $data, now()->addHours(self::CACHE_TTL_HOURS));

        return $data;
    }

}
