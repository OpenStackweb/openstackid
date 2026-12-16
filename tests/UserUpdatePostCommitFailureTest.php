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

use App\Events\UserEmailUpdated;
use App\Events\UserSpamStateUpdated;
use App\libs\Auth\Factories\UserFactory;
use App\Mail\TwoFactorEnabledByAdminMail;
use App\Services\Auth\IDeviceTrustService;
use App\Services\Auth\IRecoveryCodeService;
use Auth\AuthHelper;
use Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Session;
use LaravelDoctrine\ORM\Facades\EntityManager;
use Utils\Db\ITransactionService;

/**
 * Work that UserService::update runs after the update transaction commits (the spam re-classification
 * drained by afterCommit, and the verification email behind UserEmailUpdated) opens transactions of its own.
 * A failure there is swallowed by design (the change is already committed), but DoctrineTransactionService
 * closes and resets the entity manager on any exception, leaving the $user and $acting_admin that update()
 * holds bound to the old manager. The 2FA step that follows must not run on those stale instances: it used to
 * persist the stale user as a new one (Duplicate entry on the identifier) or fail to find it.
 *
 * @package Tests
 */
final class UserUpdatePostCommitFailureTest extends BrowserKitTestCase
{
    private User $admin;

    protected function prepareForTests(): void
    {
        parent::prepareForTests();
        $this->withoutMiddleware();
        $this->admin = EntityManager::getRepository(User::class)->findOneBy(['identifier' => 'sebastian.marcet']);
        $this->be($this->admin);
        Session::start();
    }

    /**
     * @param bool $enrolled
     * @return User a user with a verified email (so spam_type is Ham), with 2FA on when $enrolled
     */
    private function hamUser(bool $enrolled): User
    {
        $user = UserFactory::build([
            'first_name'     => 'Ham',
            'last_name'      => 'Target',
            'email'          => 'target.' . uniqid() . '@test.invalid',
            'active'         => true,
            'email_verified' => true,
            'identifier'     => 'target.' . uniqid(),
            'password'       => '1Qaz2wsx!9',
            'password_enc'   => AuthHelper::AlgSHA1_V2_4,
        ]);
        EntityManager::persist($user);
        EntityManager::flush();
        if ($enrolled) {
            $this->app->make(IRecoveryCodeService::class)->enableTwoFactorAndGenerateCodes($user, User::MFAMethod_OTP);
            $this->app->make(IDeviceTrustService::class)->trustDevice($user, 'agent-a', '127.0.0.1');
        }
        $this->assertEquals(User::SpamTypeHam, $this->row($user)->spam_type, 'precondition: a verified user is Ham');
        return $user;
    }

    private function row(User $user): object
    {
        return DB::table('users')->where('id', $user->getId())->first();
    }

    private function updateUser(User $target, array $payload)
    {
        return $this->action('PUT', 'Api\\UserApiController@update', ['id' => $target->getId()], $payload, [], []);
    }

    /**
     * @return void a transaction that fails: it closes and resets the entity manager, like any failure does
     */
    private function failingTransaction(): void
    {
        // the exception is re thrown after the manager was reset
        $this->app->make(ITransactionService::class)->transaction(function () {
            throw new \RuntimeException('injected failure');
        });
    }

    public function testFailingAfterCommitTransactionDoesNotBreakEnablingTwoFactor(): void
    {
        $user = $this->hamUser(false);

        // runs after the real re-classification, in the same drained batch
        Event::listen(UserSpamStateUpdated::class, function () {
            $this->app->make(ITransactionService::class)->afterCommit(function () {
                $this->failingTransaction();
            });
        });

        $this->updateUser($user, ['bio' => 'a non empty bio', 'two_factor_enabled' => 1]);

        $this->assertResponseStatus(201);
        $row = $this->row($user);
        $this->assertEquals('a non empty bio', $row->bio);
        $this->assertSame(1, (int)$row->two_factor_enabled);
        $this->assertSame(1, DB::table('users')->where('identifier', $row->identifier)->count(), 'no duplicate user');
        Mail::assertQueued(TwoFactorEnabledByAdminMail::class, 1);
    }

    public function testFailingTransactionInEmailDispatchDoesNotBreakDisablingTwoFactor(): void
    {
        $user      = $this->hamUser(true);
        $new_email = 'new.' . uniqid() . '@test.invalid';

        // runs after the real listener, which queued the verification email
        Event::listen(UserEmailUpdated::class, function () {
            $this->failingTransaction();
        });

        $this->updateUser($user, ['email' => $new_email, 'two_factor_enabled' => 0]);

        $this->assertResponseStatus(201);
        $row = $this->row($user);
        $this->assertEquals($new_email, $row->email);
        $this->assertSame(0, (int)$row->two_factor_enabled);
        $this->assertNull($row->two_factor_enforced_at);
    }
}
