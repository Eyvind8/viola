<?php

namespace App\Console\Commands;

use App\Services\Notifications\TelegramNotifier;
use Illuminate\Console\Command;

class SetupTelegramCommand extends Command
{
    protected $signature = 'violity:setup-telegram';
    protected $description = 'Setup Telegram bot for violity auction alerts';

    public function handle(): int
    {
        $this->info('=== Telegram Bot Setup ===');
        $this->newLine();
        $this->info('Steps to create your Telegram bot:');
        $this->line('1. Open Telegram and search for @BotFather');
        $this->line('2. Send /newbot');
        $this->line('3. Choose a name (e.g., "Violity Auction Alerts")');
        $this->line('4. Choose a username (e.g., "violity_alerts_bot")');
        $this->line('5. Copy the token BotFather gives you');
        $this->newLine();

        $token = $this->ask('Enter your bot token');

        if (!$token) {
            $this->error('Token is required');
            return self::FAILURE;
        }

        $this->newLine();
        $this->info('Now get your chat_id:');
        $this->line('1. Open your bot in Telegram and send any message');
        $this->line('2. Wait 5 seconds...');
        $this->newLine();

        if (!$this->confirm('Have you sent a message to the bot?')) {
            $this->warn('Please send a message to your bot first, then run this command again.');
            return self::FAILURE;
        }

        $chatId = $this->fetchChatId($token);

        if (!$chatId) {
            $this->newLine();
            $chatId = $this->ask('Could not auto-detect chat_id. Enter it manually');
        }

        if (!$chatId) {
            $this->error('chat_id is required');
            return self::FAILURE;
        }

        $notifier = new TelegramNotifier($token, $chatId);
        $success = $notifier->sendTestMessage();

        if ($success) {
            $this->info('Test message sent successfully!');
            $this->newLine();
            $this->warn('Add these to your .env file:');
            $this->line("TELEGRAM_BOT_TOKEN={$token}");
            $this->line("TELEGRAM_CHAT_ID={$chatId}");

            $this->updateEnv($token, $chatId);

            return self::SUCCESS;
        }

        $this->error('Failed to send test message. Check your token and chat_id.');
        return self::FAILURE;
    }

    private function fetchChatId(string $token): ?string
    {
        try {
            $response = \Illuminate\Support\Facades\Http::get(
                "https://api.telegram.org/bot{$token}/getUpdates"
            );

            $updates = $response->json()['result'] ?? [];

            foreach ($updates as $update) {
                $chatId = $update['message']['chat']['id'] ?? null;
                if ($chatId) {
                    return (string) $chatId;
                }
            }
        } catch (\Exception) {
            // ignore
        }

        return null;
    }

    private function updateEnv(string $token, string $chatId): void
    {
        $envPath = base_path('.env');

        if (!file_exists($envPath)) {
            return;
        }

        $env = file_get_contents($envPath);

        $replacements = [
            'TELEGRAM_BOT_TOKEN' => $token,
            'TELEGRAM_CHAT_ID' => $chatId,
        ];

        foreach ($replacements as $key => $value) {
            if (str_contains($env, "{$key}=")) {
                $env = preg_replace("/^{$key}=.*/m", "{$key}={$value}", $env);
            } else {
                $env .= "\n{$key}={$value}";
            }
        }

        file_put_contents($envPath, $env);
        $this->info('.env updated');
    }
}
