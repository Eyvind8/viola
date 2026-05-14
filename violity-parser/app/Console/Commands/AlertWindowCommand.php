<?php

namespace App\Console\Commands;

use App\Contracts\AlertNotifierInterface;
use App\Enums\Verdict;
use App\Models\Auction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AlertWindowCommand extends Command
{
    protected $signature = 'violity:alert-window
        {--window=60 : Окно в минутах до окончания}';

    protected $description = 'Шлёт Telegram-алерты для GOLD/GOOD лотов в окне до конца';

    public function handle(AlertNotifierInterface $notifier): int
    {
        $windowMin = (int) $this->option('window');

        $auctions = Auction::query()
            ->active()
            ->endingWithin($windowMin)
            ->notAlerted()
            ->whereHas('latestAnalysis', fn ($q) => $q
                ->where('status', 'completed')
                ->whereIn('verdict', [Verdict::Platinum->value, Verdict::Good->value]),
            )
            ->with('latestAnalysis', 'seller')
            ->orderBy('ends_at')
            ->get();

        $this->info("Candidates for alert: {$auctions->count()} (window={$windowMin}min)");

        $sent = 0;
        $failed = 0;

        foreach ($auctions as $auction) {
            $analysis = $auction->latestAnalysis;
            if ($analysis === null) {
                continue;
            }

            $ok = $notifier->notify($auction, $analysis);

            if ($ok) {
                DB::transaction(function () use ($auction) {
                    $auction->alert_sent = true;
                    $auction->save();
                });
                $sent++;
                $this->line("  sent: lot {$auction->lot_id} verdict=" . ($analysis->verdict instanceof Verdict ? $analysis->verdict->value : $analysis->verdict));
            } else {
                $failed++;
                $this->warn("  failed: lot {$auction->lot_id}");
            }
        }

        $this->info("DONE: sent={$sent}, failed={$failed}");

        return self::SUCCESS;
    }
}
