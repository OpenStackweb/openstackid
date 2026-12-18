<?php namespace Tests\unit;
/**
 * Copyright 2026 OpenStack Foundation
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 * http://www.apache.org/licenses/LICENSE-2.0
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 **/

use App\Services\Auth\ITwoFactorRateLimitService;
use Auth\Exceptions\TwoFactorRateLimitedException;
use Auth\User;
use Illuminate\Support\Carbon;
use Mockery;
use models\exceptions\ValidationException;
use Tests\BrowserKitTestCase;

/**
 * Class TwoFactorRateLimitServicePasswordConfirmTest
 *
 * The window rolling over while a password confirmation is in flight must not move attempts
 * between windows: the refund goes back to the window of its own reservation.
 *
 * @package Tests\unit
 */
final class TwoFactorRateLimitServicePasswordConfirmTest extends BrowserKitTestCase
{
    private const ACTION = ITwoFactorRateLimitService::ActionPasswordConfirm;

    private ITwoFactorRateLimitService $service;
    private int $subject;
    private int $window;
    private int $max;
    /** @var int start of the window the test runs in, far from a boundary of the real clock */
    private int $window_start;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = $this->app->make(ITwoFactorRateLimitService::class);
        $this->subject = random_int(900000000, 999999999);
        $this->window = $this->service->getWindowSeconds(self::ACTION);
        $this->max = $this->service->getLimit(self::ACTION);
        // a window of its own in the (real) future, so no other test or run shares its keys
        $this->window_start = (intdiv(time(), $this->window) + 10 + random_int(0, 100000)) * $this->window;
        $this->travelTo(0);
    }

    protected function tearDown(): void
    {
        foreach ([0, 1, 2] as $w) {
            $this->travelTo($w * $this->window);
            $this->service->clear(self::ACTION, $this->subject);
        }
        Carbon::setTestNow();
        $this->addToAssertionCount(Mockery::getContainer()->mockery_getExpectationCount());
        Mockery::close();
        parent::tearDown();
    }

    /** moves the clock to the middle of the n-th window of the test */
    private function travelTo(int $n_window): void
    {
        Carbon::setTestNow(Carbon::createFromTimestamp($this->window_start + $n_window * $this->window + intdiv($this->window, 2)));
    }

    private function user(bool $password_is_right, ?callable $on_check = null): User
    {
        $user = Mockery::mock(User::class);
        $user->shouldReceive('checkPassword')->andReturnUsing(function () use ($password_is_right, $on_check) {
            if ($on_check) {
                $on_check();
            }
            return $password_is_right;
        });
        return $user;
    }

    private function wrongAttempt(): void
    {
        try {
            $this->service->confirmPassword($this->user(false), $this->subject, 'wrong', 'missing');
            $this->fail('a wrong password must be refused');
        } catch (ValidationException $ex) {
        }
    }

    public function testRefundOfARequestStillInFlightWhenTheWindowRollsOverDoesNotTouchTheNewWindow(): void
    {
        // the password check of this request starts in window 0 and ends in window 1, where
        // another request has already failed once
        $slow_but_right = $this->user(true, function () {
            $this->travelTo(1);
            $this->wrongAttempt();
        });

        $this->service->confirmPassword($slow_but_right, $this->subject, 'right', 'missing');

        $this->assertSame(1, $this->service->getAttempts(self::ACTION, $this->subject),
            'the late refund must go back to window 0, the failure of window 1 stays');
    }

    public function testLateRefundDoesNotOpenTheNewWindowWithACredit(): void
    {
        $slow_but_right = $this->user(true, fn() => $this->travelTo(1));

        $this->service->confirmPassword($slow_but_right, $this->subject, 'right', 'missing');
        $this->assertSame(0, $this->service->getAttempts(self::ACTION, $this->subject));

        for ($i = 0; $i < $this->max; $i++) {
            $this->wrongAttempt();
        }

        $this->expectException(TwoFactorRateLimitedException::class);
        $this->service->confirmPassword($this->user(false), $this->subject, 'wrong', 'missing');
    }

    public function testFailuresOfAnExpiredWindowDoNotCarryOver(): void
    {
        for ($i = 0; $i < $this->max; $i++) {
            $this->wrongAttempt();
        }

        try {
            $this->service->confirmPassword($this->user(true), $this->subject, 'right', 'missing');
            $this->fail('over the limit, not even the right password gets through');
        } catch (TwoFactorRateLimitedException $ex) {
            $this->assertGreaterThan(0, $ex->getRetryAfterSeconds());
            $this->assertLessThanOrEqual($this->window, $ex->getRetryAfterSeconds());
        }
        $this->assertSame($this->max, $this->service->getAttempts(self::ACTION, $this->subject),
            'the rejected request gave its reservation back');

        $this->travelTo(1);
        $this->service->confirmPassword($this->user(true), $this->subject, 'right', 'missing');
        $this->assertSame(0, $this->service->getAttempts(self::ACTION, $this->subject));
    }

    public function testNoSubjectIsNotThrottled(): void
    {
        for ($i = 0; $i < $this->max + 2; $i++) {
            try {
                $this->service->confirmPassword($this->user(false), null, 'wrong', 'missing');
            } catch (ValidationException $ex) {
            }
        }

        $this->service->confirmPassword($this->user(true), null, 'right', 'missing');
        $this->assertSame(0, $this->service->getAttempts(self::ACTION, $this->subject));
    }
}
