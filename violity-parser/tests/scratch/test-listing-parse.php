<?php
require __DIR__ . '/../../vendor/autoload.php';

$app = require_once __DIR__ . '/../../bootstrap/app.php';
$kernel = $app->make(\Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Services\Parsers\ViolityListingParser;

echo "=== TEST 1: unit-парсинг сохранённой фикстуры ===\n";

$html = file_get_contents(__DIR__ . '/../fixtures/listing-today.html');
$parser = new ViolityListingParser();
$previews = $parser->parse($html);

echo 'распарсено карточек: ' . count($previews) . "\n\n";

echo "--- первые 3 ---\n";
foreach (array_slice($previews, 0, 3) as $p) {
    echo "lot_id={$p->lotId} bid={$p->currentBid} bids={$p->bidsCount} watchers={$p->watchersCount} seller={$p->sellerNick}({$p->sellerId})\n";
    echo "  ends={$p->endsAt->format('Y-m-d H:i:s')} no_counters=" . ($p->isNoCounters ? '1' : '0') . " new=" . ($p->isNew ? '1' : '0') . "\n";
    echo "  title={$p->title}\n";
    echo "  url={$p->url}\n";
    echo "  slug={$p->slug}\n\n";
}

echo "--- классификация ---\n";
$ncCount = count(array_filter($previews, fn($p) => $p->isNoCounters));
$bnCount = count(array_filter($previews, fn($p) => $p->isBuyNow));
$newCount = count(array_filter($previews, fn($p) => $p->isNew));
echo "no_counters: $ncCount, buy_now: $bnCount, mark_new: $newCount\n";

echo "\n--- ends_at sanity (формат) ---\n";
$withTodayEnding = 0;
$earliest = $latest = null;
foreach ($previews as $p) {
    if ($earliest === null || $p->endsAt < $earliest) $earliest = $p->endsAt;
    if ($latest === null || $p->endsAt > $latest) $latest = $p->endsAt;
}
echo 'earliest ends_at: ' . ($earliest ? $earliest->format('Y-m-d H:i:s') : 'none') . "\n";
echo 'latest   ends_at: ' . ($latest ? $latest->format('Y-m-d H:i:s') : 'none') . "\n";

echo "\nUNIT OK\n";
