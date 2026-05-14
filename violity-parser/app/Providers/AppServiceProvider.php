<?php

namespace App\Providers;

use App\Contracts\AlertNotifierInterface;
use App\Contracts\ExchangeRateInterface;
use App\Services\Exchange\FixedExchangeRate;
use App\Services\Notifications\TelegramNotifier;
use App\Services\Analyzers\AuctionScorer;
use App\Services\Parsers\ViolityFetcher;
use App\Services\PriceComparison\AuctionVerdictEngine;
use App\Services\PriceComparison\NumistaFetcher;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ExchangeRateInterface::class, FixedExchangeRate::class);

        $this->app->bind(AlertNotifierInterface::class, fn () => new TelegramNotifier(
            botToken: config('services.telegram.bot_token'),
            chatId: config('services.telegram.chat_id'),
        ));

        $this->app->singleton(NumistaFetcher::class, fn () => new NumistaFetcher(
            apiKey: config('services.numista.api_key'),
        ));

        $this->app->singleton(ViolityFetcher::class, fn () => new ViolityFetcher(
            flaresolverrUrl: env('FLARESOLVERR_URL', 'http://host.docker.internal:8191/v1'),
            timeoutMs: (int) env('FLARESOLVERR_TIMEOUT', 60000),
        ));

        $this->app->singleton(AuctionScorer::class);

        $this->app->bind(AuctionVerdictEngine::class, fn ($app) => new AuctionVerdictEngine(
            scorer: $app->make(AuctionScorer::class),
            numista: $app->make(NumistaFetcher::class),
            exchange: $app->make(\App\Contracts\ExchangeRateInterface::class),
        ));
    }

    public function boot(): void
    {
        //
    }
}
