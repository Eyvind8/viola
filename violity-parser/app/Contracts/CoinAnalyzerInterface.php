<?php

namespace App\Contracts;

use App\Models\Auction;

interface CoinAnalyzerInterface
{
    /**
     * Анализирует лот через AI, возвращает массив:
     * [
     *   'coin_type' => string,
     *   'year' => int|string,
     *   'country' => string,
     *   'rarity' => int (1-10),
     *   'authenticity_risk' => 'LOW'|'MEDIUM'|'HIGH',
     *   'description_quality' => 'LOW'|'MEDIUM'|'HIGH',
     *   'estimated_market_price_uah' => int|float,   // primary для расчёта margin
     *   'estimated_western_price_usd' => int|float,  // international для сверки
     *   'search_query_ebay' => string,
     *   'recommendations' => string[],
     *   'warnings' => string[],
     *   'provider' => string  (claude|gemini|null)
     * ]
     */
    public function analyze(Auction $auction): array;
}
