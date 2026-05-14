<?php
require __DIR__ . '/../../vendor/autoload.php';

$app = require_once __DIR__ . '/../../bootstrap/app.php';
$kernel = $app->make(\Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Models\Auction;
use App\Models\Seller;
use App\Services\Parsers\ViolityAuctionSaver;
use App\Services\Parsers\ViolityFetcher;
use App\Services\Parsers\ViolityListingParser;

echo "=== TEST 2: end-to-end (FlareSolverr → parse → save) ===\n";
echo "Лимит на сохранение: 3 лота\n\n";

$url = env('VIOLITY_LISTING_URL', 'https://violity.com/ua/auction/174-numizmatika')
    . '?filter=' . env('VIOLITY_FILTER', 2)
    . '&sort=' . env('VIOLITY_SORT', 51);

echo "URL: $url\n\n";

$t0 = microtime(true);

$fetcher = app(ViolityFetcher::class);
$html = $fetcher->get($url);
$tFetch = microtime(true) - $t0;
echo sprintf("[%.2fs] fetched HTML, size = %d bytes\n", $tFetch, strlen($html));

$parser = new ViolityListingParser();
$previews = $parser->parse($html);
$tParse = microtime(true) - $t0 - $tFetch;
echo sprintf("[%.2fs] parsed %d cards\n", $tParse, count($previews));

$saver = new ViolityAuctionSaver();
$stats = $saver->saveListing($previews, limit: 3);
echo sprintf("[%.2fs] saver stats: %s\n", microtime(true) - $t0 - $tFetch - $tParse, json_encode($stats));

echo "\n--- сохранённые лоты в БД ---\n";
foreach (Auction::orderBy('ends_at')->limit(5)->get() as $a) {
    echo "id={$a->id} lot_id={$a->lot_id} bid={$a->current_bid} bids={$a->bids_count} ends={$a->ends_at->format('Y-m-d H:i:s')} seller={$a->seller_nick}({$a->seller_id})\n";
    echo "  title={$a->title}\n";
}

echo "\n--- продавцы ---\n";
foreach (Seller::orderBy('id')->limit(5)->get() as $s) {
    echo "seller_id={$s->seller_id} nick={$s->nick} lots_seen={$s->lots_seen_count}\n";
}

echo "\nE2E OK\n";
