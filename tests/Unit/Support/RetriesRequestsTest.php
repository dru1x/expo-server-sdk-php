<?php

namespace Dru1x\ExpoPush\Tests\Unit\Support;

use Dru1x\ExpoPush\Support\RetriesRequests;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class RetriesRequestsTest extends TestCase
{
    #[Test]
    public function exponential_backoff_delay_doubles_with_each_attempt(): void
    {
        $calculator = new RetryDelayCalculator();
        $interval   = 5;

        foreach ([1, 2, 3, 4] as $attempt) {
            $expectedDelayMs = $interval * (2 ** ($attempt - 1));

            $this->assertSame($expectedDelayMs, $calculator->delay($attempt, $interval, true));
        }
    }

    #[Test]
    public function delay_stays_constant_across_attempts_when_exponential_backoff_is_disabled(): void
    {
        $calculator = new RetryDelayCalculator();
        $interval   = 5;

        foreach ([1, 2, 3] as $attempt) {
            $this->assertSame($interval, $calculator->delay($attempt, $interval, false));
        }
    }

    #[Test]
    public function jitter_picks_a_delay_between_zero_and_the_backoff_delay(): void
    {
        $calculator = new RetryDelayCalculator();
        $delays     = [];

        for ($i = 0; $i < 200; $i++) {
            $delay = $calculator->delay(3, 100, true, true);

            $this->assertGreaterThanOrEqual(0, $delay);
            $this->assertLessThanOrEqual(400, $delay);

            $delays[] = $delay;
        }

        $this->assertGreaterThan(1, count(array_unique($delays)), 'Jittered delays should vary');
    }

    #[Test]
    public function jitter_leaves_a_zero_delay_alone(): void
    {
        $this->assertSame(0, (new RetryDelayCalculator())->delay(1, 0, true, true));
    }

    #[Test]
    public function retry_after_in_seconds_is_converted_to_milliseconds(): void
    {
        $calculator = new RetryDelayCalculator();

        $this->assertSame(5000, $calculator->retryAfter('5'));
        $this->assertSame(0, $calculator->retryAfter('0'));
        $this->assertSame(2000, $calculator->retryAfter(' 2 '));
        $this->assertSame(3000, $calculator->retryAfter(['3', '9']));
    }

    #[Test]
    public function retry_after_http_date_is_converted_to_a_delay_from_now(): void
    {
        $calculator = new RetryDelayCalculator();
        $now        = gmmktime(12, 0, 0, 10, 21, 2015);

        // IMF-fixdate
        $this->assertSame(30_000, $calculator->retryAfter('Wed, 21 Oct 2015 12:00:30 GMT', $now));

        // Obsolete RFC 850 format
        $this->assertSame(10_000, $calculator->retryAfter('Wednesday, 21-Oct-15 12:00:10 GMT', $now));

        // Obsolete asctime format
        $this->assertSame(20_000, $calculator->retryAfter('Wed Oct 21 12:00:20 2015', $now));

        // A date in the past means no delay
        $this->assertSame(0, $calculator->retryAfter('Wed, 21 Oct 2015 11:00:00 GMT', $now));
    }

    #[Test]
    public function missing_or_invalid_retry_after_is_ignored(): void
    {
        $calculator = new RetryDelayCalculator();

        $this->assertNull($calculator->retryAfter(null));
        $this->assertNull($calculator->retryAfter(''));
        $this->assertNull($calculator->retryAfter('-5'));
        $this->assertNull($calculator->retryAfter('soon'));
    }
}

// Helper Classes ----

class RetryDelayCalculator
{
    use RetriesRequests;

    public function delay(int $attempt, int $interval, bool $useExponentialBackoff, bool $useJitter = false): int
    {
        return $this->calculateRetryDelay($attempt, $interval, $useExponentialBackoff, $useJitter);
    }

    /**
     * @param string|array<string>|null $value
     */
    public function retryAfter(string|array|null $value, ?int $now = null): ?int
    {
        return $this->parseRetryAfter($value, $now);
    }
}
