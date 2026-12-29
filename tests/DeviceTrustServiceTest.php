<?php
namespace Tests;
/**
 * Copyright 2025 OpenStack Foundation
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

use Auth\Repositories\IUserRepository;
use App\libs\Auth\Models\TwoFactorAuditLog;
use App\libs\Auth\Models\UserTrustedDevice;
use App\Services\Auth\DeviceTrustService;
use App\Services\Auth\ITwoFactorAuditService;
use Auth\Repositories\IUserTrustedDeviceRepository;
use Auth\User;
use DateTime;
use DateInterval;
use DateTimeZone;
use Mockery;
use models\exceptions\EntityNotFoundException;
use libs\utils\ITransactionService;

/**
 * Class DeviceTrustServiceTest
 * @package Tests
 */
final class DeviceTrustServiceTest extends BrowserKitTestCase
{
    private DeviceTrustService $service;

    /** @var \Mockery\MockInterface&IUserTrustedDeviceRepository */
    private $repo;

    /** @var \Mockery\MockInterface&ITwoFactorAuditService */
    private $audit_service;

    /** @var \Mockery\MockInterface&ITransactionService */
    private $tx_service;

    /** @var \Mockery\MockInterface&IUserRepository */
    private $user_repo;

    public function setUp(): void
    {
        parent::setUp();
        $this->repo = Mockery::mock(IUserTrustedDeviceRepository::class);
        $this->user_repo = Mockery::mock(IUserRepository::class);
        $this->audit_service = Mockery::mock(ITwoFactorAuditService::class);
        $this->audit_service->shouldReceive('log')->byDefault();
        $this->tx_service = Mockery::mock(ITransactionService::class);
        $this->tx_service->shouldReceive('transaction')->andReturnUsing(fn($cb) => $cb())->byDefault();
        $this->service = new DeviceTrustService($this->repo, $this->audit_service, $this->tx_service, $this->user_repo);
    }

    public function tearDown(): void
    {
        parent::tearDown();
        Mockery::close();
    }

    // -------------------------------------------------------------------------
    // isDeviceTrusted
    // -------------------------------------------------------------------------

    public function testIsDeviceTrustedNullCookie(): void
    {
        $user = $this->makeUser();
        $user->shouldReceive('getTwoFactorMethod')->andReturn(User::MFAMethod_OTP);
        $this->repo->shouldNotReceive('getByUserAndDeviceIdentifier');

        $this->assertFalse($this->service->isDeviceTrusted($user, null));
    }

    public function testIsDeviceTrustedEmptyCookie(): void
    {
        $user = $this->makeUser();
        $user->shouldReceive('getTwoFactorMethod')->andReturn(User::MFAMethod_OTP);
        $this->repo->shouldNotReceive('getByUserAndDeviceIdentifier');

        $this->assertFalse($this->service->isDeviceTrusted($user, ''));
    }

    public function testIsDeviceTrustedWrongCookie(): void
    {
        $user = $this->makeUser();
        $user->shouldReceive('getTwoFactorMethod')->andReturn(User::MFAMethod_OTP);
        $this->repo
            ->shouldReceive('getByUserAndDeviceIdentifier')
            ->once()
            ->andReturn(null);

        $this->assertFalse($this->service->isDeviceTrusted($user, 'unknowntoken'));
    }

    public function testIsDeviceTrustedRevokedDevice(): void
    {
        $user = $this->makeUser();
        $user->shouldReceive('getTwoFactorMethod')->andReturn(User::MFAMethod_OTP);

        $device = $this->makeDevice(expired: false, revoked: true);

        $this->repo
            ->shouldReceive('getByUserAndDeviceIdentifier')
            ->once()
            ->andReturn($device);

        $this->assertFalse($this->service->isDeviceTrusted($user, 'sometoken'));
    }

    public function testIsDeviceTrustedExpiredDevice(): void
    {
        $user = $this->makeUser();
        $user->shouldReceive('getTwoFactorMethod')->andReturn(User::MFAMethod_OTP);

        $device = $this->makeDevice(expired: true, revoked: false);

        $this->repo
            ->shouldReceive('getByUserAndDeviceIdentifier')
            ->once()
            ->andReturn($device);

        $this->assertFalse($this->service->isDeviceTrusted($user, 'sometoken'));
    }

    public function testIsDeviceTrustedValidDevice(): void
    {
        $user = $this->makeUser();
        $user->shouldReceive('getTwoFactorMethod')->andReturn(User::MFAMethod_OTP);

        $device = $this->makeDevice(expired: false, revoked: false);

        $this->repo
            ->shouldReceive('getByUserAndDeviceIdentifier')
            ->once()
            ->andReturn($device);
        $this->repo->shouldReceive('add')->once();

        $this->assertTrue($this->service->isDeviceTrusted($user, 'sometoken'));
    }

    public function testIsDeviceTrustedUpdatesLastSeenAt(): void
    {
        $user = $this->makeUser();
        $user->shouldReceive('getTwoFactorMethod')->andReturn(User::MFAMethod_OTP);

        $device = $this->makeDevice(expired: false, revoked: false);
        // set last_seen_at to a known old value so the update is detectable
        $oldDate = new DateTime('2000-01-01', new DateTimeZone('UTC'));
        $device->setLastSeenAt($oldDate);

        $this->repo
            ->shouldReceive('getByUserAndDeviceIdentifier')
            ->once()
            ->andReturn($device);
        $this->repo->shouldReceive('add')->once();

        $this->service->isDeviceTrusted($user, 'sometoken');

        $this->assertNotNull($device);
        $this->assertGreaterThan($oldDate, $device->getLastSeenAt());
    }

    // -------------------------------------------------------------------------
    // trustDevice
    // -------------------------------------------------------------------------

    public function testTrustDeviceReturnsToken(): void
    {
        $user = $this->makeUser();
        $user->shouldReceive('getTwoFactorMethod')->andReturn(User::MFAMethod_OTP);

        $this->repo->shouldReceive('add')->once();

        $token = $this->service->trustDevice($user, 'Mozilla/5.0', '127.0.0.1');

        $this->assertSame(128, strlen($token));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{128}$/', $token);
    }

    public function testTrustDeviceStoresHash(): void
    {
        $user = $this->makeUser();
        $user->shouldReceive('getTwoFactorMethod')->andReturn(User::MFAMethod_OTP);

        /** @var UserTrustedDevice|null $persistedDevice */
        $persistedDevice = null;

        $this->repo
            ->shouldReceive('add')
            ->once()
            ->withArgs(function ($device) use (&$persistedDevice) {
                $persistedDevice = $device;
                return true;
            });

        $rawToken = $this->service->trustDevice($user, 'Mozilla/5.0', '127.0.0.1');

        $this->assertNotNull($persistedDevice);
        $this->assertSame(hash('sha256', $rawToken), $persistedDevice->getDeviceIdentifier());
    }

    public function testTrustDeviceRawTokenNotStored(): void
    {
        $user = $this->makeUser();
        $user->shouldReceive('getTwoFactorMethod')->andReturn(User::MFAMethod_OTP);

        /** @var UserTrustedDevice|null $persistedDevice */
        $persistedDevice = null;

        $this->repo
            ->shouldReceive('add')
            ->once()
            ->withArgs(function ($device) use (&$persistedDevice) {
                $persistedDevice = $device;
                return true;
            });

        $rawToken = $this->service->trustDevice($user, 'Mozilla/5.0', '127.0.0.1');

        $this->assertNotNull($persistedDevice);
        $this->assertNotSame($rawToken, $persistedDevice->getDeviceIdentifier());
    }

    public function testTrustDeviceCreatesExactlyOneRecord(): void
    {
        $user = $this->makeUser();
        $user->shouldReceive('getTwoFactorMethod')->andReturn(User::MFAMethod_OTP);

        $this->repo->shouldReceive('add')->once();

        $this->service->trustDevice($user, 'Mozilla/5.0', '127.0.0.1');
    }

    public function testTrustDeviceEmitsDeviceTrustedAuditEvent(): void
    {
        $user = $this->makeUser();
        $user->shouldReceive('getTwoFactorMethod')->andReturn(User::MFAMethod_OTP);

        $this->repo->shouldReceive('add')->once();

        $this->audit_service
            ->shouldReceive('log')
            ->once()
            ->with($user, \App\libs\Auth\Models\TwoFactorAuditLog::EventDeviceTrusted, User::MFAMethod_OTP, '127.0.0.1');

        $this->service->trustDevice($user, 'Mozilla/5.0', '127.0.0.1');
    }

    public function testTrustDeviceSetsExpiresAtFromConfig(): void
    {
        $user = $this->makeUser();
        $user->shouldReceive('getTwoFactorMethod')->andReturn(User::MFAMethod_OTP);

        /** @var UserTrustedDevice|null $persistedDevice */
        $persistedDevice = null;

        $this->repo
            ->shouldReceive('add')
            ->once()
            ->withArgs(function ($device) use (&$persistedDevice) {
                $persistedDevice = $device;
                return true;
            });

        $this->service->trustDevice($user, 'Mozilla/5.0', '127.0.0.1');

        $this->assertNotNull($persistedDevice);

        $lifetimeDays = (int) config('two_factor.device_trust_lifetime_days', 30);
        $diff = $persistedDevice->getTrustedAt()->diff($persistedDevice->getExpiresAt());
        $this->assertSame($lifetimeDays, $diff->days);
    }

    // -------------------------------------------------------------------------
    // removeTrustedDevices
    // -------------------------------------------------------------------------

    public function testRemoveTrustedDevicesRevokesEveryActiveDeviceAndLogsOneEventEach(): void
    {
        $user = $this->makeUser();
        $user->shouldReceive('getTwoFactorMethod')->andReturn(User::MFAMethod_OTP);

        $devices = [
            $this->makeDevice(expired: false, revoked: false),
            $this->makeDevice(expired: false, revoked: false),
        ];

        $this->repo
            ->shouldReceive('revokeAllActiveForUser')
            ->once()
            ->with($user)
            ->andReturnUsing(function () use ($devices) {
                foreach ($devices as $device) {
                    $device->setIsRevoked(true);
                }
                return $devices;
            });

        $this->audit_service
            ->shouldReceive('log')
            ->twice()
            ->with($user, TwoFactorAuditLog::EventDeviceRevoked, User::MFAMethod_OTP, Mockery::type('string'), Mockery::type('array'));

        $revoked = $this->service->removeTrustedDevices($user);

        $this->assertSame($devices, $revoked);
        foreach ($devices as $device) {
            $this->assertTrue($device->isRevoked());
        }
    }

    public function testRemoveTrustedDevicesWithoutActiveDevicesLogsNothing(): void
    {
        $user = $this->makeUser();

        $this->repo->shouldReceive('revokeAllActiveForUser')->once()->with($user)->andReturn([]);
        $this->audit_service->shouldNotReceive('log');

        $this->assertSame([], $this->service->removeTrustedDevices($user));
    }

    public function testRemoveTrustedDevicesSurvivesAuditFailure(): void
    {
        $user = $this->makeUser();
        $user->shouldReceive('getTwoFactorMethod')->andReturn(User::MFAMethod_OTP);

        $device = $this->makeDevice(expired: false, revoked: false);
        $this->repo->shouldReceive('revokeAllActiveForUser')->once()->andReturnUsing(function () use ($device) {
            $device->setIsRevoked(true);
            return [$device];
        });
        $this->audit_service->shouldReceive('log')->once()->andThrow(new \RuntimeException('audit down'));

        $revoked = $this->service->removeTrustedDevices($user);

        $this->assertCount(1, $revoked);
        $this->assertTrue($device->isRevoked(), 'an audit failure must not undo or block the revocation');
    }

    // -------------------------------------------------------------------------
    // revokeTrustedDevice
    // -------------------------------------------------------------------------

    public function testRevokeTrustedDeviceRevokesAndLogsOnce(): void
    {
        $user = $this->makeUser();
        $user->shouldReceive('getTwoFactorMethod')->andReturn(User::MFAMethod_OTP);

        $device = $this->makeDevice(expired: false, revoked: false);
        $this->repo->shouldReceive('getByIdAndUser')->once()->with(42, $user)->andReturn($device);
        $this->repo->shouldReceive('add')->once()->with($device, false);

        $this->audit_service
            ->shouldReceive('log')
            ->once()
            ->with($user, TwoFactorAuditLog::EventDeviceRevoked, User::MFAMethod_OTP, Mockery::type('string'), Mockery::type('array'));

        $this->assertSame($device, $this->service->revokeTrustedDevice($user, 42));
        $this->assertTrue($device->isRevoked());
    }

    public function testRevokeTrustedDeviceThrowsWhenNotOwnedOrMissing(): void
    {
        $user = $this->makeUser();

        $this->repo->shouldReceive('getByIdAndUser')->once()->with(42, $user)->andReturn(null);
        $this->repo->shouldNotReceive('add');
        $this->audit_service->shouldNotReceive('log');

        $this->expectException(EntityNotFoundException::class);
        $this->service->revokeTrustedDevice($user, 42);
    }

    public function testRevokeAlreadyRevokedDeviceIsNoOp(): void
    {
        $user = $this->makeUser();

        $device = $this->makeDevice(expired: false, revoked: true);
        $this->repo->shouldReceive('getByIdAndUser')->once()->andReturn($device);
        $this->repo->shouldNotReceive('add');
        $this->audit_service->shouldNotReceive('log');

        $this->assertSame($device, $this->service->revokeTrustedDevice($user, 42));
    }

    public function testRevokeExpiredDeviceIsNoOp(): void
    {
        $user = $this->makeUser();

        $device = $this->makeDevice(expired: true, revoked: false);
        $this->repo->shouldReceive('getByIdAndUser')->once()->andReturn($device);
        $this->repo->shouldNotReceive('add');
        $this->audit_service->shouldNotReceive('log');

        $this->service->revokeTrustedDevice($user, 42);

        $this->assertFalse($device->isRevoked(), 'an expired device is left as is');
    }

    // -------------------------------------------------------------------------
    // generateDeviceIdentifier
    // -------------------------------------------------------------------------

    public function testGenerateDeviceIdentifierReturnsSha256(): void
    {
        $token = 'test_token_value';
        $expected = hash('sha256', $token);

        $this->assertSame($expected, $this->service->generateDeviceIdentifier($token));
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /** A user the repository finds again: the service loads it inside its transactions. */
    private function makeUser(): \Mockery\MockInterface
    {
        $user = Mockery::mock(User::class);
        $user->shouldReceive('getId')->andReturn(1);
        $this->user_repo->shouldReceive('getById')->with(1)->andReturn($user)->byDefault();
        return $user;
    }

    private function makeDevice(bool $expired, bool $revoked): UserTrustedDevice
    {
        $device = new UserTrustedDevice();

        $now = new DateTime('now', new DateTimeZone('UTC'));

        if ($expired) {
            $expiresAt = clone $now;
            $expiresAt->sub(new DateInterval('P1D')); // 1 day in the past
        } else {
            $expiresAt = clone $now;
            $expiresAt->add(new DateInterval('P30D')); // 30 days in the future
        }

        $device->setExpiresAt($expiresAt);
        $device->setIsRevoked($revoked);
        $device->setDeviceIdentifier($this->service->generateDeviceIdentifier('sometoken'));
        $device->setIpAddress('127.0.0.1');
        $device->setTrustedAt($now);
        $device->setLastSeenAt(clone $now);

        // the service loads the device again inside its transaction
        $this->repo->shouldReceive('getById')->andReturn($device)->byDefault();
        return $device;
    }
}
