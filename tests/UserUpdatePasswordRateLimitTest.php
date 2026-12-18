<?php namespace Tests;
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

use App\libs\Auth\Factories\UserFactory;
use App\Services\Auth\IRecoveryCodeService;
use App\Services\Auth\ITwoFactorRateLimitService;
use Auth\AuthHelper;
use Auth\Exceptions\TwoFactorRateLimitedException;
use Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use LaravelDoctrine\ORM\Facades\EntityManager;
use models\exceptions\ValidationException;
use OpenId\Services\IUserService;

/**
 * The current-password check of the user update counts against the password_confirm limit
 * (the one of 2fa/disable and recovery-codes/regenerate, SDS idp-mfa.md section 4.12).
 * The whole middleware stack is enabled: the routes are called through the router.
 *
 * @package Tests
 */
final class UserUpdatePasswordRateLimitTest extends OpenStackIDBaseTestCase
{
    private const PASSWORD     = '1Qaz2wsx!9';
    private const NEW_PASSWORD = 'NewP@ssw0rd!99';
    private const MAX_ATTEMPTS = 5;

    private User $test_user;

    protected function prepareForTests(): void
    {
        parent::prepareForTests();
        $this->test_user = EntityManager::getRepository(User::class)
            ->findOneBy(['identifier' => 'sebastian.marcet']);
        $this->be($this->test_user, 'web');
        $this->clearCounter($this->test_user->getId());
    }

    protected function tearDown(): void
    {
        if (isset($this->test_user))
            $this->clearCounter($this->test_user->getId());
        parent::tearDown();
    }

    private function counterKey(int $user_id): string
    {
        return ITwoFactorRateLimitService::RATE_LIMIT_CACHE_KEY_PREFIX
            . ITwoFactorRateLimitService::ActionPasswordConfirm . ':' . $user_id;
    }

    private function clearCounter(int $user_id): void
    {
        RateLimiter::clear($this->counterKey($user_id));
    }

    private function attempts(int $user_id): int
    {
        return (int)RateLimiter::attempts($this->counterKey($user_id));
    }

    private function storedPassword(int $user_id): string
    {
        return (string)DB::table('users')->where('id', $user_id)->value('password');
    }

    private function changePassword(string $current_password)
    {
        return $this->put('/admin/api/v1/users/me', [
            'first_name'            => $this->test_user->getFirstName(),
            'last_name'             => $this->test_user->getLastName(),
            'email'                 => $this->test_user->getEmail(),
            'current_password'      => $current_password,
            'password'              => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ]);
    }

    /**
     * 2fa/disable only reaches the password check for a user with 2FA on who is not enforced by
     * group (the seeded admin is): the refusals before it never count against the limit.
     */
    private function makeTwoFactorDisableable(): void
    {
        config(['two_factor.enforced_groups' => []]);
        $this->app->make(IRecoveryCodeService::class)
            ->enableTwoFactorAndGenerateCodes($this->test_user, User::MFAMethod_OTP);
    }

    private function disableTwoFactor(string $current_password)
    {
        return $this->post('/admin/api/v1/users/me/2fa/disable', ['current_password' => $current_password]);
    }

    public function testSixthWrongCurrentPasswordAnswers429AndKeepsThePassword(): void
    {
        $hash = $this->storedPassword($this->test_user->getId());

        for ($i = 0; $i < self::MAX_ATTEMPTS; $i++) {
            $this->changePassword('not-the-password')->assertResponseStatus(412);
        }

        $this->changePassword('not-the-password')->assertResponseStatus(429);
        $this->assertGreaterThan(0, (int)$this->response->headers->get('Retry-After'));

        // locked: not even the right password gets through until the window ends
        $this->changePassword(self::PASSWORD)->assertResponseStatus(429);
        $this->assertSame($hash, $this->storedPassword($this->test_user->getId()));
    }

    public function testMissingCurrentPasswordCountsAsAFailure(): void
    {
        // bypasses the validation rule (required_with:password) to reach the service check
        $service = $this->app->make(IUserService::class);

        for ($i = 0; $i < self::MAX_ATTEMPTS; $i++) {
            try {
                $service->update($this->test_user->getId(), ['password' => self::NEW_PASSWORD]);
                $this->fail('a missing current_password must be refused');
            } catch (ValidationException $ex) {
                $this->assertStringContainsString('current_password is needed', $ex->getMessage());
            }
        }

        $this->expectException(TwoFactorRateLimitedException::class);
        $service->update($this->test_user->getId(), ['password' => self::NEW_PASSWORD]);
    }

    public function testFailuresShareOneCounterWithDisableTwoFactor(): void
    {
        $this->makeTwoFactorDisableable();
        // 3 wrong guesses on the user update + 2 on 2fa/disable = 5 failures of one counter
        for ($i = 0; $i < 3; $i++) {
            $this->changePassword('not-the-password')->assertResponseStatus(412);
        }
        for ($i = 0; $i < 2; $i++) {
            $this->disableTwoFactor('not-the-password')->assertResponseStatus(412);
        }

        $this->disableTwoFactor('not-the-password')->assertResponseStatus(429);
        $this->changePassword('not-the-password')->assertResponseStatus(429);
    }

    public function testFailuresOfDisableTwoFactorLockTheUserUpdate(): void
    {
        $this->makeTwoFactorDisableable();
        for ($i = 0; $i < self::MAX_ATTEMPTS; $i++) {
            $this->disableTwoFactor('not-the-password')->assertResponseStatus(412);
        }

        $this->changePassword('not-the-password')->assertResponseStatus(429);
        $this->assertGreaterThan(0, (int)$this->response->headers->get('Retry-After'));
    }

    public function testSaveWithoutPasswordIsNeverLimited(): void
    {
        // the counter is full ...
        for ($i = 0; $i < self::MAX_ATTEMPTS; $i++) {
            $this->changePassword('not-the-password')->assertResponseStatus(412);
        }

        // ... and a validation error before it must not matter either
        $this->put('/admin/api/v1/users/me', ['email' => 'not-an-email'])->assertResponseStatus(412);

        $this->put('/admin/api/v1/users/me', [
            'first_name' => 'Renamed',
            'last_name'  => $this->test_user->getLastName(),
            'email'      => $this->test_user->getEmail(),
        ])->assertResponseStatus(201);
    }

    public function testValidationErrorsWithoutPasswordDoNotConsumeTheLimit(): void
    {
        for ($i = 0; $i < self::MAX_ATTEMPTS + 2; $i++) {
            $this->put('/admin/api/v1/users/me', ['email' => 'not-an-email'])->assertResponseStatus(412);
        }

        $this->assertSame(0, $this->attempts($this->test_user->getId()));
        $this->changePassword(self::PASSWORD)->assertResponseStatus(201);
    }

    public function testCorrectCurrentPasswordChangesItAndDoesNotCount(): void
    {
        $hash = $this->storedPassword($this->test_user->getId());

        for ($i = 0; $i < self::MAX_ATTEMPTS - 1; $i++) {
            $this->changePassword('not-the-password')->assertResponseStatus(412);
        }
        $this->assertSame(self::MAX_ATTEMPTS - 1, $this->attempts($this->test_user->getId()));

        $this->changePassword(self::PASSWORD)->assertResponseStatus(201);

        $this->assertNotSame($hash, $this->storedPassword($this->test_user->getId()));
        $this->assertSame(self::MAX_ATTEMPTS - 1, $this->attempts($this->test_user->getId()));
    }

    public function testUpdatingAnotherUserCountsAgainstTheActingUser(): void
    {
        $actor  = $this->createUser('actor');
        $target = $this->createUser('target');
        $this->clearCounter($actor->getId());
        $this->clearCounter($target->getId());
        $this->be($actor, 'web');

        $service = $this->app->make(IUserService::class);
        $hash    = $this->storedPassword($target->getId());

        // the actor is not an administrator: the target's current password is asked
        for ($i = 0; $i < self::MAX_ATTEMPTS; $i++) {
            try {
                $service->update($target->getId(), [
                    'password'         => self::NEW_PASSWORD,
                    'current_password' => 'not-the-password',
                ]);
                $this->fail('a wrong current_password must be refused');
            } catch (ValidationException $ex) {
                $this->assertStringContainsString('current_password is not correct', $ex->getMessage());
            }
        }

        $this->assertSame(self::MAX_ATTEMPTS, $this->attempts($actor->getId()));
        $this->assertSame(0, $this->attempts($target->getId()));

        try {
            $service->update($target->getId(), [
                'password'         => self::NEW_PASSWORD,
                'current_password' => 'not-the-password',
            ]);
            $this->fail('the acting user is over the limit');
        } catch (TwoFactorRateLimitedException $ex) {
            $this->assertGreaterThan(0, $ex->getRetryAfterSeconds());
            $this->assertSame(self::MAX_ATTEMPTS, $ex->getLimit());
        }

        $this->assertSame($hash, $this->storedPassword($target->getId()));
        $this->clearCounter($actor->getId());
        $this->clearCounter($target->getId());
    }

    private function createUser(string $prefix): User
    {
        $user = UserFactory::build([
            'first_name'     => $prefix,
            'last_name'      => 'RateLimit',
            'email'          => $prefix . '.' . uniqid() . '@test.invalid',
            'active'         => true,
            'email_verified' => true,
            'identifier'     => $prefix . '.' . uniqid(),
            'password'       => self::PASSWORD,
            'password_enc'   => AuthHelper::AlgSHA1_V2_4,
        ]);
        EntityManager::persist($user);
        EntityManager::flush();
        return $user;
    }
}
