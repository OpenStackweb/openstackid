<?php
namespace Auth;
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

use App\Audit\AuditContext;
use models\exceptions\EntityNotFoundException;
use App\libs\OAuth2\Exceptions\ReloadSessionException;
use App\libs\OAuth2\Repositories\IOAuth2OTPRepository;
use App\Services\AbstractService;
use App\Services\Auth\IRememberedAccountsService;
use App\Services\Auth\IUserService as IAuthUserService;
use Auth\Exceptions\AuthenticationException;
use Auth\Exceptions\AuthenticationLockedUserLoginAttempt;
use Auth\Repositories\IUserRepository;
use Exception;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use jwe\compression_algorithms\CompressionAlgorithms_Registry;
use jwe\compression_algorithms\CompressionAlgorithmsNames;
use Models\OAuth2\Client;
use Models\OAuth2\OAuth2OTP;
use OAuth2\Exceptions\InvalidOTPException;
use OAuth2\Models\IClient;
use OAuth2\Models\SessionReloadHint;
use OAuth2\OAuth2Protocol;
use OAuth2\Services\IPrincipalService;
use OAuth2\Services\ISecurityContextService;
use OpenId\Services\IUserService;
use Services\IUserActionService;
use Strategies\MFA\IMFAChallengeStrategy;
use utils\Base64UrlRepresentation;
use libs\utils\ITransactionService;
use Utils\IPHelper;
use Utils\Services\IAuthService;
use Utils\Services\ICacheService;

/**
 * Class AuthService
 * @package Auth
 */
final class AuthService extends AbstractService implements IAuthService
{

    /**
     * TTL of the logout revocation markers. It must outlive any id_token an RP can
     * still hold: OAuth2.IdToken.Lifetime is admin configurable (1h by default) but
     * the admin form caps it at OAuth2Protocol::MaxIdTokenLifetime, so that cap is the TTL.
     * An id_token issued before that cap existed with a longer lifetime is not covered.
     */
    private const REVOCATION_MARKER_TTL = OAuth2Protocol::MaxIdTokenLifetime;

    /**
     * @var IPrincipalService
     */
    private $principal_service;
    /**
     * @var IUserService
     */
    private $user_service;
    /**
     * @var IUserActionService
     */
    private $user_action_service;
    /**
     * @var ICacheService
     */
    private $cache_service;

    /**
     * @var IUserRepository
     */
    private $user_repository;

    /**
     * @var IAuthUserService
     */
    private $auth_user_service;

    /**
     * @var IOAuth2OTPRepository
     */
    private $otp_repository;

    /**
     * @var ISecurityContextService
     */
    private $security_context_service;

    /**
     * @var IRememberedAccountsService|null
     */
    private $remembered_accounts_service;

    /**
     * AuthService constructor.
     * @param IUserRepository $user_repository
     * @param IOAuth2OTPRepository $otp_repository
     * @param IPrincipalService $principal_service
     * @param IUserService $user_service
     * @param IUserActionService $user_action_service
     * @param ICacheService $cache_service
     * @param IAuthUserService $auth_user_service
     * @param ISecurityContextService $security_context_service
     * @param ITransactionService $tx_service
     * @param IRememberedAccountsService|null $remembered_accounts_service
     */
    public function __construct
    (
        IUserRepository $user_repository,
        IOAuth2OTPRepository $otp_repository,
        IPrincipalService $principal_service,
        IUserService $user_service,
        IUserActionService $user_action_service,
        ICacheService $cache_service,
        IAuthUserService $auth_user_service,
        ISecurityContextService $security_context_service,
        ITransactionService $tx_service,
        ?IRememberedAccountsService $remembered_accounts_service = null
    ) {
        $this->remembered_accounts_service = $remembered_accounts_service;
        parent::__construct($tx_service);
        $this->user_repository = $user_repository;
        $this->principal_service = $principal_service;
        $this->user_service = $user_service;
        $this->user_action_service = $user_action_service;
        $this->cache_service = $cache_service;
        $this->auth_user_service = $auth_user_service;
        $this->otp_repository = $otp_repository;
        $this->security_context_service = $security_context_service;
    }

    /**
     * Whether a user is logged in, for the protocol endpoints that act on the session without the auth
     * middleware (OAuth2 authorization, OpenID 2.0): the session of a user that was locked
     * (deactivated) is ended, so the request goes to the login (which refuses locked users) or gets a
     * negative answer.
     * @return bool
     */
    public function isUserLogged()
    {
        if (!Auth::check())
            return false;

        $current_user = $this->getCurrentUser();
        if (is_null($current_user) || !$current_user->isActive()) {
            Log::warning
            (
                sprintf
                (
                    "AuthService::isUserLogged current user %s is not active, ending the session",
                    is_null($current_user) ? 'N/A' : $current_user->getId()
                )
            );
            $this->logout(false);
            return false;
        }

        return true;
    }

    /**
     * @return User|null
     */
    public function getCurrentUser(): ?User
    {
        return Auth::user();
    }

    /**
     * Finds the OTP by value/connection/username (TX-A), then validates
     * lifecycle / value / scope / audience (TX-B).
     *
     * The attempt counter holds failed submissions, and each one is counted
     * once, where it is decided: a value that matches no code, or a code that
     * can no longer be redeemed, counts against the user name's pending codes
     * (TX-A); a redeemable code that TX-B rejects counts against itself. A
     * submission that succeeds is not counted. The counts are committed on
     * their own, so they survive the rejection.
     *
     * @throws AuthenticationException
     * @throws InvalidOTPException
     */
    private function findAndValidateOTP(
        string $otp_value,
        string $user_name,
        string $otp_conn,
        ?string $otp_required_scopes,
        ?Client $client
    ): OAuth2OTP {
        $counted = false;

        // TX-A: it must not throw, that would roll the count back.
        $otp = $this->tx_service->transaction(function () use ($otp_value, $otp_conn, $user_name, $client, &$counted) {

            $counted = false;
            $otp = $this->otp_repository->getNotRedeemedByValueUserNameConnectionAndPurpose(
                $otp_value,
                $user_name,
                $otp_conn,
                OAuth2OTP::PurposePasswordless,
                $client
            );

            // a good code is returned as is: no lock and no count
            if (!is_null($otp) && $otp->isValid()) {
                return $otp;
            }

            $this->countFailedAttempt($otp_conn, $user_name, $client);
            $counted = true;
            return $otp;
        });

        if (is_null($otp)) {
            Log::warning(sprintf(
                "AuthService::findAndValidateOTP otp %s user %s grant not found",
                $otp_value,
                $user_name
            ));
            throw new AuthenticationException("Non existent single-use code.");
        }

        $otp_id = $otp->getId();

        // TX-B: lifecycle / value / scope / audience checks
        try {
            return $this->tx_service->transaction(function () use ($otp, $otp_value, $otp_required_scopes, $client) {

                if (!$otp->isAlive()) {
                    throw new AuthenticationException("Single-use code is expired.");
                }

                if (!$otp->isValid()) {
                    throw new AuthenticationException("Single-use code is not valid.");
                }

                if ($otp->getValue() != $otp_value) {
                    throw new AuthenticationException("Single-use code mismatch.");
                }

                if (!empty($otp_required_scopes) && !$otp->allowScope($otp_required_scopes)) {
                    throw new InvalidOTPException("Single-use code requested scopes escalates former scopes.");
                }

                if (
                    ($otp->hasClient() && is_null($client)) ||
                    ($otp->hasClient() && !is_null($client) && $client->getClientId() != $otp->getClient()->getClientId())
                ) {
                    throw new AuthenticationException("Single-use code audience mismatch.");
                }

                return $otp;
            });
        } catch (AuthenticationException | InvalidOTPException $ex) {
            if (!$counted) {
                // TX-B rolled back and the entity manager was cleared: the code is read again
                $this->tx_service->transaction(function () use ($otp_id) {
                    $rejected = $this->otp_repository->getById($otp_id);
                    if (is_null($rejected)) return;
                    $this->otp_repository->refreshExclusiveLock($rejected);
                    $rejected->logRedeemAttempt();
                });
            }
            throw $ex;
        }
    }

    /**
     * Counts a failed submission against every pending code of the user name
     * that it could have been aimed at: same connection, passwordless, issued to
     * the same client (or to no client, when the submission names none).
     * Inline codes are reusable credentials, outside the attempt cap.
     */
    private function countFailedAttempt(string $otp_conn, string $user_name, ?Client $client): void
    {
        if ($otp_conn === OAuth2Protocol::OAuth2PasswordlessConnectionInline) return;

        // the query already narrows it down; isValid() adds the lifetime, which is not in SQL
        $candidates = array_filter(
            $this->otp_repository->getPendingByUserNameConnectionAndPurpose(
                $user_name,
                $otp_conn,
                OAuth2OTP::PurposePasswordless,
                $client
            ),
            fn(OAuth2OTP $candidate) => $candidate->isValid()
        );

        foreach ($this->lockInOrder($candidates) as $candidate) {
            $candidate->logRedeemAttempt();
        }
    }

    /**
     * Marks the OTP redeemed, stores the resolved user id, and revokes sibling
     * pending OTPs. Entity methods short-circuit for inline OTPs — no special-
     * casing needed here.
     *
     * Concurrency: acquires a PESSIMISTIC_WRITE row lock and re-hydrates state
     * before checking redemption. This closes the validate→redeem race window:
     * a second concurrent submitter blocks on the lock and, on resume, sees the
     * row already redeemed and gets a clean AuthenticationException instead of
     * silently double-redeeming.
     *
     * Inline OTPs are intentionally not locked — they are non-redeemable by
     * design (see OAuth2OTP::redeem()) and there is no race to close.
     */
    private function finalizeRedemption(OAuth2OTP $otp, User $user, ?Client $client): void
    {
        $siblings = $this->otp_repository->getByUserNameNotRedeemed($otp->getUserName(), $client);

        if ($otp->getConnection() !== OAuth2Protocol::OAuth2PasswordlessConnectionInline) {
            // the siblings are written below, so they are locked first and in the same
            // order as the attempt counting: two transactions that need the same codes
            // cannot each hold one while waiting for the other
            $this->lockInOrder($siblings);
            $this->otp_repository->refreshExclusiveLock($otp);

            if ($otp->isRedeemed()) {
                Log::warning(sprintf(
                    "AuthService::finalizeRedemption otp %s already redeemed (concurrent submission).",
                    $otp->getValue()
                ));
                throw new AuthenticationException("Single-use code is already redeemed.");
            }

            // failed submissions of other requests may have used the code up since it was validated
            if (!$otp->isValid()) {
                throw new AuthenticationException("Single-use code is not valid.");
            }
        }

        $otp->setAuthTime(time());
        $otp->setUserId($user->getId());
        $otp->redeem();

        foreach ($siblings as $otp2Revoke) {
            try {
                Log::debug(sprintf("AuthService::finalizeRedemption revoking otp %s", $otp2Revoke->getValue()));
                if ($otp2Revoke->getId() !== $otp->getId())
                    $otp2Revoke->redeem();
            } catch (Exception $ex) {
                Log::warning($ex);
            }
        }
    }

    /**
     * Takes the row lock of every redeemable code, oldest first, so every path
     * that needs several codes of one user acquires them in the same order.
     *
     * @param OAuth2OTP[] $otps
     * @return OAuth2OTP[] the same codes, oldest first
     */
    private function lockInOrder(array $otps): array
    {
        $otps = array_values(array_filter(
            $otps,
            fn(OAuth2OTP $otp) => $otp->getConnection() !== OAuth2Protocol::OAuth2PasswordlessConnectionInline
        ));
        usort($otps, fn(OAuth2OTP $a, OAuth2OTP $b) => $a->getId() <=> $b->getId());
        foreach ($otps as $otp) {
            $this->otp_repository->refreshExclusiveLock($otp);
        }
        return $otps;
    }

    /**
     * @param OAuth2OTP $otpClaim
     * @param Client|null $client
     * @param bool $remember
     * @return OAuth2OTP|null
     * @throws Exception
     */
    public function loginWithOTP(OAuth2OTP $otpClaim, ?Client $client = null, bool $remember = false): ?OAuth2OTP
    {
        Log::debug(sprintf("AuthService::loginWithOTP otp %s user %s", $otpClaim->getValue(), $otpClaim->getUserName()));

        $otp = $this->findAndValidateOTP(
            $otpClaim->getValue(),
            $otpClaim->getUserName(),
            $otpClaim->getConnection(),
            $otpClaim->getScope(),
            $client
        );

        // TX-C: resolve or create user, finalize, login
        $otp_id = $otp->getId();

        try {
            [$otp, $user_id] = $this->tx_service->transaction(function () use ($otp_id, $client) {
                // a former attempt may have left a user that was rolled back
                AuditContext::setActor(null);
                $otp = $this->loadOTP($otp_id);
                $user = $this->resolveOTPUser($otp);
                $this->finalizeRedemption($otp, $user, $client);
                // the redemption is flushed before the sign-in below: the audit cannot read
                // its author from the session
                AuditContext::setActor($user);
                return [$otp, $user->getId()];
            });
        } finally {
            AuditContext::setActor(null);
        }

        // the session is not part of the transaction: the user is signed in once the code is
        // redeemed, with the instance the current EntityManager manages
        $user = $this->user_repository->getByIdOrFail($user_id);
        Auth::login($user, $remember);
        $this->registerPrincipal($user);
        Log::debug(sprintf("AuthService::loginWithOTP user %s logged in.", $user->getId()));

        return $otp;
    }

    /**
     * Loads again a code validated by a former transaction: one that is retried runs on a new
     * EntityManager, which does not know the instance read before it.
     * @param int $otp_id
     * @return OAuth2OTP
     * @throws AuthenticationException
     */
    private function loadOTP(int $otp_id): OAuth2OTP
    {
        try {
            return $this->otp_repository->getByIdOrFail($otp_id);
        } catch (EntityNotFoundException $ex) {
            throw new AuthenticationException("Non existent single-use code.");
        }
    }

    /**
     * Resolves the user for an already-validated passwordless OTP, auto-registering
     * a brand-new email if needed. Does not finalize redemption or log in - callers
     * decide that.
     * @param OAuth2OTP $otp
     * @return User
     * @throws AuthenticationException
     */
    private function resolveOTPUser(OAuth2OTP $otp): User
    {
        $user = $this->getUserByUsername($otp->getUserName());

        if (is_null($user)) {
            Log::debug(sprintf("AuthService::resolveOTPUser user %s does not exist; auto-registering.", $otp->getUserName()));
            $user = $this->auth_user_service->registerUser(
                [
                    'email' => $otp->getUserName(),
                    'email_verified' => true,
                    'send_email_verified_notice' => false,
                    'active' => true,
                ],
                $otp
            );
        } else if ($user->isActive()) {
            $user->verifyEmail(false);
        }

        if (!$user->canLogin()) {
            Log::warning(sprintf("AuthService::resolveOTPUser user %s cannot login (not active).", $user->getId()));
            throw new AuthenticationException("We are sorry, your username or password does not match an existing record.");
        }

        return $user;
    }

    /**
     * Verifies an OTP against an already-authenticated session user (MFA primitive).
     *
     * The OTP is resolved by its own claim (value + connection + user_name) but the
     * redemption is only finalized if the resolved user matches $sessionUser. This
     * binding is what makes the method safe to use as an MFA second factor: a stolen
     * OTP for account B cannot satisfy MFA for an in-session user A.
     *
     * On user mismatch, the method throws BEFORE finalizeRedemption — the OTP is NOT
     * consumed, so an attacker probing OTPs across accounts cannot burn down legitimate
     * codes by guessing. The redeem-attempt counter (committed in TX-A) still increments,
     * so brute-force tracking is preserved.
     *
     * Does NOT auto-register users and does NOT call Auth::login — the caller is
     * responsible for the session state changes that follow a successful MFA.
     *
     * @throws AuthenticationException  when the OTP is invalid, the resolved user is
     *                                  missing/inactive, or the OTP does not belong
     *                                  to $sessionUser.
     * @throws InvalidOTPException      when the OTP requested scopes escalate.
     */
    public function verifyOTPChallenge(
        OAuth2OTP $otpClaim,
        User $sessionUser,
        ?Client $client = null
    ): OAuth2OTP {
        Log::debug(sprintf(
            "AuthService::verifyOTPChallenge otp %s session user %s",
            $otpClaim->getValue(),
            $sessionUser->getId()
        ));

        $otp = $this->findAndValidateOTP(
            $otpClaim->getValue(),
            $otpClaim->getUserName(),
            $otpClaim->getConnection(),
            $otpClaim->getScope(),
            $client
        );

        $otp_id = $otp->getId();

        // TX-C: resolve OTP's user, enforce session-user binding, then finalize.
        return $this->tx_service->transaction(function () use ($otp_id, $sessionUser, $client) {

            $otp = $this->loadOTP($otp_id);
            $user = $this->getUserByUsername($otp->getUserName());

            if (is_null($user) || !$user->canLogin()) {
                Log::warning(sprintf(
                    "AuthService::verifyOTPChallenge otp user %s not found or cannot login.",
                    $otp->getUserName()
                ));
                throw new AuthenticationException("We are sorry, your username or password does not match an existing record.");
            }

            if ($user->getId() !== $sessionUser->getId()) {
                Log::warning(sprintf(
                    "AuthService::verifyOTPChallenge MFA mismatch: otp user %s != session user %s",
                    $user->getId(),
                    $sessionUser->getId()
                ));
                throw new AuthenticationException("Single-use code does not belong to the authenticated user.");
            }

            $this->finalizeRedemption($otp, $user, $client);

            Log::debug(sprintf("AuthService::verifyOTPChallenge session user %s verified.", $sessionUser->getId()));
            return $otp;
        });
    }

    /**
     * @param string $username
     * @return null|User
     */
    public function getUserByUsername(string $username): ?User
    {
        return $this->user_repository->getByEmailOrName($username);
    }

    /**
     * @param string $username
     * @param string $password
     * @param bool $remember_me
     * @return bool
     * @throws AuthenticationException
     */
    public function login(string $username, string $password, bool $remember_me): bool
    {
        Log::debug("AuthService::login");

        if (!Auth::attempt(['username' => $username, 'password' => $password], $remember_me)) {
            throw new AuthenticationException
            (
                "We are sorry, your username or password does not match an existing record."
            );
        }
        Log::debug("AuthService::login: clearing principal");
        $this->principal_service->clear();
        $current_user = $this->getCurrentUser();
        if (is_null($current_user) || !$current_user->canLogin())
            throw new AuthenticationException
            (
                "We are sorry, your username or password does not match an existing record."
            );
        $this->principal_service->register
        (
            $current_user->getId(),
            time()
        );

        return true;
    }

    /**
     * @param string $username
     * @param string $password
     * @return User|null
     * @throws AuthenticationException
     */
    public function validateCredentials(string $username, string $password): User
    {
        Log::debug("AuthService::validateCredentials");

        /**
         * @var User|null $user
         */
        $user = Auth::getProvider()->retrieveByCredentials(['username' => $username, 'password' => $password]);
        if (is_null($user) || !$user instanceof User || !$user->canLogin()) {
            throw new AuthenticationException("We are sorry, your username or password does not match an existing record.");
        }
        return $user;
    }

    /**
     * @param User $user
     * @param bool $remember
     * @return void
     */
    public function loginUser(User $user, bool $remember): void
    {
        Log::debug("AuthService::loginUser");
        if (!$user->canLogin())
            throw new AuthenticationException("User is not active or cannot login.");

        // Auth::login() first: Laravel's SessionGuard::login() already
        // regenerates the session ID internally (session->migrate(true)),
        // closing the pre-auth session-fixation window. Principal bookkeeping
        // runs AFTER so register()'s op_browser_state hash (used for OIDC
        // Session Management) is derived from the FINAL id, not one that
        // Auth::login() is about to invalidate.
        Auth::login($user, $remember);
        $this->registerBrowserSignIn($user);
    }

    /**
     * Records a sign-in the user performed in their own browser: remembered
     * account plus principal (who and when, read by max_age, auth_time,
     * session_state and the id_token_hint session reload).
     * @param User $user
     * @return void
     */
    public function registerBrowserSignIn(User $user): void
    {
        $this->rememberAccount($user);
        $this->registerPrincipal($user);
    }

    /**
     * @param User $user
     * @return void
     */
    public function registerPrincipal(User $user): void
    {
        $this->principal_service->clear();
        $this->principal_service->register
        (
            $user->getId(),
            time()
        );
    }

    /**
     * @param User $user
     * @return void
     */
    public function registerRecalledPrincipal(User $user): void
    {
        $this->principal_service->clear();
        $this->principal_service->registerRecalled
        (
            $user->getId(),
            time()
        );
    }

    /**
     * Records a deliberate sign-in in the remembered-accounts cookie. Deliberately NOT
     * hooked on the global Login event: Auth::login() also runs for the silent session
     * reload (id_token_hint) and for grant_type=passwordless at the token endpoint, where
     * the user chose nothing or the response never reaches their browser.
     * @param User $user
     * @return void
     */
    public function rememberAccount(User $user): void
    {
        // null only when AuthService is built by hand (unit tests); the container autowires it
        if (is_null($this->remembered_accounts_service)) return;
        $this->remembered_accounts_service->add($user);
    }

    /**
     * @return void
     */
    public function signOut(): void
    {
        Log::debug("AuthService::signOut");
        $current_user = $this->getCurrentUser();
        if (!is_null($current_user))
            $this->markUserLoggedOut($current_user->getId());
        $this->logout();
    }

    /**
     * @param bool $clear_security_ctx
     * @return void
     */
    public function logout(bool $clear_security_ctx = true): void
    {
        Log::debug("AuthService::logout");
        $this->endSession($clear_security_ctx, fn() => Auth::logout());
    }

    /**
     * @param bool $clear_security_ctx
     * @return void
     */
    public function logoutCurrentDevice(bool $clear_security_ctx = true): void
    {
        Log::debug("AuthService::logoutCurrentDevice");
        $this->endSession($clear_security_ctx, fn() => Auth::logoutCurrentDevice());
    }

    /**
     * @param bool $clear_security_ctx
     * @param callable $guard_logout signs the guard out (Auth::logout() or Auth::logoutCurrentDevice())
     * @return void
     */
    private function endSession(bool $clear_security_ctx, callable $guard_logout): void
    {
        $current_user = $this->getCurrentUser();
        // check if we have user on session
        if (!is_null($current_user)) {
            $ip = IPHelper::getUserIp();
            Log::debug(sprintf("AuthService::logout we have user %s from ip %s", $current_user->getId(), $ip));
            $this->user_action_service->addUserAction
            (
                $current_user->getId(),
                $ip,
                IUserActionService::LogoutAction
            );
        }

        // regular flow
        $this->invalidateSession();
        $this->principal_service->clear();
        if ($clear_security_ctx)
            $this->security_context_service->clear();
        $guard_logout();
        // put in past
        Cookie::queue
        (
            IAuthService::LOGGED_RELAYING_PARTIES_COOKIE_NAME,
            null,
            $minutes = -2628000,
            $path = Config::get("session.path"),
            $domain = Config::get("session.domain"),
            $secure = true,
            $httpOnly = true,
            $raw = false,
            $sameSite = 'none'
        );

        // Flush all session data and regenerate the session ID to ensure no stale
        // data survives (OAuth2 memento, OpenID auth context, authorization responses, etc.).
        // invalidate() regenerates with destroy=true: the old session id's data is
        // removed from the store, so it can't be resumed through an id_token_hint.
        // The flush also wipes the session-backed security context, so when the
        // caller asked to keep it (clear_security_ctx = false - the prompt=login
        // re-authentication path, which needs the requested-user id to show the
        // login hint on the login screen) it is captured first and re-saved
        // after the session ID is regenerated.
        $preserved_security_ctx = $clear_security_ctx ? null : $this->security_context_service->get();
        Session::invalidate();
        if (!is_null($preserved_security_ctx))
            $this->security_context_service->save($preserved_security_ctx);
    }

    /**
     * Marks the current session as void. The marker is keyed by a hash of the
     * session id (Crypt::encrypt() uses a random IV, two encryptions of the same
     * id never match) so reloadSession() can find it.
     */
    public function invalidateSession(): void
    {
        $this->cache_service->setSingleValue
        (
            self::sessionRevocationKey(Session::getId()),
            '1',
            self::REVOCATION_MARKER_TTL
        );
    }

    /**
     * Records "now" as the moment the user signed out: no session or id_token_hint
     * whose authentication happened at or before it can be restored or log the user
     * back in (see reloadSession() and loginFromReloadHint()). It is per user, so a
     * sign-out also revokes the hints of the user's other sessions and devices.
     * Only signOut() writes it: the internal logout() calls (prompt=login, max_age,
     * account switch, a failed id_token_hint) end this session only. Written by them,
     * a re-authentication on one device, or a stale hint presented on another, would
     * move the cutoff past sessions the user signed in to after the real sign-out.
     * @param int $user_id
     */
    private function markUserLoggedOut(int $user_id): void
    {
        $this->cache_service->setSingleValue
        (
            self::userLogoutKey($user_id),
            (string)time(),
            self::REVOCATION_MARKER_TTL
        );
    }

    /**
     * Whether the user logged out at or after $auth_time (see markUserLoggedOut()).
     */
    private function userLoggedOutSince(int $user_id, int $auth_time): bool
    {
        $logged_out_at = $this->cache_service->getSingleValue(self::userLogoutKey($user_id));
        return !empty($logged_out_at) && $auth_time <= intval($logged_out_at);
    }

    private static function sessionRevocationKey(string $session_id): string
    {
        return 'session.revoked.' . hash('sha256', $session_id);
    }

    private static function userLogoutKey(int $user_id): string
    {
        return 'user.logged_out_at.' . $user_id;
    }

    /**
     * @param string $value
     * @return String
     */
    private function encrypt(string $value): string
    {
        return base64_encode(Crypt::encrypt($value));
    }

    /**
     * @return string
     */
    public function getUserAuthorizationResponse()
    {
        if (Session::has("openid.authorization.response")) {
            $value = Session::get("openid.authorization.response");

            return $value;
        }

        return IAuthService::AuthorizationResponse_None;
    }

    public function clearUserAuthorizationResponse()
    {
        if (Session::has("openid.authorization.response")) {
            Session::remove("openid.authorization.response");
            Session::save();
        }
    }

    public function setUserAuthorizationResponse($auth_response)
    {
        Session::put("openid.authorization.response", $auth_response);
        Session::save();
    }

    // Authentication

    /**
     * @param string $openid
     * @return User|null
     */
    public function getUserByOpenId(string $openid): ?User
    {
        return $this->user_repository->getByIdentifier($openid);
    }

    public function getUserAuthenticationResponse()
    {
        if (Session::has("openstackid.authentication.response")) {
            $value = Session::get("openstackid.authentication.response");
            return $value;
        }
        return IAuthService::AuthenticationResponse_None;
    }

    public function setUserAuthenticationResponse($auth_response)
    {
        Session::put("openstackid.authentication.response", $auth_response);
        Session::save();
    }

    public function clearUserAuthenticationResponse()
    {
        if (Session::has("openstackid.authentication.response")) {
            Session::remove("openstackid.authentication.response");
            Session::save();
        }
    }

    /**
     * @param string $user_id
     * @return string
     */
    public function unwrapUserId(string $user_id): string
    {
        // first try to get user by raw id
        $user = $this->getUserById(intval($user_id));

        if (!is_null($user))
            return $user_id;
        // check if we have a wrapped user id
        try {
            $unwrapped_name = $this->decrypt($user_id);
            $parts = explode(':', $unwrapped_name);
            return intval($parts[1]);
        } catch (Exception $ex) {
            Log::warning($ex);
        }
        return $user_id;
    }

    /**
     * @param int $id
     * @return null|User
     */
    public function getUserById(int $id): ?User
    {
        return $this->user_repository->getByIdWithGroups($id);
    }

    /**
     * @param string $value
     * @return String
     */
    private function decrypt(string $value): string
    {
        $value = base64_decode($value);
        return Crypt::decrypt($value);
    }

    /**
     * @param int $user_id
     * @param IClient $client
     * @return string
     */
    public function wrapUserId(int $user_id, IClient $client): string
    {
        if ($client->getSubjectType() === IClient::SubjectType_Public)
            return $user_id;

        $wrapped_name = sprintf('%s:%s', $client->getClientId(), $user_id);
        return $this->encrypt($wrapped_name);
    }

    /**
     * @return string
     */
    public function getSessionId(): string
    {
        return Session::getId();
    }

    /**
     * @param $client_id
     * @return void
     */
    public function registerRPLogin(string $client_id): void
    {

        try {
            $rps = Cookie::get(IAuthService::LOGGED_RELAYING_PARTIES_COOKIE_NAME, "");
            $zlib = CompressionAlgorithms_Registry::getInstance()->get(CompressionAlgorithmsNames::ZLib);

            if (!empty($rps)) {
                $rps = $this->decrypt($rps);
                $rps = $zlib->uncompress($rps);
                $rps .= '|';
            }
            if (is_null($rps))
                $rps = "";

            if (!str_contains($rps, $client_id))
                $rps .= $client_id;

            $rps = $zlib->compress($rps);
            $rps = $this->encrypt($rps);
        } catch (Exception $ex) {
            Log::warning($ex);
            $rps = "";
        }

        Cookie::queue
        (
            IAuthService::LOGGED_RELAYING_PARTIES_COOKIE_NAME,
            $rps,
            Config::get("session.lifetime", 120),
            $path = Config::get("session.path"),
            $domain = Config::get("session.domain"),
            $secure = true,
            $httpOnly = true,
            $raw = false,
            $sameSite = 'none'
        );
    }

    /**
     * @return string[]
     */
    public function getLoggedRPs(): array
    {
        try {
            $rps = Cookie::get(IAuthService::LOGGED_RELAYING_PARTIES_COOKIE_NAME);
            $zlib = CompressionAlgorithms_Registry::getInstance()->get(CompressionAlgorithmsNames::ZLib);
            if (!empty($rps)) {
                $rps = $this->decrypt($rps);
                $rps = $zlib->uncompress($rps);
                return explode('|', $rps);
            }
        } catch (Exception $ex) {
            Log::warning($ex);
        }
        return [];
    }

    /**
     * @param SessionReloadHint $hint
     * @return void
     * @throws ReloadSessionException
     */
    public function reloadSession(SessionReloadHint $hint): void
    {
        $former_session_id = Session::getId();
        $former_session = Session::all();
        $jti = $hint->getJti();
        Log::debug(sprintf("AuthService::reloadSession jti %s", $jti));
        $session_id = $this->cache_service->getSingleValue($jti);

        Log::debug(sprintf("AuthService::reloadSession session_id %s", $session_id));
        if (empty($session_id)) {
            Log::warning("AuthService::reloadSession session_id is not present at cache");
            if($hint->allowsSubFallback()) {
                $this->loginFromReloadHint($hint);
                return;
            }
            throw new ReloadSessionException('session not found!');
        }

        try {
            $cached_session_id = Crypt::decrypt($session_id);
        } catch (\Throwable $ex) {
            Log::warning(sprintf("AuthService::reloadSession ex %s", $ex->getMessage()));
            throw new ReloadSessionException('session not found!');
        }

        if ($this->cache_service->exists(self::sessionRevocationKey($cached_session_id))) {
            // session was marked as void (logout): never resume it, and never
            // fall back to the sub either, the user logged out.
            Log::warning("AuthService::reloadSession session was marked as void");
            throw new ReloadSessionException('session was marked as void!');
        }

        // set when the cached session's own authentication predates the user's sign-out
        $revoked = false;

        try {
            Session::setId($cached_session_id);
            Session::start();
            $principal = $this->principal_service->get();
            // The user logged out after this session's authentication: never restore it.
            // The session marker above only covers the id that was current at logout. This
            // also covers a former id of the same browser session (Session::regenerate()
            // without destroy, e.g. on a password change, leaves the old id's data in the
            // store), the token endpoint's back-channel session an authorization code flow
            // id_token maps to, and the user's other sessions.
            $session_user_id = $principal->getUserId();
            // A session without a principal (a social / OTP / registration sign-in from before
            // they registered it) has no user id nor auth_time to compare with the cutoff, but its
            // guard login key can still authenticate it below: never restore it from a hint. The
            // sub fallback, if the hint allows it, applies the cutoff with the hint's auth_time.
            if ($session_user_id <= 0) {
                Log::warning("AuthService::reloadSession the session has no principal");
                throw new ReloadSessionException('session has no principal!');
            }
            if ($this->userLoggedOutSince($session_user_id, $principal->getAuthTime())) {
                Log::warning(sprintf("AuthService::reloadSession user %s logged out after the session's authentication", $session_user_id));
                // terminal, like the session marker: the session records when the user really
                // authenticated, so the sub fallback must not override it with the hint's iat
                // (an id_token redeemed or refreshed after the sign-out is issued later than it,
                // however old the authentication it stems from)
                $revoked = true;
                throw new ReloadSessionException('session was marked as void!');
            }
            if (!Auth::check()) {
                Log::debug(sprintf("AuthService::reloadSession user_id %s", $session_user_id));
                $user = $this->getUserById($session_user_id);
                if (is_null($user))
                    throw new ReloadSessionException('user not found!');
                Auth::login($user);
            }
        }
        catch (ReloadSessionException $ex) {
            Log::warning(sprintf("AuthService::reloadSession ex %s", $ex->getMessage()));
            self::restoreCallerSession($former_session_id, $former_session);
            if(!$revoked && $hint->allowsSubFallback()) {
                $this->loginFromReloadHint($hint);
                return;
            }
            throw $ex;
        }
        catch (\Throwable $ex) {
            // Any non-ReloadSessionException failure (e.g. a DB error inside
            // getUserById()) must still leave the caller's real session intact.
            self::restoreCallerSession($former_session_id, $former_session);
            throw $ex;
        }
    }

    /**
     * Puts the caller's session back after a cached session was started on it. Not
     * Session::setId() + Session::start(): start() merges what it reads from the store into
     * the attributes already loaded (array_replace), so the caller's session would keep the
     * cached session's guard login key, principal and security context, and be signed in
     * through a session that was just rejected.
     * @param string $session_id
     * @param array $attributes the caller's session attributes, taken before the switch
     */
    private static function restoreCallerSession(string $session_id, array $attributes): void
    {
        Session::setId($session_id);
        Session::flush();
        Session::put($attributes);
    }

    /**
     * Sub-based fallback of reloadSession(): logs in the user an IDP-signed
     * id_token_hint names, on the caller's current session.
     * @param SessionReloadHint $hint must allow the sub fallback
     * @throws ReloadSessionException
     */
    private function loginFromReloadHint(SessionReloadHint $hint): void
    {
        $user_id = $hint->getUserId();
        Log::warning(sprintf("AuthService::loginFromReloadHint user id provided %s", $user_id));
        $user = $this->getUserById($user_id);
        if (is_null($user) || !$user->canLogin())
            throw new ReloadSessionException('user not found!');

        // the user logged out after the hint's authentication: the hint is revoked
        if ($this->userLoggedOutSince($user_id, $hint->getAuthTime())) {
            Log::warning(sprintf("AuthService::loginFromReloadHint user %s logged out after the hint was issued", $user_id));
            throw new ReloadSessionException('session was marked as void!');
        }

        Auth::login($user);
        // Auth::login() alone leaves this session's IDP-specific principal
        // state (user_id/auth_time/op_browser_state) unset - every other
        // login path in this class pairs it with register().
        // The user did not authenticate now: they authenticated when the IDP
        // issued the hint, so register the time the hint attests.
        $this->principal_service->clear();
        $this->principal_service->register($user->getId(), $hint->getAuthTime());
    }

    /**
     * @param string $client_id
     * @param int $id_token_lifetime
     * @return string
     */
    public function generateJTI(string $client_id, int $id_token_lifetime): string
    {
        $session_id = Crypt::encrypt(Session::getId());
        $encoder = new Base64UrlRepresentation();
        $jti = $encoder->encode(hash('sha512', $session_id . $client_id, true));

        $this->cache_service->addSingleValue($jti, $session_id, $id_token_lifetime);

        return $jti;
    }

    /**
     * @param int $user_id
     * @return void
     * @throws Exception
     */
    public function postLoginUserActions(int $user_id): void
    {
        Log::debug(sprintf("AuthService::postLoginUserActions user %s", $user_id));
        $this->tx_service->transaction(function () use ($user_id) {
            $user = $this->user_repository->getById($user_id);
            if (!$user instanceof User)
                return;

            if (!$user->isActive()) {
                Log::warning(sprintf("AuthService::postLoginUserActions user %s is not active.", $user_id));
                throw new AuthenticationLockedUserLoginAttempt(
                    $user->getEmail(),
                    sprintf("User %s is locked.", $user->getEmail())
                );
            }

            //update user fields
            $user->setLastLoginDate(new \DateTime('now', new \DateTimeZone('UTC')));
            $user->resetLoginFailedAttempts();
            $user->activate();
            $user->clearResetPasswordRequests();

        });
    }

    public function issueMFAChallenge(
        User $user,
        IMFAChallengeStrategy $strategy,
        ?Client $client = null,
        bool $remember = false
    ): array {
        return $this->tx_service->transaction(function () use ($user, $strategy, $client, $remember) {
            return $strategy->issueChallenge($user, $client, $remember);
        });
    }

    public function verifyMFAChallenge(
        User $user,
        IMFAChallengeStrategy $strategy,
        string $value,
        ?Client $client = null
    ): void {
        $this->tx_service->transaction(function () use ($user, $strategy, $value, $client) {
            $strategy->verifyChallenge($user, $value, $client);
        });
    }

    public function verifyMFARecoveryCode(
        User $user,
        IMFAChallengeStrategy $strategy,
        string $inputCode
    ): void {
        $this->tx_service->transaction(function () use ($user, $strategy, $inputCode) {
            $strategy->verifyRecoveryCode($user, $inputCode);
        });
    }

    public function resendMFAChallenge(
        User $user,
        IMFAChallengeStrategy $strategy,
        ?Client $client = null,
        bool $remember = false
    ): array {
        return $this->tx_service->transaction(function () use ($user, $strategy, $client, $remember) {
            return $strategy->resendChallenge($user, $client, $remember);
        });
    }
}