<?php
require __DIR__ . '/../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Contracts\ExchangeRateInterface;
use App\Models\Auction;
use App\Services\Analyzers\AuctionScorer;
use App\Services\PriceComparison\AuctionVerdictEngine;
use App\Services\PriceComparison\NumistaFetcher;

echo "=== TEST: AuctionScorer + AuctionVerdictEngine ===\n\n";

$auction = Auction::orderByDesc('current_bid')->first();
if ($auction === null) {
    echo "Нет лотов в БД\n";
    exit(1);
}

echo "Лот: id={$auction->id} lot_id={$auction->lot_id}\n";
echo "title: {$auction->title}\n";
echo "bid={$auction->current_bid} bids={$auction->bids_count} watchers={$auction->watchers_count}\n";
echo "metal_caption={$auction->metal_caption} material={$auction->e_material}\n";
echo "seller={$auction->seller_nick} rating=" . ($auction->seller?->rating ?? 'null') . "\n\n";

echo "--- 1. AuctionScorer ---\n";
$scorer = new AuctionScorer();
$br = $scorer->scoreDetailed($auction);
echo "total = {$br['total']}\n";
echo "early_exit = " . ($br['early_exit'] ?? 'none') . "\n";
echo "components: " . json_encode($br['components']) . "\n";
foreach ($br['matched_keywords'] as $cat => $words) {
    if ($words !== []) {
        echo "matched.$cat: " . implode(', ', $words) . "\n";
    }
}
echo "\n";

echo "--- 2. AuctionVerdictEngine (с Numista) ---\n";
$engine = new AuctionVerdictEngine(
    scorer: $scorer,
    numista: app(NumistaFetcher::class),
    exchange: app(ExchangeRateInterface::class),
);
$t0 = microtime(true);
$result = $engine->evaluate($auction);
echo sprintf("[%.2fs] ", microtime(true) - $t0);
echo "verdict = " . $result['verdict']->value . "\n";
echo "base_score = {$result['base_score']}\n";
echo "market_price_uah = " . ($result['market_price_uah'] ?? 'null') . "\n";
echo "margin_percent = " . ($result['margin_percent'] ?? 'null') . "\n";
echo "profit_uah = " . ($result['profit_uah'] ?? 'null') . "\n";
echo "risk_score = {$result['risk_score']}\n";
echo "price_comparison: " . json_encode($result['price_comparison'], JSON_UNESCAPED_UNICODE) . "\n";

echo "\n--- 3. Тест второго лота (для разнообразия) ---\n";
$second = Auction::where('id', '!=', $auction->id)->orderBy('bids_count', 'desc')->first();
if ($second) {
    echo "Лот: lot_id={$second->lot_id} title={$second->title}\n";
    echo "bid={$second->current_bid} bids={$second->bids_count}\n";
    $br2 = $scorer->scoreDetailed($second);
    echo "scorer total = {$br2['total']}, early_exit = " . ($br2['early_exit'] ?? 'none') . "\n";
}

echo "\nOK\n";
