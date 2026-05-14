<?php
require __DIR__ . '/../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Contracts\ExchangeRateInterface;
use App\Models\Auction;
use App\Services\Analyzers\AuctionScorer;
use App\Services\PriceComparison\AuctionVerdictEngine;
use App\Services\PriceComparison\NumistaFetcher;

echo "=== TEST: verdict logic с mock Numista (без API ключа) ===\n\n";

// Mock NumistaFetcher с фиксированным результатом — чтобы протестировать verdict-формулу
$mock = new class('mock-key') extends NumistaFetcher {
    public array $fakePrices = [];
    public function search(string $query, ?int $analysisId = null): array { return $this->fakePrices; }
};

$scorer = new AuctionScorer();
$engine = new AuctionVerdictEngine(
    scorer: $scorer,
    numista: $mock,
    exchange: app(ExchangeRateInterface::class),
);

$auction = Auction::orderByDesc('current_bid')->first();
echo "Лот: {$auction->title} (bid={$auction->current_bid} UAH, bids={$auction->bids_count})\n\n";

$scenarios = [
    'РЫНОК выше: $5000 USD (~207500 UAH) — выгодная находка' => 5000.0,
    'РЫНОК ближе: $3500 USD (~145250 UAH) — около цены'      => 3500.0,
    'РЫНОК ниже:  $2000 USD (~83000 UAH) — переплата'        => 2000.0,
    'РЫНОК сильно ниже: $500 USD — скам/мусор'                => 500.0,
];

foreach ($scenarios as $label => $usdPrice) {
    $mock->fakePrices = [
        ['title' => 'Russia 10 Roubles 1904', 'price_usd' => $usdPrice, 'currency' => 'USD', 'url' => 'mock'],
    ];

    $result = $engine->evaluate($auction);
    $marginStr = $result['margin_percent'] !== null
        ? sprintf('%+.1f%%', $result['margin_percent'])
        : '-';
    $profitStr = $result['profit_uah'] !== null
        ? sprintf('%+.0f UAH', $result['profit_uah'])
        : '-';

    echo "[$label]\n";
    echo "  market = " . number_format($result['market_price_uah'], 2) . " UAH\n";
    echo "  margin = $marginStr | profit = $profitStr | risk = {$result['risk_score']}\n";
    echo "  verdict = " . $result['verdict']->value . "\n\n";
}

echo "OK\n";
