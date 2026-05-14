<?php

use App\Models\Auction;
use App\Models\AuctionAnalysis;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

// ── парсинг листинга ──
Schedule::command('violity:parse-listing --pages=10 --analyze')
    ->everyThirtyMinutes()
    ->withoutOverlapping()
    ->onFailure(fn () => \Log::error('violity:parse-listing failed'));

// ── рефреш горячих лотов (< 1ч до конца) ──
Schedule::command('violity:refresh-hot --window=60')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// ── окно для алертов ──
Schedule::command('violity:alert-window --window=60')
    ->everyTwoMinutes()
    ->withoutOverlapping();

// ── ежедневная очистка ──
Schedule::call(function () {
    $deletedAuctions = Auction::where('ends_at', '<', now()->subDays(14))->delete();
    \Log::info("Cleanup: deleted {$deletedAuctions} old auctions (14d+)");
})->daily();

Schedule::call(function () {
    $deletedFailed = DB::table('failed_jobs')->where('failed_at', '<', now()->subDays(7))->delete();
    \Log::info("Cleanup: deleted {$deletedFailed} failed jobs (7d+)");
})->daily();
