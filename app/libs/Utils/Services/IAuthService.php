<?php namespace Utils\Services;
/**
 * Copyright 2015 OpenStack Foundation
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

use Auth\Exceptions\AuthenticationException;
use Auth\User;
use Models\OAuth2\Client;
use Models\OAuth2\OAuth2OTP;
use OAuth2\Models\IClient;
use OAuth2\Models\SessionReloadHint;
use OpenId\Models\IOpenIdUser;
use Strategies\MFA\IMFAChallengeStrategy;
/**
 * Interface IAuthService
 */
interface IAuthService
{
    // authorization responses

    const AuthorizationResponse_None         = "None";
    const AuthorizationResponse_AllowOnce    = "AllowOnce";
    const AuthorizationResponse_AllowForever = "AllowForever";
    const AuthorizationResponse_DenyForever  = "DenyForever";
    const AuthorizationResponse_DenyOnce     = "DenyOnce";

    // authentication responses

    const AuthenticationResponse_None        = "None";
    const AuthenticationResponse_Cancel      = "Cancel";

    const AuthenticationFlowPassword = "password";
    const AuthenticationFlowPasswordless = "otp";
    const AuthenticationFlowMFA = "2fa";
    /**
     * @return bool
     */
    public function isUserLogged();

    /**
     * @return User|null
     */
    public function getCurrentUser():?User;

    /**
     * @param string $username
     * @param string $password
     * @param bool $remember_me
     * @return bool
     * @throws AuthenticationException
     */
    public function login(string $username, string $password, bool $remember_me): bool;

    /**
     * Validates the supplied credentials without establishing a session.
     * Delegates to CustomAuthProvider::retrieveByCredentials() so security
     * checkpoints (LockUserCounterMeasure, etc.) still fire on failure.
     *
     * @param string $username
     * @param string $password
     * @return User
     * @throws AuthenticationException on invalid credentials, missing user, or locked account.
     * @throws \Auth\Exceptions\UnverifiedEmailMemberException when the user's email is not verified
     */
    public function validateCredentials(string $username, string $password): User;

    /**
     * Establishes a Laravel session for an already-authenticated user.
     * Used by the 2FA flow after the second factor is verified.
     *
     * @param User $user
     * @param bool $remember
     * @return void
     */
    public function loginUser(User $user, bool $remember): void;

    /**
     * Records a deliberate sign-in in this browser's remembered accounts (the account chooser).
     * loginUser() already does it; callers that sign a user in
     * some other way in the user's own browser call it themselves.
     * @param User $user
     * @return void
     */
    public function rememberAccount(User $user): void;

    /**
     * rememberAccount() plus the principal (who signed in and when). For sign-ins
     * performed in the user's own browser that do not go through loginUser().
     * @param User $user
     * @return void
     */
    public function registerBrowserSignIn(User $user): void;

    /**
     * Registers this session's principal for a user who just signed in deliberately:
     * user id, auth_time = now and op_browser_state. Call it right after Auth::login(),
     * which regenerates the session id. loginUser() and the OTP logins already do it.
     * The auth_time it records is what the logout cutoff (see reloadSession()), max_age
     * and the auth_time claim read: a sign-in that skips it looks authenticated at epoch 0.
     * Not for the silent id_token_hint reload, which keeps the hint's authentication time.
     * @param User $user
     * @return void
     */
    public function registerPrincipal(User $user): void;

    /**
     * Registers this session's principal for a user a "remember me" cookie signed in, with
     * auth_time = now, so the logout cutoff (see reloadSession()) does not treat the session
     * as authenticated at epoch 0. The principal is marked as recalled: the user did not
     * authenticate, so a max_age request makes them sign in (see
     * InteractiveGrantType::shouldForceReLogin()) instead of reporting now as auth_time.
     */
    public function registerRecalledPrincipal(User $user): void;

    /**
     * Signs a user in with a single-use code. The code is an accepted single
     * factor for every user, the ones who require 2FA included: the second
     * factor is required only on password and social sign-in
     * (SDS idp-mfa.md §7.1 / Open Question #3).
     * @param OAuth2OTP $otpClaim
     * @param Client|null $client
     * @param bool $remember
     * @return OAuth2OTP|null
     * @throws AuthenticationException
     */
    public function loginWithOTP(OAuth2OTP $otpClaim, ?Client $client = null, bool $remember = false): ?OAuth2OTP;


    /**
     * @param string $username
     * @return User|null
     */
    public function getUserByUsername(string $username):?User;

    /**
     * @param int $id
     * @return User|null
     */
    public function getUserById(int $id):?User;

    /**
     * Whether the current session of the user has to end: the account is inactive (locked), or it was locked
     * after the session was opened, even if it was unlocked since.
     * @param User $user
     * @return bool
     */
    public function isSessionOfLockedUser(User $user): bool;

    /**
     * Same as getUserById, with the `users` row locked (inside the caller's transaction) and the entity
     * re-hydrated from it: the account state read is the committed one.
     * @param int $id
     * @return User|null
     */
    public function getUserByIdForUpdate(int $id):?User;

    /**
     * @return string
     */
    public function getUserAuthorizationResponse();

    public function setUserAuthorizationResponse($auth_response);

    public function clearUserAuthorizationResponse();

    public function getUserAuthenticationResponse();

    public function setUserAuthenticationResponse($auth_response);

    public function clearUserAuthenticationResponse();

    /**
     * Ends this session: the session's id_token_hints can no longer restore it.
     * For the internal logouts (prompt=login, max_age, account switch, ...): it does
     * not revoke the hints of the user's other sessions, see signOut().
     * @param bool $clear_security_ctx
     * @return void
     */
    public function logout(bool $clear_security_ctx = true):void;

    /**
     * Like logout(), but signs out this device only: the user's remember me token is
     * not cycled (the other devices keep their remember me cookie; this device's is
     * forgotten); it fires CurrentDeviceLogout instead of Logout.
     * For a session that must authenticate again here, not a sign-out.
     * @param bool $clear_security_ctx
     * @return void
     */
    public function logoutCurrentDevice(bool $clear_security_ctx = true):void;

    /**
     * The user asked to sign out (the logout route, OIDC end-session): logout(), and
     * every id_token_hint issued to the user before now is revoked, including those of
     * the user's other sessions and devices. A user who signs in again gets sessions
     * and hints with a later auth_time, which stay valid.
     * @return void
     */
    public function signOut(): void;

    /**
     * @param string $openid
     * @return User|null
     */
    public function getUserByOpenId(string $openid):?User;

    /**
     * @param string $user_id
     * @return string
     */
    public function unwrapUserId(string $user_id):string;

    /**
     * @param int $user_id
     * @param IClient $client
     * @return string
     */
    public function wrapUserId(int $user_id, IClient $client):string;


    /**
     * @return string
     */
    public function getSessionId():string;

    /**
     * @param $client_id
     * @return void
     */
    public function registerRPLogin(string $client_id);

    /**
     * @return string[]
     */
    public function getLoggedRPs():array;

    /**
     * Resumes the OP session an id_token_hint refers to (through its cached jti).
     * When the hint allows the sub-based fallback and the cached session can't be
     * resumed, logs in the user the hint names with the auth_time it attests.
     * @param SessionReloadHint $hint
     * @return void
     */
    public function reloadSession(SessionReloadHint $hint):void;

    const LOGGED_RELAYING_PARTIES_COOKIE_NAME = 'rps';

    /**
     * @param string $client_id
     * @param int $id_token_lifetime
     * @return string
     */
    public function generateJTI(string $client_id, int $id_token_lifetime):string;

    public function invalidateSession();

    public function postLoginUserActions(int $user_id):void;

    /**
     * Verifies an OTP against an already-authenticated session user (MFA primitive).
     * Rejects the challenge if the OTP resolves to a different user than $sessionUser
     * without consuming the OTP, so a stolen OTP for account B cannot satisfy MFA
     * for an in-session user A.
     *
     * @throws AuthenticationException                  invalid OTP, missing/inactive user,
     *                                                  or user mismatch with $sessionUser.
     * @throws \OAuth2\Exceptions\InvalidOTPException   requested scopes escalate.
     */
    public function verifyOTPChallenge(
        OAuth2OTP $otpClaim,
        User $sessionUser,
        ?Client $client = null
    ): OAuth2OTP;

    public function issueMFAChallenge(
        User $user,
        IMFAChallengeStrategy $strategy,
        ?Client $client = null,
        bool $remember = false
    ): array;

    public function verifyMFAChallenge(
        User $user,
        IMFAChallengeStrategy $strategy,
        string $value,
        ?Client $client = null
    ): void;

    public function verifyMFARecoveryCode(
        User $user,
        IMFAChallengeStrategy $strategy,
        string $inputCode
    ): void;

    public function resendMFAChallenge(
        User $user,
        IMFAChallengeStrategy $strategy,
        ?Client $client = null,
        bool $remember = false
    ): array;

}