<?php

namespace App\Console\Commands;

use App\Services\TelegramErrorNotifier;
use Illuminate\Console\Command;

class TelegramTest extends Command
{
    protected $signature = 'telegram:test';

    protected $description = 'Send a test message to the Telegram error channel';

    public function handle(TelegramErrorNotifier $telegram): int
    {
        if (! $telegram->isConfigured()) {
            $this->error('TELEGRAM_BOT_TOKEN or TELEGRAM_CHAT_ID is empty. After editing .env run: php artisan config:cache');

            return self::FAILURE;
        }

        $failure = $telegram->send('✅ DUR ('.app()->environment().'): تنبيهات الأخطاء شغّالة.');

        if ($failure !== null) {
            $this->error($failure);

            return self::FAILURE;
        }

        $this->info('Test message sent.');

        return self::SUCCESS;
    }
}
