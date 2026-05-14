<?php

namespace App\Services\Notifications;

use App\Contracts\AlertNotifierInterface;
use App\Enums\Verdict;
use App\Models\Auction;
use App\Models\AuctionAnalysis;
use App\Models\TelegramAlert;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramNotifier implements AlertNotifierInterface
{
    private const API_URL = 'https://api.telegram.org/bot';

    public function __construct(
        private readonly ?string $botToken,
        private readonly ?string $chatId,
    ) {}

    public function notify(Auction $auction, AuctionAnalysis $analysis): bool
    {
        if (empty($this->botToken) || empty($this->chatId)) {
            Log::warning('Telegram not configured — alert skipped', ['auction_id' => $auction->id]);

            return false;
        }

        $message = $this->formatMessage($auction, $analysis);

        try {
            $response = Http::timeout(15)->post(self::API_URL . $this->botToken . '/sendMessage', [
                'chat_id' => $this->chatId,
                'text' => $message,
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => false,
            ]);

            if (!$response->successful()) {
                Log::error('Telegram send failed', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return false;
            }

            Log::info("Telegram alert sent for auction {$auction->id} ({$auction->lot_id})");

            TelegramAlert::create([
                'auction_id' => $auction->id,
                'analysis_id' => $analysis->id,
                'verdict' => $analysis->verdict instanceof Verdict
                    ? $analysis->verdict->value
                    : $analysis->verdict,
                'message' => $message,
                'sent_at' => now(),
            ]);

            return true;
        } catch (\Exception $e) {
            Log::error('Telegram notification error: ' . $e->getMessage(), [
                'auction_id' => $auction->id,
            ]);

            return false;
        }
    }

    public function sendTestMessage(): bool
    {
        if (empty($this->botToken) || empty($this->chatId)) {
            return false;
        }

        try {
            $response = Http::timeout(10)->post(self::API_URL . $this->botToken . '/sendMessage', [
                'chat_id' => $this->chatId,
                'text' => "Violity Parser — тест.\nБот настроен корректно.",
            ]);

            return $response->successful();
        } catch (\Exception) {
            return false;
        }
    }

    private function formatMessage(Auction $auction, AuctionAnalysis $analysis): string
    {
        $verdictValue = $analysis->verdict instanceof Verdict
            ? $analysis->verdict->value
            : (string) $analysis->verdict;

        $emoji = match ($verdictValue) {
            Verdict::Platinum->value => "\xF0\x9F\x92\x8E",
            Verdict::Good->value => "\xE2\x9C\x85",
            default => "\xE2\x84\xB9\xEF\xB8\x8F",
        };

        $title = $this->escape($auction->title ?? 'Лот');
        $material = $auction->metal_caption ?? $auction->e_material ?? '';
        $materialLine = $material !== '' ? "\n<b>Метал:</b> {$this->escape($material)}" : '';

        $endsAt = $auction->ends_at?->format('d.m.Y H:i') ?? '—';
        $minutesLeft = $auction->ends_at !== null
            ? max(0, (int) round(now()->diffInMinutes($auction->ends_at, false)))
            : 0;

        $market = $analysis->market_price_uah !== null
            ? number_format((float) $analysis->market_price_uah, 0, '.', ' ')
            : '—';
        $margin = $analysis->margin_percent !== null
            ? sprintf('%+.1f%%', (float) $analysis->margin_percent)
            : '—';
        $profit = $analysis->profit_uah !== null
            ? number_format((float) $analysis->profit_uah, 0, '.', ' ')
            : '—';

        $bid = number_format((int) $auction->current_bid, 0, '.', ' ');
        $url = $this->sanitizeUrl($auction->url);
        $seller = $auction->seller_nick !== null
            ? "\n<b>Продавець:</b> {$this->escape($auction->seller_nick)}"
            . ($auction->seller?->rating !== null ? " ({$auction->seller->rating})" : '')
            : '';

        return <<<MSG
{$emoji} <b>{$verdictValue}: маржа {$margin}</b>

<b>Лот:</b> {$title}{$materialLine}
<b>Ставка:</b> {$bid} грн (ставок: {$auction->bids_count}){$seller}
<b>Ринок:</b> ~{$market} грн
<b>Прибуток:</b> {$profit} грн
<b>Ризик:</b> {$analysis->risk_score}/100
<b>До кінця:</b> {$minutesLeft} хв ({$endsAt})

<a href="{$url}">Відкрити на Violity</a>
MSG;
    }

    private function sanitizeUrl(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST) ?? '';

        return str_ends_with($host, 'violity.com') ? $url : 'https://violity.com';
    }

    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
