<?php

namespace App\Services;

use App\Support\SentryFilter;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Throwable;

/**
 * بيبعت الأخطاء على تلغرام. مربوط بـ bootstrap/app.php، فبيوصله نفس يلي بيوصل
 * لـ Sentry. مطفي إذا TELEGRAM_BOT_TOKEN أو TELEGRAM_CHAT_ID فاضي.
 *
 * Guzzle مباشرة مش Http facade عن قصد: التوكن جزء من الرابط، وSentry بيسجّل
 * روابط طلبات الـ facade. ولنفس السبب رسائل استثناءات Guzzle ما بتنكتب باللوغ.
 */
class TelegramErrorNotifier
{
    /** نفس الخطأ مرة وحدة كل 10 دقايق. */
    private const REPEAT_SECONDS = 600;

    /** سقف لكل الأخطاء سوا - تلغرام بيرفض أكتر من 20 بالدقيقة للغروب. */
    private const MAX_PER_MINUTE = 10;

    private ClientInterface $http;

    public function __construct(?ClientInterface $http = null)
    {
        $this->http = $http ?? new Client;
    }

    public function isConfigured(): bool
    {
        return filled(config('services.telegram.bot_token')) && filled(config('services.telegram.chat_id'));
    }

    /**
     * ما بيرمي أبداً: عطل بالتنبيه ما لازم يخبّي الخطأ الأصلي.
     */
    public function notify(Throwable $e): void
    {
        try {
            // MySQL واقف: الداشبورد بيبعت تنبيهه على تلغرام أصلاً.
            if (! $this->isConfigured() || SentryFilter::isDatabaseUnreachable($e) || ! $this->shouldSend($e)) {
                return;
            }

            $text = $this->format($e);
            $send = function () use ($text): void {
                // Laravel ما بيمسح callbacks الـ terminating، فبتنعاد مع كل
                // طلب لو نفس العملية عالجت أكتر من واحد.
                static $done = false;

                if ($done) {
                    return;
                }

                $done = true;

                if (($failure = $this->send($text)) !== null) {
                    Log::error('Telegram alert not sent.', ['reason' => $failure]);
                }
            };

            // بالطلبات منستنى لبعد ما يوصل الرد للمستخدم. الـ worker ما بيخلص،
            // والـ fatal error بيوقف التطبيق قبل terminate، فهدول فوراً.
            $this->inConsole() || $e instanceof FatalError
                ? $send()
                : app()->terminating($send);
        } catch (Throwable $failure) {
            Log::error('Telegram alert not sent.', ['reason' => $failure::class]);
        }
    }

    /**
     * @return string|null null إذا وصلت، وإلا السبب (بدون التوكن)
     */
    public function send(string $text): ?string
    {
        try {
            $response = $this->http->request(
                'POST',
                'https://api.telegram.org/bot'.config('services.telegram.bot_token').'/sendMessage',
                [
                    'json' => [
                        'chat_id' => config('services.telegram.chat_id'),
                        'text' => $text,
                        'link_preview_options' => ['is_disabled' => true],
                    ],
                    'http_errors' => false,
                    'connect_timeout' => 3,
                    'timeout' => 5,
                ]
            );
        } catch (Throwable $e) {
            return 'Could not reach Telegram ('.class_basename($e).')';
        }

        if ($response->getStatusCode() === 200) {
            return null;
        }

        $body = json_decode((string) $response->getBody(), true);

        return "HTTP {$response->getStatusCode()}: ".($body['description'] ?? 'no description');
    }

    private function shouldSend(Throwable $e): bool
    {
        try {
            // file مش الافتراضي: الكاش الافتراضي جوّا قاعدة البيانات، ومنحتاج
            // الحد يضل شغّال لما تكون المشكلة فيها.
            $limiter = new RateLimiter(Cache::store('file'));
            $key = 'telegram-error:'.sha1($e::class.'|'.$this->location($e));

            return $limiter->attempt($key, 1, fn () => true, self::REPEAT_SECONDS)
                && $limiter->attempt('telegram-error:all', self::MAX_PER_MINUTE, fn () => true, 60);
        } catch (Throwable) {
            // تنبيه مكرر أحسن من ولا تنبيه.
            return true;
        }
    }

    private function format(Throwable $e): string
    {
        $release = config('sentry.release');

        return implode("\n", array_filter([
            '🔴 خطأ على DUR ('.app()->environment().')',
            '',
            class_basename($e),
            mb_strimwidth(SentryFilter::withoutQueryValues($e->getMessage()), 0, 800, '…'),
            '',
            '📍 '.$this->location($e),
            '🌐 '.$this->source(),
            $release ? '🏷 '.substr($release, 0, 7) : null,
            '🕒 '.now()->utc()->format('Y-m-d H:i').' UTC',
        ], fn ($line) => $line !== null));
    }

    /**
     * أول سطر من كودنا. بدونها كل أخطاء SQL بتطلع من نفس السطر جوّا vendor،
     * وبتنحسب كأنها خطأ واحد.
     */
    private function location(Throwable $e): string
    {
        $frames = [['file' => $e->getFile(), 'line' => $e->getLine()], ...$e->getTrace()];

        foreach ($frames as $frame) {
            $file = $this->relative($frame['file'] ?? '');

            if (str_starts_with($file, 'app/')) {
                return "{$file}:{$frame['line']}";
            }
        }

        return $this->relative($e->getFile()).':'.$e->getLine();
    }

    private function relative(string $file): string
    {
        $base = str_replace('\\', '/', base_path()).'/';

        return str_replace($base, '', str_replace('\\', '/', $file));
    }

    private function inConsole(): bool
    {
        return app()->runningInConsole() && ! app()->runningUnitTests();
    }

    private function source(): string
    {
        if ($this->inConsole()) {
            return 'artisan '.($_SERVER['argv'][1] ?? '');
        }

        // بدون الـ query string: ممكن يحوي بيانات مستخدم.
        return request()->method().' /'.ltrim(request()->path(), '/');
    }
}
