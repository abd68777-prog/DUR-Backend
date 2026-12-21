<?php

namespace Tests\Feature;

use App\Services\TelegramErrorNotifier;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use PDOException;
use RuntimeException;
use Tests\TestCase;

class TelegramErrorNotifierTest extends TestCase
{
    private const TOKEN = '123456:SECRET-TOKEN';

    private array $sent = [];

    private MockHandler $telegram;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.telegram.bot_token' => self::TOKEN,
            'services.telegram.chat_id' => '-100123',
            'cache.stores.file' => ['driver' => 'array'],
        ]);

        $this->telegram = new MockHandler(array_fill(0, 50, new Response(200, [], '{"ok":true}')));
        $stack = HandlerStack::create($this->telegram);
        $stack->push(Middleware::history($this->sent));
        $this->app->instance(ClientInterface::class, new Client(['handler' => $stack]));

        Route::get('/api/boom', fn () => throw new RuntimeException('Something broke'));
    }

    public function test_a_server_error_is_sent_to_the_chat(): void
    {
        $this->getJson('/api/boom?email=someone@example.com')->assertStatus(500);

        $this->assertCount(1, $this->sent);
        $this->assertSame('https://api.telegram.org/bot'.self::TOKEN.'/sendMessage', (string) $this->sent[0]['request']->getUri());

        $body = json_decode((string) $this->sent[0]['request']->getBody(), true);
        $this->assertSame('-100123', $body['chat_id']);
        $this->assertStringContainsString('RuntimeException', $body['text']);
        $this->assertStringContainsString('Something broke', $body['text']);
        $this->assertStringContainsString('GET /api/boom', $body['text']);
        $this->assertStringNotContainsString('someone@example.com', $body['text']);
    }

    public function test_the_same_error_is_sent_again_only_after_ten_minutes(): void
    {
        $this->getJson('/api/boom');
        $this->getJson('/api/boom');
        $this->assertCount(1, $this->sent);

        $this->travel(11)->minutes();
        $this->getJson('/api/boom');
        $this->assertCount(2, $this->sent);
    }

    public function test_a_burst_of_different_errors_is_capped(): void
    {
        foreach (range(1, 15) as $i) {
            // class مختلف لكل خطأ حتى ما ينحسبوا نفس الخطأ.
            eval("class TelegramBurst{$i} extends RuntimeException {}");
            report(new ("TelegramBurst{$i}")('x'));
        }
        $this->app->terminate();

        $this->assertCount(10, $this->sent);
    }

    public function test_expected_errors_are_not_sent(): void
    {
        $this->getJson('/api/nope')->assertNotFound();
        $this->getJson('/api/user')->assertUnauthorized();

        $this->assertCount(0, $this->sent);
    }

    public function test_an_unreachable_database_is_left_to_the_dashboard(): void
    {
        report(new QueryException('mysql', 'select 1', [], new PDOException('SQLSTATE[HY000] [2002] Connection refused')));
        $this->app->terminate();

        $this->assertCount(0, $this->sent);
    }

    public function test_query_values_are_removed_from_the_message(): void
    {
        report(new QueryException('mysql', 'insert into users (email) values (?)', ['someone@example.com'], new PDOException("SQLSTATE[23000]: 1062 Duplicate entry 'someone@example.com' for key 'users_email_unique'")));
        $this->app->terminate();

        $body = (string) $this->sent[0]['request']->getBody();
        $this->assertStringNotContainsString('someone@example.com', $body);
        $this->assertStringContainsString('users_email_unique', $body);
    }

    public function test_a_telegram_outage_never_breaks_the_response_or_leaks_the_token(): void
    {
        $logged = [];
        Log::listen(function ($log) use (&$logged) {
            $logged[] = $log->message.json_encode($log->context);
        });
        $this->telegram->reset();
        $this->telegram->append(new ConnectException('cURL error 28 for https://api.telegram.org/bot'.self::TOKEN.'/sendMessage', new Request('POST', '/')));

        $this->getJson('/api/boom')->assertStatus(500);

        $all = implode("\n", $logged);
        $this->assertStringContainsString('Telegram alert not sent', $all);
        $this->assertStringNotContainsString(self::TOKEN, $all);
    }

    public function test_nothing_is_sent_when_it_is_not_configured(): void
    {
        config(['services.telegram.chat_id' => null]);

        $this->getJson('/api/boom')->assertStatus(500);

        $this->assertFalse(app(TelegramErrorNotifier::class)->isConfigured());
        $this->assertCount(0, $this->sent);
    }

    public function test_the_test_command_shows_why_telegram_refused(): void
    {
        $this->artisan('telegram:test')->expectsOutput('Test message sent.')->assertSuccessful();

        $this->telegram->reset();
        $this->telegram->append(new Response(400, [], '{"ok":false,"description":"Bad Request: chat not found"}'));

        $this->artisan('telegram:test')->expectsOutput('HTTP 400: Bad Request: chat not found')->assertFailed();
    }
}
