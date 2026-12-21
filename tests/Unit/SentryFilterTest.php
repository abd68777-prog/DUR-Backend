<?php

namespace Tests\Unit;

use App\Support\SentryFilter;
use Illuminate\Database\QueryException;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\ExceptionDataBag;
use Sentry\Frame;
use Sentry\Stacktrace;
use Throwable;

class SentryFilterTest extends TestCase
{
    public function test_an_unreachable_database_is_dropped_even_when_wrapped(): void
    {
        $query = new QueryException('mysql', 'select 1', [], new PDOException('SQLSTATE[HY000] [2002] Connection refused'));

        $this->assertNull($this->filter($query));
        $this->assertNull($this->filter(new RuntimeException('wrapped', 0, $query)));
    }

    public function test_other_database_errors_are_sent_without_their_values(): void
    {
        $pdo = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'someone@example.com' for key 'users_email_unique'");
        $query = new QueryException('mysql', 'insert into users (email) values (?)', ['someone@example.com'], $pdo);
        $this->assertStringContainsString('someone@example.com', $query->getMessage());

        $event = $this->filter($query);

        foreach ($event->getExceptions() as $exception) {
            $this->assertStringNotContainsString('someone@example.com', $exception->getValue());
            $this->assertStringContainsString('users_email_unique', $exception->getValue());
        }
    }

    public function test_function_arguments_are_removed(): void
    {
        $frame = new Frame('retrieveByToken', 'ClerkGuard.php', 1, null, null, ['token' => 'eyJ.secret']);
        $event = Event::createEvent();
        $event->setExceptions([new ExceptionDataBag(new RuntimeException('x'), new Stacktrace([$frame]))]);

        SentryFilter::beforeSend($event);

        $this->assertSame([], $frame->getVars());
    }

    public function test_ordinary_errors_keep_their_message(): void
    {
        $event = $this->filter(new RuntimeException("Plain error for 'x' (Connection: none)"));

        $this->assertSame("Plain error for 'x' (Connection: none)", $event->getExceptions()[0]->getValue());
    }

    private function filter(Throwable $e): ?Event
    {
        $event = Event::createEvent();
        $bags = [];
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            $bags[] = new ExceptionDataBag($current);
        }
        $event->setExceptions($bags);

        return SentryFilter::beforeSend($event, EventHint::fromArray(['exception' => $e]));
    }
}
