<?php
namespace App\Services\Auth;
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

use App\libs\Auth\Models\TwoFactorAuditLog;
use App\libs\Auth\Models\UserTrustedDevice;
use Auth\Repositories\IUserRepository;
use Auth\Repositories\IUserTrustedDeviceRepository;
use Auth\User;
use DateTime;
use DateInterval;
use DateTimeZone;
use Illuminate\Support\Facades\Log;
use models\exceptions\EntityNotFoundException;
use Utils\IPHelper;
use libs\utils\ITransactionService;

/**
 * Class DeviceTrustService
 * @package App\Services\Auth
 */
final class DeviceTrustService implements IDeviceTrustService
{
    public function __construct(
        private readonly IUserTrustedDeviceRepository $repository,
        private readonly ITwoFactorAuditService $audit_service,
        private readonly ITransactionService $tx_service,
        private readonly IUserRepository $user_repository
    )
    {
    }

    public function generateDeviceIdentifier(string $token): string
    {
        return hash('sha256', $token);
    }

    public function trustDevice(User $user, string $userAgent, string $ipAddress): string
    {
        $rawToken = bin2hex(random_bytes(64));

        $lifetimeDays = (int) config('two_factor.device_trust_lifetime_days', 30);
        $now = new DateTime('now', new DateTimeZone('UTC'));
        $expiresAt = clone $now;
        $expiresAt->add(new DateInterval("P{$lifetimeDays}D"));

        $this->tx_service->transaction(function () use ($user, $rawToken, $userAgent, $ipAddress, $now, $expiresAt) {
            $device = new UserTrustedDevice();
            $device->setUser($this->loadUser($user));
            $device->setDeviceIdentifier($this->generateDeviceIdentifier($rawToken));
            $device->setDeviceName(substr($userAgent, 0, 255));
            $device->setIpAddress($ipAddress);
            $device->setUserAgent($userAgent);
            $device->setTrustedAt($now);
            $device->setExpiresAt($expiresAt);
            $device->setLastSeenAt(clone $now);
            $device->setIsRevoked(false);
            $this->repository->add($device, false);
        });

        $this->audit_service->log(
            $user,
            TwoFactorAuditLog::EventDeviceTrusted,
            $user->getTwoFactorMethod(),
            $ipAddress
        );

        return $rawToken;
    }

    public function isDeviceTrusted(User $user, ?string $cookieToken): bool
    {
        if (empty($cookieToken)) {
            return false;
        }

        $identifier = $this->generateDeviceIdentifier($cookieToken);
        $device = $this->repository->getByUserAndDeviceIdentifier($user, $identifier);

        if (!$device instanceof UserTrustedDevice || $device->isRevoked() || $device->isExpired()) {
            return false;
        }

        $device_id = $device->getId();
        return $this->tx_service->transaction(function () use ($device_id) {
            // checked again on every attempt: the device can be revoked, expire or be removed
            // between the read above and a retry
            $device = $this->repository->getById($device_id);
            if (!$device instanceof UserTrustedDevice || $device->isRevoked() || $device->isExpired()) {
                return false;
            }

            $device->setLastSeenAt(new DateTime('now', new DateTimeZone('UTC')));
            $this->repository->add($device, false);
            return true;
        });
    }

    public function getActiveTrustedDevices(User $user): array
    {
        return $this->repository->getActiveByUser($user);
    }

    public function revokeTrustedDevice(User $user, int $deviceId): UserTrustedDevice
    {
        // Scoped by owner: another user's device id is indistinguishable from a
        // missing one, so the caller cannot probe for ids that exist.
        $device = $this->repository->getByIdAndUser($deviceId, $user);
        if (!$device instanceof UserTrustedDevice) {
            throw new EntityNotFoundException('Trusted device not found.');
        }

        // Idempotent: a device that no longer bypasses the challenge has nothing
        // to revoke, and logging it again would only add noise to the audit trail.
        if ($device->isRevoked() || $device->isExpired()) {
            return $device;
        }

        [$device, $revoked] = $this->tx_service->transaction(function () use ($deviceId) {
            $device = $this->loadDevice($deviceId);
            // checked again on every attempt: another request can revoke it before a retry
            if ($device->isRevoked() || $device->isExpired()) {
                return [$device, false];
            }

            $device->setIsRevoked(true);
            $this->repository->add($device, false);
            return [$device, true];
        });

        if ($revoked) {
            $this->logDeviceRevoked($user, $device);
        }

        return $device;
    }

    public function removeTrustedDevices(User $user): array
    {
        $devices = $this->tx_service->transaction(function () use ($user) {
            return $this->repository->revokeAllActiveForUser($user);
        });

        foreach ($devices as $device) {
            $this->logDeviceRevoked($user, $device);
        }

        return $devices;
    }

    /**
     * Best-effort, after the revocation is committed: an audit failure must not
     * 500 a request whose device is already revoked, and audit_service->log()
     * opens its own transaction: nested inside ours, its failure would roll ours
     * back (see RecoveryCodeService::enableTwoFactorAndGenerateCodes()).
     */
    private function logDeviceRevoked(User $user, UserTrustedDevice $device): void
    {
        try {
            $this->audit_service->log(
                $user,
                TwoFactorAuditLog::EventDeviceRevoked,
                $user->getTwoFactorMethod(),
                IPHelper::getUserIp(),
                ['device_id' => $device->getId()]
            );
        } catch (\Throwable $ex) {
            Log::warning($ex);
        }
    }

    /**
     * The entity the current EntityManager manages for a user received from the caller. A transaction
     * that is retried runs on a new EntityManager, which does not know the caller's instance.
     * @param User $user
     * @return User
     * @throws EntityNotFoundException
     */
    private function loadUser(User $user): User
    {
        $managed = $this->user_repository->getById($user->getId());
        if (!$managed instanceof User)
            throw new EntityNotFoundException('User not found.');
        return $managed;
    }

    private function loadDevice(int $deviceId): UserTrustedDevice
    {
        $device = $this->repository->getById($deviceId);
        if (!$device instanceof UserTrustedDevice)
            throw new EntityNotFoundException('Trusted device not found.');
        return $device;
    }
}
