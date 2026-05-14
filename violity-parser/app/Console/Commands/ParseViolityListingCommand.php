<?php

namespace App\Console\Commands;

use App\Jobs\AnalyzeAuctionJob;
use App\Models\Auction;
use App\Services\Parsers\ViolityAuctionSaver;
use App\Services\Parsers\ViolityFetcher;
use App\Services\Parsers\ViolityListingParser;
use Illuminate\Console\Command;

class ParseViolityListingCommand extends Command
{
    protected $signature = 'violity:parse-listing
        {--pages=10 : Количество страниц для парсинга}
        {--limit= : Лимит карточек на странице (для тестов)}
        {--analyze : Сразу диспатчить AnalyzeAuctionJob для горячих лотов}
        {--analyze-window=240 : Окно в минутах для диспатча анализа (по умолчанию 4ч)}';

    protected $description = 'Парсит листинг "заканчивается сегодня" через FlareSolverr';

    public function handle(
        ViolityFetcher $fetcher,
        ViolityListingParser $parser,
        ViolityAuctionSaver $saver,
    ): int {
        $pages = (int) $this->option('pages');
        $limit = $this->option('limit') !== null ? (int) $this->option('limit') : null;
        $shouldAnalyze = (bool) $this->option('analyze');
        $analyzeWindowMin = (int) $this->option('analyze-window');

        $baseUrl = env('VIOLITY_LISTING_URL', 'https://violity.com/ua/auction/174-numizmatika');
        $filter = (int) env('VIOLITY_FILTER', 2);
        $sort = (int) env('VIOLITY_SORT', 51);

        $totals = ['seen' => 0, 'created' => 0, 'updated' => 0, 'active' => 0, 'ended' => 0];
        $analyzeDispatched = 0;

        for ($page = 1; $page <= $pages; $page++) {
            $url = $page === 1
                ? "{$baseUrl}?filter={$filter}&sort={$sort}"
                : "{$baseUrl}/page{$page}?filter={$filter}&sort={$sort}";

            $this->line("[page {$page}/{$pages}] {$url}");

            try {
                $html = $fetcher->get($url);
            } catch (\Throwable $e) {
                $this->error("page {$page} fetch failed: {$e->getMessage()}");
                continue;
            }

            $previews = $parser->parse($html);
            $stats = $saver->saveListing($previews, $limit);

            foreach ($stats as $k => $v) {
                $totals[$k] += $v;
            }

            $this->line(sprintf(
                '  parsed=%d, created=%d, updated=%d, active=%d, ended=%d',
                $stats['seen'],
                $stats['created'],
                $stats['updated'],
                $stats['active'],
                $stats['ended'],
            ));
        }

        if ($shouldAnalyze) {
            $analyzeDispatched = $this->dispatchAnalysis($analyzeWindowMin);
        }

        $this->info(sprintf(
            'DONE: seen=%d, created=%d, updated=%d, active=%d, ended=%d, dispatched=%d',
            $totals['seen'],
            $totals['created'],
            $totals['updated'],
            $totals['active'],
            $totals['ended'],
            $analyzeDispatched,
        ));

        return self::SUCCESS;
    }

    private function dispatchAnalysis(int $windowMinutes): int
    {
        $candidates = Auction::active()
            ->endingWithin($windowMinutes)
            ->whereDoesntHave('analyses', fn ($q) => $q->where('status', 'completed'))
            ->get();

        foreach ($candidates as $auction) {
            AnalyzeAuctionJob::dispatch($auction->id);
        }

        return $candidates->count();
    }
}
