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

use App\libs\Auth\Models\TwoFactorAuditLog;
use App\libs\Auth\Models\UserRecoveryCode;
use App\libs\Auth\Models\UserTrustedDevice;
use App\Services\Auth\IDeviceTrustService;
use App\Services\Auth\IRecoveryCodeService;
use App\Services\Auth\ITwoFactorAuditService;
use Auth\Repositories\IUserRecoveryCodeRepository;
use Auth\User;
use Doctrine\ORM\UnitOfWork;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Session;
use LaravelDoctrine\ORM\Facades\EntityManager;
use Mockery;
use OpenId\Services\IUserService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesPlainUsers;
use Tests\Concerns\InjectsDeadlock;

/**
 * Recovery codes, trusted devices and the 2FA audit trail when their transaction is retried:
 * the services receive the user loaded by the caller, before the transaction.
 */
final class TransactionRetryTwoFactorTest extends OpenStackIDBaseTestCase
{
    use InjectsDeadlock;
    use CreatesPlainUsers;

    private const USER_EMAIL = 'sebastian@tipit.net';

    protected function prepareForTests(): void
    {
        parent::prepareForTests();
        Session::start();
        Mail::fake();
    }

    public function testRecoveryCodesAreStoredForARetriedGeneration(): void
    {
        $user = $this->user();
        $state = $this->deadlockOnceOnInsertOf(UserRecoveryCode::class);

        $batch = $this->codes()->generateRecoveryCodes($user);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame(count($batch->getCodes()), $this->rows('user_recovery_codes', $user));
    }

    public function testTwoFactorIsEnabledWithItsCodesByARetriedTransaction(): void
    {
        $user = $this->user();
        $this->updateUserRow($user, ['two_factor_enabled' => 0]);
        $user = $this->user();
        $state = $this->deadlockOnceOnInsertOf(UserRecoveryCode::class);

        $batch = $this->codes()->enableTwoFactorAndGenerateCodes($user, User::MFAMethod_OTP);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame(1, (int) $this->column($user, 'two_factor_enabled'));
        $this->assertSame(count($batch->getCodes()), $this->rows('user_recovery_codes', $user));
    }

    public function testTheAcknowledgmentIsStoredByARetriedTransaction(): void
    {
        $user = $this->user();
        $batch = $this->codes()->generateRecoveryCodes($user);
        $state = $this->deadlockOnceOnUpdateOf(User::class);

        $this->assertTrue($this->codes()->acknowledgeRecoveryCodes($user, $batch->getBatchId()));

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertNotNull($this->column($user, 'recovery_codes_acknowledged_at'));
        $this->assertTrue($this->codes()->getStatus($user)->toArray()['recovery_codes_acknowledged']);
    }

    public function testTwoFactorIsDisabledByARetriedTransaction(): void
    {
        $user = $this->user();
        $this->updateUserRow($user, ['two_factor_enabled' => 1]);
        $user = $this->user();
        $this->codes()->generateRecoveryCodes($user);
        $state = $this->deadlockOnceOnUpdateOf(User::class);

        $this->codes()->disableTwoFactor($user, null, null);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame(0, (int) $this->column($user, 'two_factor_enabled'));
        $this->assertSame(0, $this->rows('user_recovery_codes', $user));
    }

    public function testTwoFactorIsEnabledForAUserByARetriedTransaction(): void
    {
        $user = $this->user();
        $this->updateUserRow($user, ['two_factor_enabled' => 0]);
        $user = $this->user();
        $state = $this->deadlockOnceOnUpdateOf(User::class);

        $this->codes()->enableTwoFactorForUser($user, User::MFAMethod_OTP, $user);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame(1, (int) $this->column($user, 'two_factor_enabled'));
    }

    public function testADeviceIsTrustedByARetriedTransaction(): void
    {
        $user = $this->user();
        $state = $this->deadlockOnceOnInsertOf(UserTrustedDevice::class);

        $this->devices()->trustDevice($user, 'agent', '127.0.0.1');

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame(1, $this->rows('user_trusted_devices', $user));
    }

    public function testTheLastUseOfADeviceIsStoredByARetriedTransaction(): void
    {
        $user = $this->user();
        $token = $this->devices()->trustDevice($user, 'agent', '127.0.0.1');
        DB::table('user_trusted_devices')->where('user_id', $user->getId())->update(['last_seen_at' => '2020-01-01 00:00:00']);
        EntityManager::clear();
        $user = $this->user();
        $state = $this->deadlockOnceOnUpdateOf(UserTrustedDevice::class);

        $this->assertTrue($this->devices()->isDeviceTrusted($user, $token));

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertNotSame('2020-01-01 00:00:00', DB::table('user_trusted_devices')->where('user_id', $user->getId())->value('last_seen_at'));
    }

    public function testADeviceRevokedBeforeTheRetryIsNotTrusted(): void
    {
        $user = $this->user();
        $token = $this->devices()->trustDevice($user, 'agent', '127.0.0.1');
        // another request changes the device while the first attempt is failing
        $state = $this->deadlockOnceOnFlush(function (UnitOfWork $uow) use ($user): bool {
            DB::table('user_trusted_devices')->where('user_id', $user->getId())->update(['is_revoked' => 1]);
            return true;
        });

        $this->assertFalse($this->devices()->isDeviceTrusted($user, $token), '2FA would be skipped');
        $this->assertTrue($state->raised, 'the deadlock was not injected');
    }

    public function testADeviceRemovedBeforeTheRetryIsNotTrusted(): void
    {
        $user = $this->user();
        $token = $this->devices()->trustDevice($user, 'agent', '127.0.0.1');
        // another request changes the device while the first attempt is failing
        $state = $this->deadlockOnceOnFlush(function (UnitOfWork $uow) use ($user): bool {
            DB::table('user_trusted_devices')->where('user_id', $user->getId())->delete();
            return true;
        });

        $this->assertFalse($this->devices()->isDeviceTrusted($user, $token), '2FA would be skipped');
        $this->assertTrue($state->raised, 'the deadlock was not injected');
    }

    public function testADeviceIsRevokedByARetriedTransaction(): void
    {
        $user = $this->user();
        $this->devices()->trustDevice($user, 'agent', '127.0.0.1');
        $id = (int) DB::table('user_trusted_devices')->where('user_id', $user->getId())->value('id');
        $state = $this->deadlockOnceOnUpdateOf(UserTrustedDevice::class);

        $device = $this->devices()->revokeTrustedDevice($user, $id);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertTrue($device->isRevoked());
        $this->assertSame(1, (int) DB::table('user_trusted_devices')->where('id', $id)->value('is_revoked'));
    }

    public function testAnAuditEntryIsStoredForAUserLoadedBeforeARetry(): void
    {
        $user = $this->user();
        $before = $this->rows('two_factor_audit_log', $user);
        $state = $this->deadlockOnceOnFlush(fn(UnitOfWork $uow) => !empty(array_filter(
            $uow->getScheduledEntityInsertions(),
            fn(object $entity) => $entity instanceof TwoFactorAuditLog
        )));

        App::make(ITwoFactorAuditService::class)->log($user, TwoFactorAuditLog::EventDeviceTrusted, User::MFAMethod_OTP, '127.0.0.1');

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame($before + 1, $this->rows('two_factor_audit_log', $user));
    }

    public function testADeviceRevokedByAnotherRequestBeforeTheRetryIsNotAuditedAgain(): void
    {
        $user = $this->user();
        $this->devices()->trustDevice($user, 'agent', '127.0.0.1');
        $device_id = (int) DB::table('user_trusted_devices')->where('user_id', $user->getId())->value('id');
        $state = $this->deadlockOnceOnFlush(function (UnitOfWork $uow) use ($device_id): bool {
            DB::table('user_trusted_devices')->where('id', $device_id)->update(['is_revoked' => 1]);
            return true;
        });

        $device = $this->devices()->revokeTrustedDevice($user, $device_id);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertTrue($device->isRevoked());
        $this->assertSame(0, DB::table('two_factor_audit_log')->where('user_id', $user->getId())
            ->where('event_type', 'device_revoked')->count(), 'this request revoked nothing');
    }

    public function testTheResetCommandDoesNotReportTheFormerStateAfterARetry(): void
    {
        $user = $this->createPlainUser('reset');
        $this->updateUserRow($user, ['two_factor_enabled' => 1]);
        EntityManager::clear();
        $state = $this->deadlockOnceOnTheUserRowLock();

        $code = Artisan::call('idp:reset-2fa', ['email' => $user->getEmail(), '--reason' => 'ticket 123']);
        $output = Artisan::output();

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame(0, $code, $output);
        $this->assertSame(0, (int) $this->column($user, 'two_factor_enabled'));
        $this->assertStringNotContainsString('2FA enforced group', $output);
    }

    public static function adminChanges(): array
    {
        return ['enable' => [true], 'disable' => [false]];
    }

    #[DataProvider('adminChanges')]
    public function testTheUpdatedUserShowsATwoFactorChangeThatWasRetried(bool $enabled): void
    {
        $this->be($this->user());
        $target = $this->createPlainUser('target');
        $this->updateUserRow($target, ['two_factor_enabled' => (int) !$enabled]);
        $state = $this->deadlockOnceOnTheUserRowLock();

        $updated = App::make(IUserService::class)->update($target->getId(), ['two_factor_enabled' => $enabled]);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame((int) $enabled, (int) $this->column($target, 'two_factor_enabled'));
        $this->assertSame($enabled, $updated->isTwoFactorEnabled(), 'the response reports the former value');
    }

    /** Before anything is changed: the instance the caller holds keeps its former state. */
    private function deadlockOnceOnTheUserRowLock(): \stdClass
    {
        $state = new \stdClass();
        $state->raised = false;
        $real = App::make(IUserRecoveryCodeRepository::class);
        $repository = Mockery::mock(IUserRecoveryCodeRepository::class);
        $repository->shouldReceive('lockUserRow')->andReturnUsing(function (User $user) use ($real, $state): void {
            if (!$state->raised) {
                $state->raised = true;
                throw $this->deadlock();
            }
            $real->lockUserRow($user);
        });
        $repository->shouldReceive('getUnusedByUser')->andReturnUsing(fn(User $user) => $real->getUnusedByUser($user));
        $repository->shouldReceive('deleteAllForUser')->andReturnUsing(fn(User $user) => $real->deleteAllForUser($user));

        App::instance(IUserRecoveryCodeRepository::class, $repository);
        App::forgetInstance(IRecoveryCodeService::class);
        App::forgetInstance(IUserService::class);

        return $state;
    }

    private function codes(): IRecoveryCodeService
    {
        return App::make(IRecoveryCodeService::class);
    }

    private function devices(): IDeviceTrustService
    {
        return App::make(IDeviceTrustService::class);
    }

    private function user(): User
    {
        return EntityManager::getRepository(User::class)->getByEmailOrName(self::USER_EMAIL);
    }

    private function updateUserRow(User $user, array $values): void
    {
        DB::table('users')->where('id', $user->getId())->update($values);
        EntityManager::clear();
    }

    private function column(User $user, string $column): mixed
    {
        return DB::table('users')->where('id', $user->getId())->value($column);
    }

    private function rows(string $table, User $user): int
    {
        return DB::table($table)->where('user_id', $user->getId())->count();
    }
}
