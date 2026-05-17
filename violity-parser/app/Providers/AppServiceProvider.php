<?php

namespace App\Providers;

use App\Contracts\AlertNotifierInterface;
use App\Contracts\CoinAnalyzerInterface;
use App\Contracts\ExchangeRateInterface;
use App\Services\Analyzers\AiAnalyzerPromptBuilder;
use App\Services\Analyzers\AuctionScorer;
use App\Services\Analyzers\ClaudeAiAnalyzer;
use App\Services\Analyzers\GeminiAiAnalyzer;
use App\Services\Analyzers\NullCoinAnalyzer;
use App\Services\Exchange\FixedExchangeRate;
use App\Services\Notifications\TelegramNotifier;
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
        $this->app->singleton(AiAnalyzerPromptBuilder::class);

        $this->app->bind(CoinAnalyzerInterface::class, fn ($app) => match (config('services.ai.provider')) {
            'claude' => new ClaudeAiAnalyzer(
                apiKey: config('services.anthropic.api_key') ?? '',
                model: config('services.anthropic.model') ?? 'claude-haiku-4-5',
                prompts: $app->make(AiAnalyzerPromptBuilder::class),
            ),
            'gemini' => new GeminiAiAnalyzer(
                apiKey: config('services.gemini.api_key') ?? '',
                model: config('services.gemini.model') ?? 'gemini-flash-latest',
                prompts: $app->make(AiAnalyzerPromptBuilder::class),
            ),
            default => new NullCoinAnalyzer,
        });

        $this->app->bind(AuctionVerdictEngine::class, fn ($app) => new AuctionVerdictEngine(
            scorer: $app->make(AuctionScorer::class),
            ai: $app->make(CoinAnalyzerInterface::class),
            numista: $app->make(NumistaFetcher::class),
            exchange: $app->make(ExchangeRateInterface::class),
        ));
    }

    public function boot(): void
    {
        //
    }
}
