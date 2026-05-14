<?php
require __DIR__ . '/../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Auction;
use App\Models\Seller;
use App\Services\Parsers\ViolityAuctionSaver;
use App\Services\Parsers\ViolityFetcher;
use App\Services\Parsers\ViolityLotParser;

echo "=== TEST: end-to-end парсинг страницы лота ===\n\n";

// Берём лот с наибольшей активностью из БД
$auction = Auction::orderByDesc('current_bid')->first();
if ($auction === null) {
    echo "Нет лотов в БД — сначала запусти test-listing-e2e.php\n";
    exit(1);
}

echo "Целевой лот: id={$auction->id} lot_id={$auction->lot_id}\n";
echo "URL: {$auction->url}\n";
echo "До:  bid={$auction->current_bid} bids={$auction->bids_count} watchers={$auction->watchers_count} status={$auction->status}\n";
echo "     material=" . ($auction->e_material ?? 'null') . " location=" . ($auction->e_location ?? 'null') . "\n\n";

$t0 = microtime(true);
$fetcher = app(ViolityFetcher::class);
$html = $fetcher->get($auction->url);
$tFetch = microtime(true) - $t0;
echo sprintf("[%.2fs] fetched %d bytes\n", $tFetch, strlen($html));

$parser = new ViolityLotParser();
$details = $parser->parse($html, expectedLotId: $auction->lot_id);
$tParse = microtime(true) - $t0 - $tFetch;
echo sprintf("[%.2fs] parsed: bid={$details->currentBid} bids={$details->bidsCount} seller={$details->sellerNick}({$details->sellerRating}) material={$details->material}\n\n", $tParse);

$saver = new ViolityAuctionSaver();
$updated = $saver->saveDetails($details);

if ($updated === null) {
    echo "ERROR: saveDetails returned null\n";
    exit(1);
}

$updated->refresh();
echo "--- ПОСЛЕ saveDetails ---\n";
echo "bid={$updated->current_bid} bids={$updated->bids_count} watchers={$updated->watchers_count} bid_step={$updated->bid_step}\n";
echo "material={$updated->e_material}\n";
echo "condition={$updated->e_condition}\n";
echo "location={$updated->e_location}\n";
echo "metal_caption={$updated->metal_caption}\n";
echo "photo_count={$updated->photo_count}\n";
echo "image_url={$updated->image_url}\n";
echo "last_lot_fetch_at={$updated->last_lot_fetch_at}\n";
echo "description (first 150): " . mb_substr($updated->e_description ?? '', 0, 150) . "\n";

$seller = Seller::where('seller_id', $details->sellerId)->first();
if ($seller) {
    echo "\nseller updated: id={$seller->seller_id} nick={$seller->nick} rating={$seller->rating}\n";
}

echo "\nraw_data keys: " . implode(',', array_keys($updated->raw_data ?? [])) . "\n";
echo "first 3 photos in raw_data:\n";
foreach (array_slice($updated->raw_data['photos'] ?? [], 0, 3) as $p) {
    echo "  $p\n";
}

echo "\nE2E OK\n";
