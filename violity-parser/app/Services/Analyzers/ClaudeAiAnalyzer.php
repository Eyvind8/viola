<?php

namespace App\Services\Analyzers;

use App\Contracts\CoinAnalyzerInterface;
use App\Models\Auction;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ClaudeAiAnalyzer implements CoinAnalyzerInterface
{
    private const API_URL = 'https://api.anthropic.com/v1/messages';

    public function __construct(
        private readonly string $apiKey,
        private readonly string $model,
        private readonly AiAnalyzerPromptBuilder $prompts,
    ) {}

    public function analyze(Auction $auction): array
    {
        if ($this->apiKey === '') {
            return $this->defaultAnalysis(['empty api key']);
        }

        try {
            $prompt = $this->prompts->build($auction);

            $response = Http::timeout(60)
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'x-api-key' => $this->apiKey,
                    'anthropic-version' => '2023-06-01',
                ])
                ->post(self::API_URL, [
                    'model' => $this->model,
                    'max_tokens' => 1024,
                    'messages' => [
                        ['role' => 'user', 'content' => $prompt],
                    ],
                ]);

            if (!$response->successful()) {
                Log::error('Claude API error', [
                    'status' => $response->status(),
                    'body' => substr($response->body(), 0, 500),
                    'auction_id' => $auction->id,
                ]);

                return $this->defaultAnalysis(['http ' . $response->status()]);
            }

            $content = $response->json('content.0.text') ?? '';

            return $this->parseResponse($content) + ['provider' => 'claude'];
        } catch (\Throwable $e) {
            Log::error('Claude analyze error: ' . $e->getMessage(), [
                'auction_id' => $auction->id,
            ]);

            return $this->defaultAnalysis([$e->getMessage()]);
        }
    }

    private function parseResponse(string $response): array
    {
        $clean = trim(str_replace(['```json', '```', '`'], '', $response));
        $parsed = json_decode($clean, true);

        if (!is_array($parsed)) {
            Log::warning('Claude: failed to parse JSON', [
                'first_300' => substr($clean, 0, 300),
            ]);

            return $this->defaultAnalysis(['json parse failed']);
        }

        return $parsed;
    }

    private function defaultAnalysis(array $warnings = []): array
    {
        return [
            'coin_type' => 'Unknown',
            'year' => 'Unknown',
            'country' => 'Unknown',
            'rarity' => 3,
            'authenticity_risk' => 'MEDIUM',
            'description_quality' => 'LOW',
            'estimated_market_price_uah' => 0,
            'estimated_western_price_usd' => 0,
            'search_query_ebay' => '',
            'recommendations' => [],
            'warnings' => array_merge(['AI analysis failed'], $warnings),
            'provider' => 'claude',
        ];
    }
}
