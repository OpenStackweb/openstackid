<?php namespace Services\OpenId;
/**
 * Copyright 2016 OpenStack Foundation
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
use App\Events\UserPasswordResetSuccessful;
use App\Jobs\AddUserAction;
use App\Jobs\RevokeUserGrantsOnAdminRequest;
use App\Jobs\RevokeUserGrantsOnSessionRevocation;
use App\Jobs\RevokeUserGrantsOnUserLocked;
use App\Jobs\PublishUserDeleted;
use App\Jobs\PublishUserUpdated;
use App\libs\Auth\Factories\UserFactory;
use App\libs\Auth\Models\TwoFactorAuditLog;
use App\libs\Auth\Repositories\IGroupRepository;
use App\libs\Utils\FileSystem\FileNameSanitizer;
use App\Mail\MonitoredSecurityGroupNotificationEmail;
use App\Services\AbstractService;
use App\Services\Auth\IRecoveryCodeService;
use App\Services\Auth\ITwoFactorAuditService;
use App\Services\Auth\ITwoFactorRateLimitService;
use App\Services\Auth\IUserIdentifierGeneratorService;
use Auth\Exceptions\TwoFactorRateLimitedException;
use Auth\Group;
use Auth\IUserNameGeneratorService;
use Auth\Repositories\IUserRepository;
use Auth\User;
use Auth\UserSessionsInvalidation;
use Doctrine\Common\Collections\ArrayCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use models\exceptions\EntityNotFoundException;
use models\exceptions\ValidationException;
use models\utils\IEntity;
use OAuth2\IResourceServerContext;
use OAuth2\Models\IClient;
use OAuth2\Repositories\IClientRepository;
use OpenId\Services\IUserService;
use libs\utils\ITransactionService;
use Utils\IPHelper;
use Utils\Services\ICacheService;
use Utils\Services\ILogService;
use Utils\Services\IServerConfigurationService;

/**
 * Class UserService
 * @package Services\OpenId
 */
final class UserService extends AbstractService implements IUserService
{

    /**
     * @var IUserRepository
     */
    private $repository;
    /**
     * @var ILogService
     */
    private $log_service;

    /**
     * @var IUserNameGeneratorService
     */
    private $user_name_generator;

    /**
     * @var IServerConfigurationService
     */
    private $configuration_service;

    /**
     * @var IGroupRepository
     */
    private $group_repository;

    /**
     * @var IClientRepository
     */
    private $client_repository;

    /**
     * @var IResourceServerContext
     */
    private $server_ctx;

    /**
     * @var ITwoFactorRateLimitService
     */
    private $rate_limit_service;

    /**
     * @var ICacheService
     */
    private $cache_service;

    /**
     * @var IUserIdentifierGeneratorService
     */
    private $identifier_service;

    /**
     * @var IRecoveryCodeService
     */
    private $recovery_code_service;

    /**
     * @var ITwoFactorAuditService
     */
    private $two_factor_audit_service;

    /**
     * UserService constructor.
     * @param IUserRepository $repository
     * @param IGroupRepository $group_repository
     * @param IUserNameGeneratorService $user_name_generator
     * @param ITransactionService $tx_service
     * @param IServerConfigurationService $configuration_service
     * @param ILogService $log_service
     * @param IResourceServerContext $server_ctx
     * @param IUserIdentifierGeneratorService $identifier_service
     * @param IClientRepository $client_repository
     * @param IRecoveryCodeService $recovery_code_service
     * @param ITwoFactorAuditService $two_factor_audit_service
     * @param ITwoFactorRateLimitService $rate_limit_service
     */
    public function __construct
    (
        IUserRepository $repository,
        IGroupRepository $group_repository,
        IUserNameGeneratorService $user_name_generator,
        ITransactionService $tx_service,
        IServerConfigurationService $configuration_service,
        ILogService $log_service,
        IResourceServerContext $server_ctx,
        IUserIdentifierGeneratorService $identifier_service,
        IClientRepository $client_repository,
        IRecoveryCodeService $recovery_code_service,
        ITwoFactorAuditService $two_factor_audit_service,
        ITwoFactorRateLimitService $rate_limit_service,
        ICacheService $cache_service
    )
    {
        parent::__construct($tx_service);
        $this->cache_service = $cache_service;
        $this->rate_limit_service = $rate_limit_service;
        $this->recovery_code_service = $recovery_code_service;
        $this->two_factor_audit_service = $two_factor_audit_service;
        $this->repository = $repository;
        $this->group_repository = $group_repository;
        $this->user_name_generator = $user_name_generator;
        $this->configuration_service = $configuration_service;
        $this->log_service = $log_service;
        $this->server_ctx = $server_ctx;
        $this->identifier_service = $identifier_service;
        $this->client_repository = $client_repository;
    }

    private function addUserCRUDAction(User $user, $payload, string $action_type = "CREATE") {
        $payload_json = json_encode($payload);
        $current_user_id = $this->server_ctx->getCurrentUserId();

        if (!is_null($current_user_id)) {
            $action = "{$action_type} USER BY USER {$this->server_ctx->getCurrentUserEmail()} ({$current_user_id}): {$payload_json}";
            AddUserAction::dispatch($user->getId(), IPHelper::getUserIp(), $action);
            return;
        }

        //check if it's a service app
        $app_type = $this->server_ctx->getApplicationType();
        if (!empty($app_type) && $app_type == IClient::ApplicationType_Service) {
            $action = "{$action_type} USER BY SERVICE {$this->server_ctx->getCurrentClientId()}: {$payload_json}";
            AddUserAction::dispatch($user->getId(), IPHelper::getUserIp(), $action);
            return;
        }

        $action = "{$action_type} USER: {$payload_json}";
        AddUserAction::dispatch($user->getId(), IPHelper::getUserIp(), $action);
        return;
    }

    /**
     * @param int $user_id
     * @return User
     * @throws EntityNotFoundException
     */
    public function updateLastLoginDate(int $user_id): User
    {
        return $this->tx_service->transaction(function () use ($user_id) {
            $user = $this->repository->getById($user_id);
            if (is_null($user) || !$user instanceof User) throw new EntityNotFoundException();
            $user->updateLastLoginDate();
            return $user;
        });
    }

    /**
     * @param int $user_id
     * @return User
     * @throws EntityNotFoundException
     */
    public function updateFailedLoginAttempts(int $user_id): User
    {
        return $this->tx_service->transaction(function () use ($user_id) {
            // parallel failed attempts queue on the row lock, and each one adds 1 to the stored counter
            $user = $this->repository->getByIdExclusiveLock($user_id);
            if (!$user instanceof User) throw new EntityNotFoundException();
            // an attempt that was in flight when a parallel one locked the account: a locked account is not
            // counted, the same as when it is rejected before the password check
            if (!$user->isActive()) return $user;
            $attempts = $user->updateLoginFailedAttempt();
            // after the commit, so a retried transaction does not repeat it
            $this->tx_service->afterCommit(function () use ($user_id, $attempts) {
                AddUserAction::dispatch($user_id, IPHelper::getUserIp(), sprintf("Login failed attempt (%s).", $attempts));
            });
            return $user;
        });
    }

    /**
     * @param int $user_id
     * @return User
     * @throws EntityNotFoundException
     */
    public function lockUser(int $user_id): User
    {
        $user = $this->tx_service->transaction(fn() => $this->lockUnderRowLock($user_id));

        // the automatic lock runs inside the transaction of its caller, where the transaction above commits
        // nothing: the cutoff waits for the outermost commit, so a cache that is down cannot roll the lock back
        // (the failure is then logged). With no outer transaction it runs now and the failure reaches the caller.
        $this->tx_service->afterCommit(fn() => $this->moveLogoutCutoff($user));

        return $user;
    }

    /**
     * @param int $user_id
     * @return User
     * @throws EntityNotFoundException
     */
    public function lockUserAndRevokeTokens(int $user_id): User
    {
        $user = $this->tx_service->transaction(function () use ($user_id) {
            $user = $this->lockUnderRowLock($user_id);
            // the instant of the lock is taken here, under the lock of the row: the revocation job, its fallback,
            // the refresh and the code exchange all read it from the user
            $user->markTokensRevoked();
            return $user;
        });

        $this->moveLogoutCutoffAndRevokeGrants($user);

        return $user;
    }

    /**
     * Locks the account. It must run inside a transaction.
     * @param int $user_id
     * @return User
     * @throws EntityNotFoundException
     */
    private function lockUnderRowLock(int $user_id): User
    {
        // under the lock of the user: an issuance of tokens running now commits before the lock does,
        // so a revocation that follows sees its tokens (see IUserRepository::getByIdExclusiveLock)
        $user = $this->repository->getByIdExclusiveLock($user_id);
        if (!$user instanceof User) throw new EntityNotFoundException();
        $user->lock();
        $action = 'User Locked.';
        $current_user = Auth::user();
        if ($current_user instanceof User) {
            $action = sprintf
            (
                "User Locked by user  %s (%s)",
                $current_user->getEmail(),
                $current_user->getId()
            );
        }
        // after the commit, so a retried transaction does not repeat it
        $this->tx_service->afterCommit(function () use ($user_id, $action) {
            AddUserAction::dispatch($user_id, IPHelper::getUserIp(), $action);
        });
        return $user;
    }

    /**
     * Moves the logout cutoff of the id_tokens, once the lock is committed. A failure is not swallowed: an
     * id_token_hint minted before the lock could still restore a session.
     * (the web sessions opened before the lock are ended by the epoch written in the lock itself)
     * @param User $user
     * @return void
     */
    private function moveLogoutCutoff(User $user): void
    {
        try {
            UserSessionsInvalidation::markLoggedOut($this->cache_service, $user->getId());
        } catch (\Throwable $ex) {
            Log::error(sprintf("UserService::moveLogoutCutoff could not move the logout cutoff of user %s: %s", $user->getId(), $ex->getMessage()));
            throw $ex;
        }
    }

    /**
     * What follows an administrative lock once it is committed: the logout cutoff of the id_tokens and the
     * revocation of the tokens. Neither may keep the other from running: the cutoff is written to the cache,
     * and a cache that is down must not leave the account inactive with its tokens in place. A failure of the
     * cutoff reaches the caller once the revocation was attempted.
     * @param User $user
     * @return void
     */
    private function moveLogoutCutoffAndRevokeGrants(User $user): void
    {
        try {
            $this->moveLogoutCutoff($user);
        } finally {
            $this->revokeGrantsOnLock($user);
        }
    }

    /**
     * Revokes the tokens of a user the administrator just locked (the lock is committed). It is queued, so
     * the worker retries a failed revocation. The lock cannot be taken back and nothing would retry the
     * push, so if the queue does not accept the job it runs here and now. That covers a push that fails
     * once. If the broker stays down this fails too, because revoking a refresh token queues an
     * AddUserAction: the error reaches the caller, the refresh grant still rejects the owner, and the access
     * tokens last until they expire or an administrator runs Revoke All Tokens once the broker is back.
     * @param User $user
     * @return void
     */
    private function revokeGrantsOnLock(User $user): void
    {
        $admin = Auth::user();
        $actor_id = $admin instanceof User ? $admin->getId() : null;
        try {
            RevokeUserGrantsOnUserLocked::dispatch($user, $actor_id);
        } catch (\Throwable $ex) {
            Log::error(sprintf("UserService::revokeGrantsOnLock could not queue the revocation for user %s: %s", $user->getId(), $ex->getMessage()));
            // not dispatchSync(): for a job that is queued it goes through the queue again
            Bus::dispatchNow(new RevokeUserGrantsOnUserLocked($user, $actor_id));
        }
    }

    /**
     * @param int $user_id
     * @return void
     * @throws EntityNotFoundException
     */
    public function unlockUser(int $user_id): User
    {
        return $this->tx_service->transaction(function () use ($user_id) {
            $user = $this->repository->getById($user_id);
            if (!$user instanceof User) throw new EntityNotFoundException();
            return $user->unlock();
        });
    }

    /**
     * @param int $user_id
     * @param bool $show_pic
     * @param bool $show_full_name
     * @param bool $show_email
     * @param string $identifier
     * @return User
     * @throws EntityNotFoundException
     * @throws ValidationException
     */
    public function saveProfileInfo($user_id, $show_pic, $show_full_name, $show_email, $identifier): User
    {

        return $this->tx_service->transaction(function () use ($user_id, $show_pic, $show_full_name, $show_email, $identifier) {
            $user = $this->repository->getById($user_id);
            if (is_null($user) || !$user instanceof User) throw new EntityNotFoundException();

            $former_user = $this->repository->getByIdentifier($identifier);

            if (!is_null($former_user) && $former_user->getId() != $user_id) {
                throw new ValidationException("there is already another user with that openid identifier");
            }

            $user->setPublicProfileShowPhoto($show_pic);
            $user->setPublicProfileShowFullname($show_full_name);
            $user->setPublicProfileShowEmail($show_email);
            $user->setIdentifier($identifier);

            return $user;
        });
    }

    /**
     * @param array $payload
     * @return IEntity
     * @throws ValidationException
     * @throws EntityNotFoundException
     */
    public function create(array $payload): IEntity
    {
        $user = $this->tx_service->transaction(function () use ($payload) {
            if (isset($payload["email"])) {
                $former_user = $this->repository->getByEmailOrName(trim($payload["email"]));
                if (!is_null($former_user))
                    throw new ValidationException(sprintf("email %s already belongs to another user", $payload["email"]));
            }

            if (isset($payload["identifier"]) && !empty($payload["identifier"])) {
                $former_user = $this->repository->getByIdentifier(trim($payload["identifier"]));
                if (!is_null($former_user))
                    throw new ValidationException(sprintf("identifier %s already belongs to another user", $payload["identifier"]));
            }

            $user = UserFactory::build($payload);

            if (isset($payload['groups'])) {
                foreach ($payload['groups'] as $group_id) {
                    $group = $this->group_repository->getById($group_id);
                    if (is_null($group))
                        throw new EntityNotFoundException("group not found");
                    $user->addToGroup($group);
                }
            }
            $this->identifier_service->generateIdentifier($user);
            $this->repository->add($user);

            return $user;
        });

        $this->addUserCRUDAction($user, $payload);

        return $user;
    }

    /**
     * Checks the current password of a password change against the password_confirm limit of the
     * acting user, the same budget 2fa/disable and recovery-codes/regenerate spend (SDS
     * idp-mfa.md section 4.12), so the password cannot be guessed through the user update. The
     * budget is keyed by the acting user resolved by update() and not by Auth::id(): it is also
     * set on the OAuth2 route, where there is no session. The reserve / refund rules live in
     * ITwoFactorRateLimitService::confirmPassword().
     * @param User $user user to update
     * @param User|null $current_user acting user, null for the console / service accounts (not throttled)
     * @param array $payload
     * @throws ValidationException
     * @throws TwoFactorRateLimitedException
     */
    private function checkCurrentPassword(User $user, ?User $current_user, array $payload): void
    {
        $this->rate_limit_service->confirmPassword(
            $user,
            !is_null($current_user) ? (int)$current_user->getId() : null,
            $payload['current_password'] ?? null,
            'current_password is needed to update user password.'
        );
    }

    /**
     * @param int $id
     * @param array $payload
     * @return IEntity
     * @throws ValidationException
     * @throws EntityNotFoundException
     */
    public function update(int $id, array $payload): IEntity
    {
        $password_changed = false;
        $own_session = false;
        $email_changed = false;
        $two_factor_change = null;
        $acting_admin = null;
        $deactivated = false;

        $user = $this->tx_service->transaction(function () use ($id, $payload, &$password_changed, &$own_session, &$email_changed, &$two_factor_change, &$acting_admin, &$deactivated) {

            // under the lock of the user, as lockUser: a deactivation must not interleave with an issuance of tokens
            $user = $this->repository->getByIdExclusiveLock($id);

            if (!$user instanceof User)
                throw new EntityNotFoundException("User not found.");

            $former_email = $user->getEmail();
            $former_password = $user->getPassword();
            $former_active = $user->isActive();
            $current_user = !empty($this->server_ctx->getCurrentUserId()) ? $this->repository->getById($this->server_ctx->getCurrentUserId()) : Auth::user();
            // the session to rotate on a password change is the signed-in user's own: an
            // administrator who sets another user's password keeps (and must keep using) theirs
            $own_session = !is_null($current_user) && $current_user->getId() == $user->getId();
            $should_ask_4_cur_password_validation = !(!is_null($current_user) &&
                    $user->getId() != $current_user->getId() && // is not the same user as current user
                    ($current_user->isAdmin() || $current_user->isSuperAdmin()) && // current user should be admin
                    (!$user->isAdmin() && !$user->isSuperAdmin())) // user to update is not admin
                && $user->hasPasswordSet();

            if ($should_ask_4_cur_password_validation) {
                if (isset($payload["password"]) && !empty($payload["password"])) {
                    // changing password
                    $this->checkCurrentPassword($user, $current_user, $payload);
                }
            }

            if (isset($payload["email"]) && !empty($payload["email"])) {
                $former_user = $this->repository->getByEmailOrName(trim($payload["email"]));
                if (!is_null($former_user) && $former_user->getId() != $id)
                    throw new ValidationException(sprintf("email %s already belongs to another user", $payload["email"]));
            }

            if (isset($payload["identifier"]) && !empty($payload["identifier"])) {
                $former_user = $this->repository->getByIdentifier(trim($payload["identifier"]));
                if (!is_null($former_user) && $former_user->getId() != $id)
                    throw new ValidationException(sprintf("identifier %s already belongs to another user", $payload["identifier"]));
            }

            $user = UserFactory::populate($user, $payload);

            if (isset($payload['groups'])) {
                // update groups
                // Get current groups
                $current_groups = $user->getGroups();

                $new_groups = new ArrayCollection();

                foreach ($payload['groups'] as $group_id) {
                    $group = $this->group_repository->getById($group_id);
                    if (!$group instanceof Group) {
                        throw new EntityNotFoundException("Group not found.");
                    }
                    $new_groups->add($group);
                }

                // Remove groups not in the new list
                foreach ($current_groups as $group) {
                    if (!$new_groups->contains($group)) {
                        $user->removeFromGroup($group);
                    }
                }

                // Add new groups not already in current
                foreach ($new_groups as $group) {
                    if (!$current_groups->contains($group)) {
                        $user->addToGroup($group);
                    }
                }
            }

            // 2FA is managed here and not in UserFactory::populate: it needs the acting user.
            // Only an administrator (administrators / super-admins) editing ANOTHER user may change
            // it, and only when the value differs from the stored one (the admin form sends the key
            // only when the admin changed the box; other API clients may still send it on every
            // save). A server admin of the route (openid-server-admins) who is not an administrator
            // is refused when the key would change something, instead of getting a success that
            // silently ignored it. On one's own record, including PUT /users/me, the key is
            // ignored: turning 2FA off needs the password and goes through
            // POST /users/me/2fa/disable.
            if (isset($payload['two_factor_enabled'])
                && !is_null($current_user)
                && $current_user->getId() != $user->getId()) {
                $requested = boolval($payload['two_factor_enabled']);
                if ($requested !== $user->isTwoFactorEnabled()) {
                    if (!$current_user->isAdmin() && !$current_user->isSuperAdmin())
                        throw new ValidationException("Only an administrator can change the two-factor authentication of another user.");
                    // checked against the groups of this same update (the admin form sends
                    // them on every save) and inside the transaction: a refused change rolls
                    // the whole update back
                    // an enforced user is neither switched off (the enforcement does not depend on
                    // the stored flag) nor switched on: the flag would outlive the group
                    // membership and keep them enrolled after leaving it (SDS idp-mfa.md §3.6)
                    if ($user->isTwoFactorEnforcedByGroup())
                        throw new ValidationException($requested
                            ? "Two-factor authentication is already enforced by group membership."
                            : "Two-factor authentication is enforced by group membership and cannot be disabled.");
                    $two_factor_change = $requested;
                    $acting_admin = $current_user;
                }
            }

            if ($former_email != $user->getEmail()) {
                Log::warning(sprintf("UserService::update use id %s - email changed old %s - email new %s", $id, $former_email, $user->getEmail()));
                $user->clearEmailVerification();
                $email_changed = true;
            }

            if ($former_password != $user->getPassword()) {
                Log::warning(sprintf("UserService::update use id %s - password changed", $id));
                $password_changed = true;
            }

            if ($former_active && !$user->isActive()) {
                Log::warning(sprintf("UserService::update user id %s - deactivated", $id));
                $deactivated = true;
                // same as lockUser(): the instant is taken in this transaction, under the lock of the row
                $user->markTokensRevoked();
            }

            // enable2FA() runs after this transaction commits, so check its precondition here
            // (after populate and the email change, which may set or clear email verification):
            // a refused enable must roll back the whole update, like the group check above.
            if ($two_factor_change === true && !$user->isTwoFactorMethodEnabled(User::MFAMethod_OTP))
                throw new ValidationException("Two-factor authentication requires a verified email address.");

            return $user;
        });

        // deactivating the user (the "Active" checkbox of the edit user page) is an administrative lock:
        // revoke the tokens it holds, queued once the update is committed (the worker retries a failed revocation).
        // First of the after commit effects: one that fails must not skip it, the deactivation is already stored.
        // Its own failure reaches the caller at the end: the other effects are for changes already stored, which
        // a retry of the same payload would not see as changes.
        $lock_failure = null;
        if ($deactivated) {
            try {
                $this->moveLogoutCutoffAndRevokeGrants($user);
            } catch (\Throwable $ex) {
                Log::error($ex);
                $lock_failure = $ex;
            }
        }

        // the verification token and the email are generated once the new email is stored
        if ($email_changed) {
            // the email change is already committed, a failure queuing the verification email must not
            // skip the password change effects below
            try {
                Event::dispatch(new UserEmailUpdated($user->getId()));
            } catch (\Exception $ex) {
                Log::warning($ex);
            }
        }

        // The after commit work above (the drained spam re-classification and the verification email) runs
        // transactions of its own, and the transaction service clears the entity manager on any exception (it
        // replaces it when it was closed, or on a retryable failure, even one that succeeds on the retry). Their
        // failures are swallowed, but $user and $acting_admin would be left detached: the 2FA step below would
        // then persist the stale user as a new one (or not find it) after the profile change is already committed.
        // When the manager was neither cleared nor replaced this returns the same managed instances.
        $user = $this->repository->getById($user->getId());
        if (!is_null($acting_admin))
            $acting_admin = $this->repository->getById($acting_admin->getId());

        if ($password_changed) {
            // Session::regenerate() also rotates the CSRF token: PUT users/me returns the new
            // one (UserApiController::update) so the page can switch to it
            if ($own_session)
                Session::regenerate();
            Event::dispatch(new UserPasswordResetSuccessful($user->getId()));
        }

        // after the update transaction: the recovery code service runs its own (it locks the
        // users row and re-hydrates $user). Called inside the update, it would join the update
        // transaction, and a failure of the 2FA change would roll back the profile changes too.
        // Every business rule that could refuse the change was checked inside the update
        // transaction above, so only an infrastructure failure gets here; the profile
        // changes are committed by then, so they are still published and audited.
        try {
            if (!is_null($two_factor_change)) {
                if ($two_factor_change)
                    $this->recovery_code_service->enableTwoFactorForUser($user, User::MFAMethod_OTP, $acting_admin);
                else {
                    $this->recovery_code_service->disableTwoFactor($user, null, $acting_admin);
                    $this->auditTwoFactorDisabledByAdmin($user, $acting_admin);
                }
            }
        } finally {
            try {
                if (Config::get("queue.enable_message_broker", false) == true)
                    PublishUserUpdated::dispatch($user)->onConnection('message_broker');
            } catch (\Exception $ex) {
                Log::warning($ex);
            }

            $this->addUserCRUDAction($user, $payload, "UPDATE");
        }

        if (!is_null($lock_failure))
            throw $lock_failure;

        return $user;
    }

    /**
     * The recovery code service does not audit the enrollment change: the caller owns the event.
     * Best-effort, 2FA is already disabled and the update must not be reported as failed.
     * @param User $user
     * @param User $acting_admin
     */
    private function auditTwoFactorDisabledByAdmin(User $user, User $acting_admin): void
    {
        try {
            $this->two_factor_audit_service->log(
                $user,
                TwoFactorAuditLog::EventEnrollmentChanged,
                $user->getTwoFactorMethod(),
                IPHelper::getUserIp(),
                ['enabled' => false, 'actor_id' => $acting_admin->getId(), 'reason' => 'admin']
            );
        } catch (\Throwable $ex) {
            Log::warning($ex);
        }
    }

    /**
     * @param int $id
     * @throws ValidationException
     * @throws EntityNotFoundException
     */
    public function delete(int $id): void
    {
        $this->tx_service->transaction(function () use ($id) {
            $user = $this->repository->getById($id);
            if (is_null($user) || !$user instanceof User)
                throw new EntityNotFoundException("user not found");

            try {
                if (Config::get("queue.enable_message_broker", false) == true)
                    PublishUserDeleted::dispatch($user)->onConnection('message_broker');
            } catch (\Exception $ex) {
                Log::warning($ex);
            }

            $this->repository->delete($user);

        });
    }

    /**
     * @inheritDoc
     */
    public function updateProfilePhoto($user_id, UploadedFile $file, $max_file_size = 10485760): User
    {
        $user = $this->tx_service->transaction(function () use ($user_id, $file, $max_file_size) {

            Log::debug(sprintf("UserService::updateProfilePhoto user %s", $user_id));

            $allowed_extensions = ['png', 'jpg', 'jpeg'];

            $user = $this->repository->getById($user_id);
            if (!$user instanceof User)
                throw new EntityNotFoundException("User not found.");

            $fileName = $file->getClientOriginalName();
            $fileExt = $file->extension() ?? pathinfo($fileName, PATHINFO_EXTENSION);

            Log::debug(sprintf("UserService::updateProfilePhoto user %s fileName %s fileExt %s", $user_id, $fileName, $fileExt));

            if (!in_array($fileExt, $allowed_extensions)) {
                throw new ValidationException(sprintf("File does not has a valid extension (%s).", join(",", $allowed_extensions)));
            }

            if ($file->getSize() > $max_file_size) {
                throw new ValidationException(sprintf("File exceeds max_file_size (%s MB).", ($max_file_size / 1024) / 1024));
            }

            $storage = Storage::disk(Config::get("filesystems.cloud"));
            // normalize fileName
            $fileName = FileNameSanitizer::sanitize($fileName);
            // generate path
            $path = sprintf("%s/%s", User::getProfilePicFolder(), $user->getId());
            $index = 1;
            // create unique file name
            while($storage->exists(sprintf("%s/%s", $path, $fileName))){
                Log::debug(sprintf("UserService::updateProfilePhoto user %s file %s already exists", $user_id, $fileName));
                $fileName = sprintf("%s_%s", $index++, $fileName);
                Log::debug(sprintf("UserService::updateProfilePhoto user %s new file name %s", $user_id, $fileName));
            }

            Log::debug(sprintf("UserService::updateProfilePhoto user %s saving file to swift path %s fileName %s", $user_id, $path, $fileName));
            Storage::disk(Config::get("filesystems.cloud"))->putFileAs($path, $file, $fileName, 'public');

            $user->setPic($fileName);

            return $user;
        });

        try {
            if (Config::get("queue.enable_message_broker", false) == true)
                PublishUserUpdated::dispatch($user)->onConnection('message_broker');
        } catch (\Exception $ex) {
            Log::warning($ex);
        }

        return $user;
    }

    public function revokeAllGrantsOnSessionRevocation(int $user_id): void
    {
        $user = $this->tx_service->transaction(function () use ($user_id) {
            $user = $this->repository->getById($user_id);
            if (!$user instanceof User)
                throw new EntityNotFoundException("User not found.");

            $user->setRememberToken(\Illuminate\Support\Str::random(60));

            return $user;
        });

        RevokeUserGrantsOnSessionRevocation::dispatch($user)->afterResponse();
    }

    /**
     * @param int $user_id
     * @throws EntityNotFoundException
     */
    public function revokeAllGrantsOnAdminRequest(int $user_id): void
    {
        $user = $this->repository->getById($user_id);
        if (!$user instanceof User)
            throw new EntityNotFoundException("User not found.");

        $admin = Auth::user();
        // run in this process, not through a queue: the admin gets the answer once the grants are revoked
        // (and audited), and a failure reaches the caller
        Bus::dispatchNow(new RevokeUserGrantsOnAdminRequest($user, $admin instanceof User ? $admin : null));
    }

    public function notifyMonitoredSecurityGroupActivity
    (
        string $action,
        int $user_id,
        string $user_email,
        string $user_name,
        int $group_id,
        string $group_name,
        string $group_slug,
        string $action_by
    ): void
    {
       $watcher_groups = Config::get('audit.monitored_security_groups_set_activity_watchers', []);

        if (!count($watcher_groups)) {
            Log::warning("UserService::notifyMonitoredSecurityGroupActivity No monitored security groups set for activity watchers.");
            return;
        }

        $notified_users = [];
        foreach ($watcher_groups as $watcher_group_slug) {
            Log::debug(sprintf("UserService::notifyMonitoredSecurityGroupActivity processing %s", $watcher_group_slug));
            $group = $this->group_repository->getOneBySlug($watcher_group_slug);
            if(!$group instanceof Group) {
                Log::warning(sprintf("UserService::notifyMonitoredSecurityGroupActivity group %s not found", $watcher_group_slug));
                continue;
            }

            foreach($group->getUsers() as $user){
                if(in_array($user->getId(), $notified_users)){
                    continue;
                }
                $notified_users[] = $user->getId();

                Log::debug(sprintf("UserService::notifyMonitoredSecurityGroupActivity processing user %s", $user->getId()));
                Mail::queue
                (
                    new MonitoredSecurityGroupNotificationEmail
                    (
                        $user->getEmail(),
                        $action,
                        $action_by,
                        $user_id,
                        $user_email,
                        $user_name,
                        $group_id,
                        $group_name,
                        $group_slug
                    )
                );
            }
        }
    }
}