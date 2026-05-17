<?php

namespace App\Services\Analyzers;

use App\Contracts\CoinAnalyzerInterface;
use App\Models\Auction;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GeminiAiAnalyzer implements CoinAnalyzerInterface
{
    private const BASE_URL = 'https://generativelanguage.googleapis.com/v1beta/models';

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
            $url = self::BASE_URL . "/{$this->model}:generateContent?key={$this->apiKey}";

            $response = Http::timeout(120)
                ->withOptions(['curl' => [CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4]])
                ->post($url, [
                    'contents' => [
                        ['parts' => [['text' => $this->prompts->build($auction)]]],
                    ],
                    'generationConfig' => [
                        'response_mime_type' => 'application/json',
                        'temperature' => 0.1,
                        'maxOutputTokens' => 1024,
                    ],
                ]);

            if (!$response->successful()) {
                Log::error('Gemini API error: ' . substr($response->body(), 0, 500), [
                    'status' => $response->status(),
                    'auction_id' => $auction->id,
                ]);

                return $this->defaultAnalysis(['http ' . $response->status()]);
            }

            $text = $response->json('candidates.0.content.parts.0.text') ?? '';

            return $this->parseJsonResponse($text) + ['provider' => 'gemini'];
        } catch (\Throwable $e) {
            Log::error('Gemini analyze error: ' . $e->getMessage(), [
                'auction_id' => $auction->id,
            ]);

            return $this->defaultAnalysis([$e->getMessage()]);
        }
    }

    private function parseJsonResponse(string $response): array
    {
        $trimmed = trim($response);
        $cleaned = trim(preg_replace('/^```(?:json)?\s*|\s*```$/m', '', $trimmed));

        $parsed = json_decode($cleaned, true);
        if (is_array($parsed)) {
            return $parsed;
        }

        Log::warning('Gemini: JSON parse failed, trying minification', [
            'error' => json_last_error_msg(),
            'first_300' => substr($cleaned, 0, 300),
        ]);

        $minified = $this->minifyJsonPreservingUtf8($cleaned);
        $parsed = json_decode($minified, true);
        if (is_array($parsed)) {
            return $parsed;
        }

        return $this->defaultAnalysis(['json parse failed: ' . json_last_error_msg()]);
    }

    private function minifyJsonPreservingUtf8(string $json): string
    {
        $minified = '';
        $inString = false;
        $escaped = false;
        $utf8Buffer = '';
        $len = strlen($json);

        for ($i = 0; $i < $len; $i++) {
            $char = $json[$i];
            $byte = ord($char);

            if ($byte >= 0x80) {
                $utf8Buffer .= $char;
                continue;
            }

            if ($utf8Buffer !== '') {
                $minified .= $utf8Buffer;
                $utf8Buffer = '';
            }

            if ($escaped) {
                $minified .= $char;
                $escaped = false;
                continue;
            }

            if ($char === '\\') {
                $minified .= $char;
                $escaped = true;
                continue;
            }

            if ($char === '"') {
                $inString = !$inString;
                $minified .= $char;
                continue;
            }

            if ($inString) {
                $minified .= $char;
            } elseif (!in_array($char, [' ', "\n", "\r", "\t"], true)) {
                $minified .= $char;
            }
        }

        return $minified . $utf8Buffer;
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
            'provider' => 'gemini',
        ];
    }
}
