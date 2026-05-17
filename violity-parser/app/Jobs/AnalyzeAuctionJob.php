<?php

namespace App\Jobs;

use App\Enums\Verdict;
use App\Models\Auction;
use App\Models\AuctionAnalysis;
use App\Services\Parsers\ViolityAuctionSaver;
use App\Services\Parsers\ViolityFetcher;
use App\Services\Parsers\ViolityLotParser;
use App\Services\PriceComparison\AuctionVerdictEngine;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class AnalyzeAuctionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;
    public array $backoff = [60, 300];
    public int $timeout = 120;

    public function __construct(
        public readonly int $auctionId,
    ) {}

    public function handle(
        ViolityFetcher $fetcher,
        ViolityLotParser $lotParser,
        ViolityAuctionSaver $saver,
        AuctionVerdictEngine $engine,
    ): void {
        $auction = Auction::find($this->auctionId);
        if ($auction === null) {
            Log::warning("AnalyzeAuctionJob: auction {$this->auctionId} not found");
            return;
        }

        if ($auction->status === Auction::STATUS_ENDED) {
            Log::info("AnalyzeAuctionJob: auction {$auction->id} already ended, skipping");
            return;
        }

        // 1. Fetch lot page (если ещё нет деталей или они старше 30 минут)
        $needsFetch = $auction->last_lot_fetch_at === null
            || $auction->last_lot_fetch_at->lt(now()->subMinutes(30))
            || empty($auction->e_description);

        if ($needsFetch) {
            try {
                $html = $fetcher->get($auction->url);
                $details = $lotParser->parse($html, expectedLotId: $auction->lot_id);
                $saver->saveDetails($details);
                $auction->refresh();
            } catch (\Throwable $e) {
                Log::error("AnalyzeAuctionJob: fetch/parse failed for {$auction->lot_id}", [
                    'error' => $e->getMessage(),
                ]);

                $this->markAnalysisFailed($auction, $e->getMessage());
                throw $e;
            }
        }

        // 2. Создаём/обновляем запись AuctionAnalysis (status=analyzing)
        $analysis = $this->getOrCreateAnalysis($auction);
        $analysis->fill([
            'status' => AuctionAnalysis::STATUS_ANALYZING,
            'analyzed_at_bid' => $auction->current_bid,
        ])->save();

        // 3. Оценка
        try {
            $result = $engine->evaluate($auction);
        } catch (\Throwable $e) {
            Log::error("AnalyzeAuctionJob: engine error", [
                'auction_id' => $auction->id,
                'error' => $e->getMessage(),
            ]);

            $analysis->fill([
                'status' => AuctionAnalysis::STATUS_FAILED,
                'verdict' => Verdict::Error,
            ])->save();
            throw $e;
        }

        // 4. Сохраняем результат
        $analysis->fill([
            'base_score' => $result['base_score'],
            'score_breakdown' => $result['score_breakdown'],
            'ai_analysis' => $result['ai_analysis'] ?? null,
            'price_comparison' => $result['price_comparison'],
            'market_price_uah' => $result['market_price_uah'],
            'margin_percent' => $result['margin_percent'],
            'profit_uah' => $result['profit_uah'],
            'risk_score' => $result['risk_score'],
            'verdict' => $result['verdict'],
            'status' => AuctionAnalysis::STATUS_COMPLETED,
            'analyzed_at' => now(),
        ]);
        $analysis->increment('re_analyzed_count');
        $analysis->save();

        // 5. Статистика продавца
        if ($auction->seller !== null) {
            $auction->seller->increment('analyzed_count');
            $auction->seller->incrementVerdict($result['verdict']);

            // running average base score
            $current = (float) ($auction->seller->avg_base_score ?? 0);
            $count = (int) $auction->seller->analyzed_count;
            $auction->seller->avg_base_score = (($current * ($count - 1)) + $result['base_score']) / $count;
            $auction->seller->save();
        }

        Log::info("AnalyzeAuctionJob completed", [
            'auction_id' => $auction->id,
            'lot_id' => $auction->lot_id,
            'verdict' => $result['verdict']->value,
            'margin' => $result['margin_percent'],
            'base_score' => $result['base_score'],
        ]);
    }

    private function getOrCreateAnalysis(Auction $auction): AuctionAnalysis
    {
        return AuctionAnalysis::firstOrCreate(
            ['auction_id' => $auction->id],
            ['status' => AuctionAnalysis::STATUS_PENDING],
        );
    }

    private function markAnalysisFailed(Auction $auction, string $reason): void
    {
        $analysis = $this->getOrCreateAnalysis($auction);
        $analysis->fill([
            'status' => AuctionAnalysis::STATUS_FAILED,
            'verdict' => Verdict::Error,
            'price_comparison' => ['error' => $reason],
        ])->save();
    }
}
