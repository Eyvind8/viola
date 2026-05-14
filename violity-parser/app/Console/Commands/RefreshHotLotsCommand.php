<?php

namespace App\Console\Commands;

use App\Jobs\AnalyzeAuctionJob;
use App\Models\Auction;
use App\Services\Parsers\ViolityAuctionSaver;
use App\Services\Parsers\ViolityFetcher;
use App\Services\Parsers\ViolityLotParser;
use Illuminate\Console\Command;

class RefreshHotLotsCommand extends Command
{
    protected $signature = 'violity:refresh-hot
        {--window=60 : Окно в минутах до окончания (по умолчанию 1ч)}
        {--bid-jump-percent=10 : Порог роста ставки для re-analyze}
        {--limit=20 : Максимум лотов за вызов}';

    protected $description = 'Освіжає current_bid у лотів що скоро закінчуються; ставить на переаналіз при різкому стрибку';

    public function handle(
        ViolityFetcher $fetcher,
        ViolityLotParser $parser,
        ViolityAuctionSaver $saver,
    ): int {
        $windowMin = (int) $this->option('window');
        $jumpPercent = (float) $this->option('bid-jump-percent');
        $limit = (int) $this->option('limit');

        $hot = Auction::active()
            ->endingWithin($windowMin)
            ->orderBy('ends_at')
            ->limit($limit)
            ->get();

        $this->info("Hot lots in window: {$hot->count()} (window={$windowMin}min, limit={$limit})");

        $refreshed = 0;
        $reanalyzed = 0;

        foreach ($hot as $auction) {
            try {
                $html = $fetcher->get($auction->url);
            } catch (\Throwable $e) {
                $this->warn("  lot {$auction->lot_id}: fetch failed — {$e->getMessage()}");
                continue;
            }

            $oldBid = (int) $auction->current_bid;
            $details = $parser->parse($html, expectedLotId: $auction->lot_id);
            $saver->saveDetails($details);
            $auction->refresh();
            $refreshed++;

            $newBid = (int) $auction->current_bid;
            $analyzed = $auction->latestAnalysis;
            $analyzedAtBid = $analyzed?->analyzed_at_bid ?? $oldBid;

            $shouldReanalyze = false;
            if ($analyzedAtBid > 0) {
                $growthPct = (($newBid - $analyzedAtBid) / $analyzedAtBid) * 100.0;
                if ($growthPct >= $jumpPercent) {
                    $shouldReanalyze = true;
                }
            } elseif ($analyzed === null) {
                $shouldReanalyze = true;
            }

            $this->line(sprintf(
                '  lot %d: bid %d → %d (growth %s%%) %s',
                $auction->lot_id,
                $oldBid,
                $newBid,
                $analyzedAtBid > 0 ? number_format((($newBid - $analyzedAtBid) / $analyzedAtBid) * 100, 1) : 'n/a',
                $shouldReanalyze ? 'RE-ANALYZE' : 'ok',
            ));

            if ($shouldReanalyze) {
                AnalyzeAuctionJob::dispatch($auction->id);
                $reanalyzed++;
            }
        }

        $this->info("DONE: refreshed={$refreshed}, re-analyze dispatched={$reanalyzed}");

        return self::SUCCESS;
    }
}
