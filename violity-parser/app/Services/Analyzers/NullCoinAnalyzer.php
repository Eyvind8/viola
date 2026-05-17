<?php

namespace App\Services\Analyzers;

use App\Contracts\CoinAnalyzerInterface;
use App\Models\Auction;

/**
 * Заглушка — возвращает нейтральные данные. Активируется через AI_PROVIDER=null.
 * Useful для CI и для отладки без денежных запросов.
 */
class NullCoinAnalyzer implements CoinAnalyzerInterface
{
    public function analyze(Auction $auction): array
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
            'warnings' => ['AI analyzer disabled (AI_PROVIDER=null)'],
            'provider' => 'null',
        ];
    }
}
