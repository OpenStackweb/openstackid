<?php namespace App\Http\Controllers;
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

use App\Http\Controllers\OpenId\DiscoveryController;
use App\Http\Controllers\OpenId\OpenIdController;
use App\Http\Controllers\Traits\JsonResponses;
use App\Http\Controllers\Traits\MFACookieManager;
use App\Http\Middleware\Authenticate;
use App\Http\Utils\CountryList;
use App\libs\Auth\Models\TwoFactorAuditLog;
use App\libs\Auth\SocialLoginProviders;
use App\libs\OAuth2\Strategies\LoginHintProcessStrategy;
use App\ModelSerializers\SerializerRegistry;
use App\Services\Auth\IDeviceTrustService;
use App\Services\Auth\IRecoveryCodeService;
use App\Services\Auth\IAccountChooserService;
use App\Services\Auth\ILoginCaptchaGateService;
use App\Services\Auth\ITwoFactorAuditService;
use App\Services\Auth\ITwoFactorChallengeService;
use App\Services\Auth\IUserService as AuthUserService;
use Auth\Exceptions\AuthenticationException;
use Auth\Exceptions\UnverifiedEmailMemberException;
use Auth\MFAConstants;
use Auth\User;
use Exception;
use Illuminate\Http\Request as LaravelRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\View;
use models\exceptions\EntityNotFoundException;
use models\exceptions\ValidationException;
use Models\OAuth2\Client;
use Models\OAuth2\OAuth2OTP;
use OAuth2\Factories\OAuth2AuthorizationRequestFactory;
use OAuth2\OAuth2Message;
use OAuth2\OAuth2Protocol;
use OAuth2\Repositories\IApiScopeRepository;
use OAuth2\Repositories\IClientRepository;
use OAuth2\Services\IMementoOAuth2SerializerService;
use OAuth2\Services\IResourceServerService;
use OAuth2\Services\ISecurityContextService;
use OAuth2\Services\ITokenService;
use OpenId\Services\IMementoOpenIdSerializerService;
use OpenId\Services\ITrustedSitesService;
use OpenId\Services\IUserService;
use RyanChandler\LaravelCloudflareTurnstile\Rules\Turnstile;
use Services\IUserActionService;
use Sokil\IsoCodes\IsoCodesFactory;
use Strategies\DefaultLoginStrategy;
use Strategies\IConsentStrategy;
use Strategies\ILoginStrategy;
use Strategies\MFA\MFAChallengeStrategyFactory;
use Strategies\OAuth2ConsentStrategy;
use Strategies\OAuth2LoginStrategy;
use Strategies\OpenIdConsentStrategy;
use Strategies\OpenIdLoginStrategy;
use Utils\IPHelper;
use Utils\Services\IAuthService;
use Utils\Services\IServerConfigurationService;
use Utils\Services\IServerConfigurationService as IUtilsServerConfigurationService;

/**
 * Class UserController
 * @package App\Http\Controllers
 */
final class UserController extends OpenIdController
{
    /**
     * @var IMementoOpenIdSerializerService
     */
    private $openid_memento_service;
    /**
     * @var IMementoOAuth2SerializerService
     */
    private $oauth2_memento_service;
    /**
     * @var IAuthService
     */
    private $auth_service;
    /**
     * @var IServerConfigurationService
     */
    private $server_configuration_service;
    /**
     * @var DiscoveryController
     */
    private $discovery;
    /**
     * @var IUserService
     */
    private $user_service;
    /**
     * @var AuthUserService
     */
    private $auth_user_service;
    /**
     * @var IUserActionService
     */
    private $user_action_service;
    /**
     * @var DefaultLoginStrategy
     */
    private $login_strategy;
    /**
     * @var IConsentStrategy
     */
    private $consent_strategy;
    /**
     * @var IClientRepository
     */
    private $client_repository;
    /**
     * @var IApiScopeRepository
     */
    private $scope_repository;
    /**
     * @var ITokenService
     */
    private $token_service;
    /**
     * @var IResourceServerService
     */
    private $resource_server_service;
    /**
     * @var IUtilsServerConfigurationService
     */
    private $utils_configuration_service;

    /**
     * @var ISecurityContextService
     */
    private $security_context_service;

    /**
     * @var IDeviceTrustService
     */
    private $device_trust_service;

    /**
     * @var ITwoFactorAuditService
     */
    private $two_factor_audit_service;

    /**
     * @var IRecoveryCodeService
     */
    private $recovery_code_service;

    /**
     * @var ITwoFactorChallengeService
     */
    private $two_factor_challenge_service;

    /**
     * @var IAccountChooserService
     */
    private $account_chooser_service;

    /**
     * @var ILoginCaptchaGateService
     */
    private $login_captcha_gate_service;

    /**
     * @param IMementoOpenIdSerializerService $openid_memento_service
     * @param IMementoOAuth2SerializerService $oauth2_memento_service
     * @param IAuthService $auth_service
     * @param IUtilsServerConfigurationService $server_configuration_service
     * @param ITrustedSitesService $trusted_sites_service
     * @param DiscoveryController $discovery
     * @param IUserService $user_service
     * @param AuthUserService $auth_user_service
     * @param IUserActionService $user_action_service
     * @param IClientRepository $client_repository
     * @param IApiScopeRepository $scope_repository
     * @param ITokenService $token_service
     * @param IResourceServerService $resource_server_service
     * @param IUtilsServerConfigurationService $utils_configuration_service
     * @param ISecurityContextService $security_context_service
     * @param LoginHintProcessStrategy $login_hint_process_strategy
     */
    public function __construct
    (
        IMementoOpenIdSerializerService $openid_memento_service,
        IMementoOAuth2SerializerService $oauth2_memento_service,
        IAuthService $auth_service,
        IServerConfigurationService $server_configuration_service,
        ITrustedSitesService $trusted_sites_service,
        DiscoveryController $discovery,
        IUserService $user_service,
        AuthUserService $auth_user_service,
        IUserActionService $user_action_service,
        IClientRepository $client_repository,
        IApiScopeRepository $scope_repository,
        ITokenService $token_service,
        IResourceServerService $resource_server_service,
        IUtilsServerConfigurationService $utils_configuration_service,
        ISecurityContextService $security_context_service,
        LoginHintProcessStrategy $login_hint_process_strategy,
        IDeviceTrustService $device_trust_service,
        ITwoFactorAuditService $two_factor_audit_service,
        IRecoveryCodeService $recovery_code_service,
        ITwoFactorChallengeService $two_factor_challenge_service,
        IAccountChooserService $account_chooser_service,
        ILoginCaptchaGateService $login_captcha_gate_service,
    )
    {
        $this->openid_memento_service = $openid_memento_service;
        $this->oauth2_memento_service = $oauth2_memento_service;
        $this->auth_service = $auth_service;
        $this->server_configuration_service = $server_configuration_service;
        $this->trusted_sites_service = $trusted_sites_service;
        $this->discovery = $discovery;
        $this->user_service = $user_service;
        $this->auth_user_service = $auth_user_service;
        $this->user_action_service = $user_action_service;
        $this->client_repository = $client_repository;
        $this->scope_repository = $scope_repository;
        $this->token_service = $token_service;
        $this->resource_server_service = $resource_server_service;
        $this->utils_configuration_service = $utils_configuration_service;
        $this->security_context_service = $security_context_service;
        $this->device_trust_service = $device_trust_service;
        $this->two_factor_audit_service = $two_factor_audit_service;
        $this->recovery_code_service = $recovery_code_service;
        $this->two_factor_challenge_service = $two_factor_challenge_service;
        $this->account_chooser_service = $account_chooser_service;
        $this->login_captcha_gate_service = $login_captcha_gate_service;

        $this->middleware(function ($request, $next) use($login_hint_process_strategy){

            Log::debug(sprintf("UserController::middleware route %s %s", $request->getMethod(), $request->getRequestUri()));

            // ends the session of a locked user, so the strategy is not chosen from a request it drops
            $this->auth_service->isUserLogged();

            if ($this->openid_memento_service->exists()) {
                //openid stuff
                Log::debug(sprintf("UserController::middleware OIDC"));
                $this->login_strategy = new OpenIdLoginStrategy
                (
                    $this->openid_memento_service,
                    $this->user_action_service,
                    $this->auth_service,
                    $login_hint_process_strategy
                );

                $this->consent_strategy = new OpenIdConsentStrategy
                (
                    $this->openid_memento_service,
                    $this->auth_service,
                    $this->server_configuration_service,
                    $this->user_action_service
                );

            } else if ($this->oauth2_memento_service->exists()) {
                Log::debug(sprintf("UserController::middleware OAUTH2"));
                $this->login_strategy = new OAuth2LoginStrategy
                (
                    $this->auth_service,
                    $this->oauth2_memento_service,
                    $this->user_action_service,
                    $login_hint_process_strategy
                );

                $this->consent_strategy = new OAuth2ConsentStrategy
                (
                    $this->auth_service,
                    $this->oauth2_memento_service,
                    $this->scope_repository,
                    $this->client_repository
                );
            } else {
                //default stuff
                Log::debug(sprintf("UserController::middleware DEFAULT"));
                $this->login_strategy = new DefaultLoginStrategy
                (
                    $this->user_action_service,
                    $this->auth_service,
                    $login_hint_process_strategy
                );
                $this->consent_strategy = null;
            }

            return $next($request);
        });
    }

    public function getLogin()
    {
        if (Request::query('use_another') === '1')
            $this->account_chooser_service->skipForThisSession();

        // presence, not truthiness: login_hint=0 still names a user
        $params = [];
        if ($this->account_chooser_service->shouldOfferChooser(Request::has(OAuth2Protocol::OAuth2Protocol_LoginHint)))
            $params[ILoginStrategy::AccountChooserUrlParam] = URL::action('UserController@getSelectAccount', $this->explicitTenantQuery());

        // After a failed POST, errorLogin() flashes the counters. On any other visit the form
        // still has to show the captcha when this session or this client IP is already at the
        // threshold, or the next submit would fail for a captcha the user was never shown.
        if (!Session::has(ILoginCaptchaGateService::CaptchaAttemptsSessionKey)) {
            $captcha_attempts = $this->login_captcha_gate_service->getFailedAttempts(null);
            if ($captcha_attempts > 0) {
                Session::now(ILoginCaptchaGateService::CaptchaAttemptsSessionKey, $captcha_attempts);
                Session::now('max_login_attempts_2_show_captcha', $this->server_configuration_service->getConfigValue("MaxFailed.LoginAttempts.2ShowCaptcha"));
            }
        }

        return $this->login_strategy->getLogin($params);
    }

    /**
     * The tenant decides the social providers, so the chooser carries it along in the query
     * string: a standalone login's own, or the one the login strategy added from an OAuth2
     * request's memento when it sent the guest to the chooser.
     */
    private function explicitTenantQuery(): array
    {
        $tenant = Request::query('tenant');
        return is_string($tenant) && trim($tenant) !== '' ? ['tenant' => trim($tenant)] : [];
    }

    private function serializeRememberedAccounts(array $users): array
    {
        // the providers the login page would offer now, for the tenant in the query string
        $offered_providers = SocialLoginProviders::buildSupportedProviders();

        return array_map(fn(User $u) => [
            'id'        => $u->getId(),
            'username'  => $u->getEmail(),
            'full_name' => $u->getFullName(),
            'pic'       => $u->getPic(),
            'login_url' => $this->rememberedAccountLoginUrl($u, $offered_providers),
        ], $users);
    }

    /**
     * An account created through a social provider and still without a password would land
     * on a password step it cannot use, so it goes straight to that provider while the login
     * page still offers it. Any other account opens the login pre-filled for that user.
     */
    private function rememberedAccountLoginUrl(User $user, array $offered_providers): string
    {
        $hint = [OAuth2Protocol::OAuth2Protocol_LoginHint => $user->getEmail()];
        $tenant = $this->explicitTenantQuery();
        $provider = (string)$user->getExternalProvider();
        if (!$user->hasPasswordSet() && array_key_exists($provider, $offered_providers)) {
            // the hint names the chosen account: the callback refuses any other one
            return route('social_login', array_merge(['provider' => $provider], $hint, $tenant));
        }
        return URL::action('UserController@getLogin', array_merge($hint, $tenant));
    }

    public function getSelectAccount()
    {
        if (!Auth::guest()) return Redirect::action('UserController@getProfile');

        $users = $this->account_chooser_service->getAccounts();
        if (empty($users)) {
            return Redirect::action('UserController@getLogin', array_merge(['use_another' => '1'], $this->explicitTenantQuery()));
        }

        return View::make('auth.select_account', [
            'accounts'     => $this->serializeRememberedAccounts($users),
            'tenant_query' => $this->explicitTenantQuery(),
        ]);
    }

    public function removeRememberedAccount()
    {
        $id = Request::input('id');
        if (!is_numeric($id) || intval($id) <= 0) {
            return $this->error412('invalid id.');
        }

        $remaining = $this->account_chooser_service->removeAccount(intval($id));

        return $this->ok(['accounts' => $this->serializeRememberedAccounts($remaining)]);
    }

    public function getProfileLink(LaravelRequest $request)
    {
        if (!$request->hasValidRelativeSignature()) {
            abort(403);
        }
        $user_id = intval($request->query('user_id'));
        $current = $this->auth_service->getCurrentUser();
        // Anyone who is not the link's owner starts from a clean session. This includes
        // guests: they can carry another user's pending MFA challenge, the login page UI
        // state and a requested-user id (which takes precedence over login_hint).
        // logout() flushes the session and clears the security context in both cases.
        if (is_null($current) || $current->getId() !== $user_id) {
            $this->auth_service->logout();
        }
        if ($this->auth_service->getCurrentUser()) {
            return Redirect::action("UserController@getProfile");
        }
        // Land on the profile editor once authenticated: postLogin() would otherwise
        // fall back to the OpenID identity page. Set after logout(), which flushes the
        // session; "backurl" is the post-login destination getIdentity() consumes.
        Session::put(Authenticate::BackurlSessionKey, action("UserController@getProfile"));
        Session::save();
        $user = $this->auth_service->getUserById($user_id);
        $hint = $user ? $user->getEmail() : null;
        return Redirect::action("UserController@getLogin", $hint ? ['login_hint' => $hint] : []);
    }

    /**
     * Aborts the whole sign-in: the login strategy answers the relying party
     * (e.g. access_denied for OAuth2/OIDC).
     */
    public function cancelLogin()
    {
        $this->clearPendingLoginState();

        return $this->login_strategy->cancelLogin();
    }

    /**
     * Backs the login SPA's "Cancel" / "sign in using a different e-mail": back
     * to the e-mail/password screen (SDS idp-mfa.md §4.10.1) without aborting the
     * relying party's request - cancelLogin() would make the grant forget the
     * OAuth2 memento, so the next login would land on the profile instead of the RP.
     */
    public function resetLogin()
    {
        $this->clearPendingLoginState();

        return $this->ok();
    }

    private function clearPendingLoginState(): void
    {
        // Pending MFA challenges must be invalidated server-side, not just in the
        // client's view - otherwise an OTP issued before cancel/reset can still
        // complete a login the user explicitly abandoned.
        $method = Session::get('mfa_method');
        if (!is_null($method)) {
            MFAChallengeStrategyFactory::create($method)->clearPendingState();
        }
        $this->clearMFAUISessionState();
    }

    use JsonResponses;

    use MFACookieManager;

    /**
     * @return \Illuminate\Http\JsonResponse|mixed
     */
    public function getAccount()
    {
        try {
            $email = Request::input("email", "");
            if (empty($email)) {
                throw new ValidationException("empty email.");
            }

            $user = $this->auth_service->getUserByUsername($email);

            if (is_null($user))
                throw new EntityNotFoundException();

            return $this->ok(
                [
                    'is_active' => $user->isActive(),
                    'is_verified' => $user->isEmailVerified(),
                    'pic' => $user->getPic(),
                    'full_name' => $user->getFullName(),
                    'has_password_set' => $user->hasPasswordSet(),
                ]
            );
        } catch (ValidationException $ex) {
            Log::warning($ex);
            return $this->error412($ex->getMessages());
        } catch (EntityNotFoundException $ex) {
            Log::warning($ex);
            return $this->error404();
        } catch (Exception $ex) {
            Log::error($ex);
            return $this->error500($ex);
        }
    }

    /**
     * @return \Illuminate\Http\JsonResponse|mixed
     */
    public function emitOTP()
    {
        try {

            $username = Request::input("username", "");
            $connection = Request::input("connection", "");
            $send = Request::input("send", "");

            if (empty($username)) {
                throw new ValidationException("empty username param.");
            }

            if (empty($connection)) {
                throw new ValidationException("empty connectin param.");
            }

            if (empty($send)) {
                throw new ValidationException("empty send param.");
            }

            $client = null;

            // check if we have a former oauth2 request
            if ($this->oauth2_memento_service->exists()) {

                Log::debug("UserController::getOTP exist a oauth auth request on session");

                $oauth_auth_request = OAuth2AuthorizationRequestFactory::getInstance()->build
                (
                    OAuth2Message::buildFromMemento($this->oauth2_memento_service->load())
                );

                if ($oauth_auth_request->isValid()) {

                    $client_id = $oauth_auth_request->getClientId();

                    $client = $this->client_repository->getClientById($client_id);
                    if (is_null($client))
                        throw new ValidationException("Client does not exists.");

                    $this->oauth2_memento_service->serialize($oauth_auth_request->getMessage()->createMemento());
                }
            }

            $otp = $this->token_service->createOTPFromPayload([
                OAuth2Protocol::OAuth2PasswordlessConnection => $connection,
                OAuth2Protocol::OAuth2PasswordlessSend => $send,
                OAuth2Protocol::OAuth2PasswordlessEmail => ($connection == OAuth2Protocol::OAuth2PasswordlessConnectionEmail) ? $username : null,
                OAuth2Protocol::OAuth2PasswordlessPhoneNumber => ($connection == OAuth2Protocol::OAuth2PasswordlessConnectionSMS) ? $username : null
            ], $client);

            // Restore-on-refresh: a subsequent GET /login can rehydrate the OTP
            // screen from session instead of dropping back to the email form -
            // same mechanism postLogin()'s MFA challengeRequired() branch already
            // uses. user_verified is set unconditionally (not inside the
            // existing-user lookup below) because loginWithOTP() auto-registers
            // brand-new emails at redemption time; gating it on an existing user
            // would silently break refresh-restoration for first-time passwordless
            // users.
            $existing_user = $this->auth_service->getUserByUsername($username);
            Session::put('flow', IAuthService::AuthenticationFlowPasswordless);
            Session::put('username', $username);
            Session::put('user_verified', true);
            // Mirrors login.js's emitOtpAction(), which falls back to the
            // submitted email as the chip's display name when there's no real
            // full name yet - persisting the same fallback here keeps the
            // identity chip (visible right after opting into OTP) from
            // vanishing on a refresh for a not-yet-registered email.
            Session::put('user_fullname', !is_null($existing_user) ? $existing_user->getFullName() : $username);
            Session::put('otp_length', $otp->getLength());
            Session::put('otp_lifetime', $otp->getLifetime());
            Session::put('otp_issued_at', $otp->getCreatedAt()?->getTimestamp() ?? time());
            if (!is_null($existing_user)) {
                Session::put('user_pic', $existing_user->getPic());
                Session::put('user_is_active', $existing_user->isActive() ? 1 : 0);
            }

            return $this->created([
                'otp_length' => $otp->getLength(),
                'otp_lifetime' => $otp->getLifetime(),
            ]);
        } catch (ValidationException $ex) {
            Log::warning($ex);
            return $this->error412($ex->getMessages());
        } catch (EntityNotFoundException $ex) {
            Log::warning($ex);
            return $this->error404();
        } catch (Exception $ex) {
            Log::error($ex);
            return $this->error500($ex);
        }
    }

    /**
     * @return \Illuminate\Http\JsonResponse|mixed
     */
    public function resendVerificationEmail(LaravelRequest $request)
    {
        try {
            $payload = $request->all();
            $validator = Validator::make($payload, [
                'email' => 'required|string|email|max:255'
            ]);

            if (!$validator->passes()) {
                return $this->error412($validator->getMessageBag()->getMessages());
            }
            $this->auth_user_service->resendVerificationEmail($payload);
            return $this->ok();
        }
        catch (ValidationException $ex) {
            Log::warning($ex);
            return $this->error412($ex->getMessages());
        }
        catch (EntityNotFoundException $ex) {
            Log::warning($ex);
            return $this->error404();
        }
        catch (Exception $ex) {
            Log::error($ex);
            return $this->error500($ex);
        }
    }

    public function postLogin()
    {
        $max_login_attempts_2_show_captcha = $this->server_configuration_service->getConfigValue("MaxFailed.LoginAttempts.2ShowCaptcha");
        $max_login_failed_attempts = intval($this->server_configuration_service->getConfigValue("MaxFailed.Login.Attempts"));
        // the account's failed logins, for the lockout warning on the login form
        $login_attempts                    = 0;
        // the failed logins that decide the captcha (ILoginCaptchaGateService)
        $captcha_attempts                  = 0;
        // the username this attempt is counted for, and whether it is still to be ended
        $captcha_username                  = null;
        $captcha_attempt_open              = false;
        $username                          = '';
        $user = null;

        try
        {

            $data = Request::all();

            if (isset($data['username']))
                $data['username'] = trim($data['username']);

            if (isset($data['password']))
                $data['password'] = trim($data['password']);

            // Only server-side counters decide the captcha: a counter sent in the request
            // body could be left out or set to zero by the client. The attempt is counted
            // before the credentials are checked, so logins that run at the same time from
            // other sessions do not all get the count from before them.
            $captcha_username = is_string($data['username'] ?? null) ? $data['username'] : null;
            $captcha_attempts = $this->login_captcha_gate_service->reserveAttempt($captcha_username);
            $captcha_attempt_open = true;
            // Build the validation constraint set.
            $rules = [
                'username' => 'required|email',
                'password' => 'required',
                'flow' => 'required|in:otp,password',
                'connection' => 'sometimes|string|in:sms,email',
            ];

            if ($captcha_attempts >= $max_login_attempts_2_show_captcha) {
                $rules['cf-turnstile-response'] = ['required', new Turnstile()];
            }
            // Create a new validator instance.
            $validator = Validator::make($data, $rules);

            if ($validator->passes()) {

                $username = $data['username'];
                $password = $data['password'];
                $flow     = $data['flow'];
                $remember = Request::input("remember");
                $remember = !is_null($remember);
                $connection = $data['connection'] ?? null;

                try {
                    if ($flow == IAuthService::AuthenticationFlowPassword) {
                        // Validate credentials WITHOUT establishing a session, so the
                        // MFA gate can run before the user is authenticated.
                        $user = $this->auth_service->validateCredentials($username, $password);
                        // the password is proven: the 2FA challenge has its own rate limits
                        $this->login_captcha_gate_service->registerSuccessfulLogin($captcha_username);
                        $captcha_attempt_open = false;

                        $cookieToken = $this->getCookieToken();

                        $payload = $this->two_factor_challenge_service->issueChallengeIfRequired($user, $cookieToken, $remember);
                        if (!is_null($payload)) {
                            // The password step now submits as a native form POST, so this
                            // response is a fresh page load, not a client-side transition -
                            // without these, the React app remounts with no identity state
                            // at all (no chip, and Cancel/session-expiry can't return to the
                            // password screen because it looks like the user was never
                            // verified). Same fields/getters as the AuthenticationException
                            // errorLogin() branch below.
                            $payload = array_merge($payload, [
                                'username'       => $username,
                                'user_fullname'  => $user->getFullName(),
                                'user_pic'       => $user->getPic(),
                                'user_verified'  => true,
                                'user_is_active' => $user->isActive() ? 1 : 0,
                            ]);

                            return $this->login_strategy->challengeRequired($payload);
                        }

                        // No challenge required: establish the session and continue.
                        $this->auth_service->loginUser($user, $remember);
                        return $this->login_strategy->postLogin();
                    }

                    if ($flow == IAuthService::AuthenticationFlowPasswordless) {

                        $client = $this->resolveClientFromMemento();

                        $otpClaim = OAuth2OTP::fromParams($username, $connection, $password);
                        $this->auth_service->loginWithOTP($otpClaim, $client);
                        $this->login_captcha_gate_service->registerSuccessfulLogin($captcha_username);
                        $captcha_attempt_open = false;
                        // this runs in the user's browser, unlike grant_type=passwordless at the token endpoint
                        $this->auth_service->registerBrowserSignIn($this->auth_service->getCurrentUser());
                        // A completed login must not leave the OTP screen restorable
                        // on a later refresh - same identity-leakage concern already
                        // fixed for the MFA flow's verify2FA()/verify2FARecovery().
                        $this->clearMFAUISessionState();
                        return $this->login_strategy->postLogin();
                    }
                } catch (AuthenticationException $ex) {
                    // failed login attempt...
                    // counted the same way for every username, whether the account exists or not
                    $captcha_attempts = $this->login_captcha_gate_service->registerFailedAttempt($captcha_username);
                    $captcha_attempt_open = false;
                    $user = $this->auth_service->getUserByUsername($username);
                    if (!is_null($user)) {
                        $login_attempts = $user->getLoginFailedAttempt();
                    }

                    return $this->login_strategy->errorLogin
                    (
                        [
                            'max_login_attempts_2_show_captcha' => $max_login_attempts_2_show_captcha,
                            'max_login_failed_attempts' => $max_login_failed_attempts,
                            'login_attempts' => $login_attempts,
                            ILoginCaptchaGateService::CaptchaAttemptsSessionKey => $captcha_attempts,
                            'error_message' => $ex->getMessage(),
                            'user_fullname' => !is_null($user) ? $user->getFullName() : "",
                            'user_pic' => !is_null($user) ? $user->getPic(): "",
                            'user_verified' => true,
                            'username' => $username,
                            'flow' => $flow,
                            'user_is_active' => !is_null($user) ? ($user->isActive() ? 1 : 0) : 0
                        ]
                    );
                }

            }

            // validator errors
            $response_data =    [
                'max_login_attempts_2_show_captcha' => $max_login_attempts_2_show_captcha,
                'max_login_failed_attempts'         => $max_login_failed_attempts,
                'login_attempts'                    => $login_attempts,
                ILoginCaptchaGateService::CaptchaAttemptsSessionKey => $captcha_attempts,
                'validator'                         => $validator,
            ];

            if (is_null($user) && isset($data['username'])) {
                $user = $this->auth_service->getUserByUsername($data['username']);
            }

            if(!is_null($user)){
                $response_data['login_attempts'] = $user->getLoginFailedAttempt();
                // keeps the login on this user: without it the account chooser gate would
                // take a guest with remembered accounts away from the error
                $response_data['username'] = $user->getEmail();
                $response_data['user_fullname'] = $user->getFullName();
                $response_data['user_pic'] = $user->getPic();
                $response_data['user_verified'] = 1;
                $response_data['user_is_active'] = $user->isActive() ? 1 : 0;
            }

            return $this->login_strategy->errorLogin
            (
                $response_data
            );

        } catch (UnverifiedEmailMemberException $ex1) {
            Log::warning($ex1);

            $captcha_attempts = $this->login_captcha_gate_service->registerFailedAttempt($captcha_username);
            $captcha_attempt_open = false;
            $user = $this->auth_service->getUserByUsername($username);

            $response_data =    [
                'max_login_attempts_2_show_captcha' => $max_login_attempts_2_show_captcha,
                'max_login_failed_attempts'         => $max_login_failed_attempts,
                'login_attempts'                    => $login_attempts,
                ILoginCaptchaGateService::CaptchaAttemptsSessionKey => $captcha_attempts,
                'username'                          => $username,
                'error_message'                     => $ex1->getMessage(),
            ];

            if (is_null($user) && isset($data['username'])) {
                $user = $this->auth_service->getUserByUsername($data['username']);
            }

            if(!is_null($user)){
                $response_data['user_fullname'] = $user->getFullName();
                $response_data['user_pic'] = $user->getPic();
                $response_data['user_verified'] = 1;
                $response_data['user_is_active'] = $user->isActive() ? 1 : 0;
            }

            return $this->login_strategy->errorLogin
            (
                $response_data
            );
        } catch (AuthenticationException $ex2) {
            Log::warning($ex2);
            return Redirect::action('UserController@getLogin');
        } catch (Exception $ex) {
            Log::error($ex);
            return Redirect::action('UserController@getLogin');
        } finally {
            // a validation error or an error before the credential check: not a failed login
            if ($captcha_attempt_open) {
                $this->login_captcha_gate_service->releaseAttempt($captcha_username);
            }
        }
    }

    /**
     * Resolves the OAuth2 client from a former authorization request stored in
     * the session memento, if any. Returns null when there is no pending OAuth2
     * request (e.g. plain IdP login).
     *
     * @return Client|null
     * @throws ValidationException
     */
    private function resolveClientFromMemento(): ?Client
    {
        if (!$this->oauth2_memento_service->exists()) {
            return null;
        }

        Log::debug("UserController::resolveClientFromMemento exist a oauth auth request on session");

        $oauth_auth_request = OAuth2AuthorizationRequestFactory::getInstance()->build
        (
            OAuth2Message::buildFromMemento($this->oauth2_memento_service->load())
        );

        if (!$oauth_auth_request->isValid()) {
            return null;
        }

        $client = $this->client_repository->getClientById($oauth_auth_request->getClientId());
        if (is_null($client))
            throw new ValidationException("client does not exists");

        $this->oauth2_memento_service->serialize($oauth_auth_request->getMessage()->createMemento());

        return $client;
    }

    /**
     * Verifies a 2FA OTP challenge and, on success, establishes the session.
     *
     * @return \Illuminate\Http\JsonResponse|mixed
     */
    public function verify2FA()
    {
        try {
            $data = Request::all();
            $validator = Validator::make($data, [
                'otp_value'    => 'required|string',
                'method'       => 'required|string|in:' . implode(',', User::ValidMFAMethods),
                'trust_device' => 'sometimes|boolean',
            ]);

            if (!$validator->passes()) {
                return $this->error412($validator->getMessageBag()->getMessages());
            }

            $method       = $data['method'];
            $otp_value     = $data['otp_value'];
            $trust_device  = Request::boolean('trust_device');

            $strategy = MFAChallengeStrategyFactory::create($method);
            $pending  = $strategy->getPendingState();

            if (is_null($pending)) {
                return $this->mfaSessionExpired();
            }

            $user = $this->auth_service->getUserById($pending->getUserId());
            if (is_null($user) || !$user->isTwoFactorMethodEnabled($method)) {
                $strategy->clearPendingState();
                return $this->mfaSessionExpired();
            }

            // Scope verification to the client the challenge was issued for.
            $client = $this->resolveClientFromMemento();

            try {
                // Commits the OTP redeem (+ sibling revoke) in its own tx. The
                // session, trusted-device enrollment and audit are applied below
                // as separate post-verification steps.
                $this->auth_service->verifyMFAChallenge(
                    $user,
                    $strategy,
                    $otp_value,
                    $client
                );
            } catch (AuthenticationException $ex) {
                Log::warning($ex);
                // Re-fetch user: the transaction service clears the EM when the outermost transaction fails, detaching the entity.
                $userId = $pending->getUserId();
                $user = $this->auth_service->getUserById($userId) ?? $user;
                // Best-effort: an audit-logging failure here must not turn a
                // clean 401 into a 500 (which would also drop the error_code
                // the rate-limit middleware keys its failure count on).
                try {
                    $this->two_factor_audit_service->log(
                        $user,
                        TwoFactorAuditLog::EventChallengeFailed,
                        $method,
                        IPHelper::getUserIp()
                    );
                } catch (\Throwable $auditEx) {
                    Log::warning($auditEx);
                }
                return $this->unauthorized(['error_code' => MFAConstants::ERROR_CODE_VERIFICATION_FAILED]);
            }

            // Second factor verified: establish the session.
            $this->auth_service->loginUser($user, $pending->shouldRemember());
            $this->markMFACompleted($user);

            if ($trust_device) {
                // Best-effort: the OTP is already redeemed and the session
                // established, so a trusted-device enrollment failure must not
                // 500 the user (which would lock them out on retry against a
                // burned OTP). Log and continue; the device just isn't remembered.
                try {
                    $this->queueDeviceTrustCookie($user);
                } catch (\Throwable $ex) {
                    Log::warning($ex);
                }
            }

            $strategy->clearPendingState();
            $this->clearMFAUISessionState();

            try {
                $this->two_factor_audit_service->log(
                    $user,
                    TwoFactorAuditLog::EventChallengeSucceeded,
                    $method,
                    IPHelper::getUserIp()
                );
            } catch (\Throwable $ex) {
                Log::warning($ex);
            }

            // Return the same-origin post-login destination as data instead of a raw
            // redirect for this XHR to follow: postLogin() can chain into a cross-origin
            // hop (authorization code delivery to an already-consented OAuth2 client),
            // which no XHR/fetch can read past - and per InteractiveGrantType::handle()'s
            // consent-bypass branch, that hop also consumes the OAuth2 memento as a side
            // effect, so a silently-failed XHR follow-through burns the authorization
            // code with no way to recover it client-side. A real top-level navigation to
            // this URL lets the browser complete that chain natively instead - CORS never
            // applies to page navigations, only to XHR/fetch.
            // The recovery-codes standing rides along so the login page knows when
            // to show the enrollment modal (recovery_codes_enrollment_required).
            $redirect = $this->login_strategy->postLogin();
            return $this->ok(array_merge(
                [
                    'redirect_url' => $redirect->getTargetUrl(),
                    // Auth::login() regenerates the session id AND its CSRF token
                    // (SessionGuard::updateSession() -> Store::regenerate()), so the
                    // token the login page was rendered with is stale from here on.
                    // The enrollment calls the page makes next (enroll / acknowledge)
                    // must send this one.
                    'csrf_token'   => csrf_token(),
                ],
                $this->recoveryCodesStatusOrEmpty($user)
            ));
        } catch (ValidationException $ex) {
            Log::warning($ex);
            return $this->error412($ex->getMessages());
        } catch (Exception $ex) {
            Log::error($ex);
            return $this->error500($ex);
        }
    }

    /**
     * Verifies a 2FA recovery code and, on success, establishes the session.
     *
     * @return \Illuminate\Http\JsonResponse|mixed
     */
    public function verify2FARecovery()
    {
        try {
            $data = Request::all();
            $validator = Validator::make($data, [
                'recovery_code' => 'required|string',
            ]);

            if (!$validator->passes()) {
                return $this->error412($validator->getMessageBag()->getMessages());
            }

            $recovery_code = $data['recovery_code'];

            // Recovery-code handling lives in the base strategy; session keys are
            // method-agnostic, so any concrete strategy can read the pending state.
            $strategy = MFAChallengeStrategyFactory::create(User::MFAMethod_OTP);
            $pending  = $strategy->getPendingState();

            if (is_null($pending)) {
                return $this->mfaSessionExpired();
            }

            $user = $this->auth_service->getUserById($pending->getUserId());
            if (is_null($user)) {
                $strategy->clearPendingState();
                return $this->mfaSessionExpired();
            }

            // Same guard verify2FA() applies before redeeming: a pending OAuth2
            // authorization request must still resolve to an existing client,
            // or the single-use recovery code would be burned (and a session
            // established) for an authorization request that can only fail at
            // the /oauth2/auth hop. Recovery-code checking itself is
            // client-agnostic, so the resolved client is not passed down.
            $this->resolveClientFromMemento();

            try {
                $this->auth_service->verifyMFARecoveryCode($user, $strategy, $recovery_code);
            } catch (AuthenticationException $ex) {
                Log::warning($ex);
                // Re-fetch user: the transaction service clears the EM when the outermost transaction fails, detaching the entity.
                $userId = $pending->getUserId();
                $user = $this->auth_service->getUserById($userId) ?? $user;
                // Best-effort: see verify2FA() for rationale.
                try {
                    $this->two_factor_audit_service->log(
                        $user,
                        TwoFactorAuditLog::EventChallengeFailed,
                        TwoFactorAuditLog::MethodRecovery,
                        IPHelper::getUserIp()
                    );
                } catch (\Throwable $auditEx) {
                    Log::warning($auditEx);
                }
                return $this->unauthorized(['error_code' => MFAConstants::ERROR_CODE_INVALID_RECOVERY]);
            }

            $this->auth_service->loginUser($user, $pending->shouldRemember());
            $this->markMFACompleted($user);
            $strategy->clearPendingState();
            $this->clearMFAUISessionState();

            // Best-effort: the recovery code is already redeemed and the session
            // established, so an audit-logging failure must not 500 the user
            // (which would strand them after burning their last-resort code).
            try {
                $this->two_factor_audit_service->log(
                    $user,
                    TwoFactorAuditLog::EventRecoveryUsed,
                    TwoFactorAuditLog::MethodRecovery,
                    IPHelper::getUserIp()
                );
            } catch (\Throwable $ex) {
                Log::warning($ex);
            }

            // See verify2FA() for rationale: return the destination as data so a real
            // top-level navigation (not this XHR) performs any cross-origin hop. The
            // recovery-codes standing rides along so the login page can warn the user
            // when they've just burned into their last few codes (see RecoveryCodesStatus).
            $redirect = $this->login_strategy->postLogin();
            return $this->ok(array_merge(
                [
                    'redirect_url' => $redirect->getTargetUrl(),
                    // Auth::login() regenerates the session id AND its CSRF token
                    // (SessionGuard::updateSession() -> Store::regenerate()), so the
                    // token the login page was rendered with is stale from here on.
                    // The enrollment calls the page makes next (enroll / acknowledge)
                    // must send this one.
                    'csrf_token'   => csrf_token(),
                ],
                $this->recoveryCodesStatusOrEmpty($user)
            ));
        } catch (ValidationException $ex) {
            Log::warning($ex);
            return $this->error412($ex->getMessages());
        } catch (Exception $ex) {
            Log::error($ex);
            return $this->error500($ex);
        }
    }

    /**
     * Records that this session just completed a real 2FA challenge for the user
     * (SDS idp-mfa.md §4.10.3). Called only by verify2FA / verify2FARecovery,
     * after AuthService::loginUser() succeeded: Auth::login() migrates the
     * session id but keeps its data, so the key survives, and writing it before a
     * failed login would leave a stale marker. It bounds the window in which the
     * enrollment endpoint may generate a batch without the password. Trusted-device
     * sign-ins and every other session establishment never write it.
     */
    private function markMFACompleted(User $user): void
    {
        Session::put(MFAConstants::SESSION_KEY_COMPLETED_AT, [
            'user_id' => $user->getId(),
            'at'      => time(),
        ]);
    }

    /**
     * Re-issues a 2FA challenge for the pending login and returns the challenge payload.
     *
     * @return \Illuminate\Http\JsonResponse|mixed
     */
    public function resend2FA()
    {
        try {
            $data = Request::all();
            $validator = Validator::make($data, [
                'method' => 'required|string|in:' . implode(',', User::ValidMFAMethods),
            ]);

            if (!$validator->passes()) {
                return $this->error412($validator->getMessageBag()->getMessages());
            }

            $method   = $data['method'];
            $strategy = MFAChallengeStrategyFactory::create($method);
            $pending  = $strategy->getPendingState();

            if (is_null($pending)) {
                return $this->mfaSessionExpired();
            }

            $user = $this->auth_service->getUserById($pending->getUserId());
            if (is_null($user) || !$user->isTwoFactorMethodEnabled($method)) {
                $strategy->clearPendingState();
                return $this->mfaSessionExpired();
            }

            $payload = $this->auth_service->resendMFAChallenge($user, $strategy, $this->resolveClientFromMemento(), $pending->shouldRemember());

            // Keep the refresh-restorable session state in sync with the
            // fresh challenge (e.g. otp_lifetime countdown resets on resend,
            // mfa_method changes if this resend is actually a method switch).
            Session::put('mfa_method', $method);
            if (isset($payload['otp_length'])) {
                Session::put('otp_length', $payload['otp_length']);
            }
            if (isset($payload['otp_lifetime'])) {
                Session::put('otp_lifetime', $payload['otp_lifetime']);
            }
            if (isset($payload['otp_issued_at'])) {
                Session::put('otp_issued_at', $payload['otp_issued_at']);
            }

            // Best-effort: the challenge was already re-issued and the OTP
            // sent, so an audit-logging failure must not 500 the user out of
            // the payload they need to complete verification.
            try {
                $this->two_factor_audit_service->log(
                    $user,
                    TwoFactorAuditLog::EventChallengeIssued,
                    $method,
                    IPHelper::getUserIp()
                );
            } catch (\Throwable $ex) {
                Log::warning($ex);
            }

            return $this->ok($payload);
        } catch (ValidationException $ex) {
            Log::warning($ex);
            return $this->error412($ex->getMessages());
        } catch (Exception $ex) {
            Log::error($ex);
            return $this->error500($ex);
        }
    }

    /**
     * @return \Illuminate\Http\JsonResponse
     */
    private function mfaSessionExpired()
    {
        $this->clearMFAUISessionState();
        return $this->unauthorized(['error_code' => MFAConstants::ERROR_CODE_SESSION_EXPIRED]);
    }

    /**
     * Recovery-codes standing for the post-verification response, best-effort.
     * Callers only reach this once the second factor is redeemed, the session is
     * established and postLogin() may already have consumed the OAuth2 memento,
     * so a failure here must not turn the sign-in into a 500 that drops
     * redirect_url. The login page navigates directly when the fields are absent.
     *
     * @param User $user
     * @return array<string,int> RecoveryCodesStatus::toArray(), or [] on failure
     */
    private function recoveryCodesStatusOrEmpty(User $user): array
    {
        try {
            return $this->recovery_code_service->getStatus($user)->toArray();
        } catch (\Throwable $ex) {
            Log::warning($ex);
            return [];
        }
    }

    /**
     * Clears the UI-restoration session keys written when a challenge is
     * issued (see postLogin()'s mfa_required branch). Companion to
     * IMFAChallengeStrategy::clearPendingState(), which only owns the
     * 2fa_* pending-state keys.
     *
     * @return void
     */
    private function clearMFAUISessionState(): void
    {
        Session::forget('flow');
        Session::forget('mfa_method');
        Session::forget('otp_length');
        Session::forget('otp_lifetime');
        Session::forget('otp_issued_at');
        Session::forget('error_code');
        // Identity/display fields written by postLogin()'s challengeRequired()
        // payload (needed only to hydrate the React app on the initial
        // post-redirect GET /login mount) - must not survive cancel/verify
        // success/session-expiry, or a later visitor on the same browser
        // session inherits the previous attempt's identity.
        Session::forget('username');
        Session::forget('user_fullname');
        Session::forget('user_pic');
        Session::forget('user_verified');
        Session::forget('user_is_active');
    }

    /**
     * @return \Illuminate\Http\Response|mixed
     */
    public function getConsent()
    {
        Log::debug("UserController::getConsent");
        if (is_null($this->consent_strategy)) {

            Log::warning(sprintf("UserController::getConsent consent strategy is null. request %s %s", Request::method(), Request::path()));
            return Response::view
            (
                'errors.400',
                [
                    'error' => "Bad Request",
                    'error_description' => "Generic Error"
                ],
                400
            );
        }
        return $this->consent_strategy->getConsent();
    }

    /**
     * "Not you? Switch account" on the OAuth2 consent screen.
     * @return \Illuminate\Http\RedirectResponse|\Illuminate\Http\Response|mixed
     */
    public function switchAccount()
    {
        if (!($this->consent_strategy instanceof OAuth2ConsentStrategy)) {
            Log::warning(sprintf("UserController::switchAccount no OAuth2 consent strategy. request %s %s", Request::method(), Request::path()));
            return Response::view
            (
                'errors.400',
                [
                    'error' => "Bad Request",
                    'error_description' => "Generic Error"
                ],
                400
            );
        }
        return $this->consent_strategy->switchAccount();
    }

    /**
     * @return \Illuminate\Http\RedirectResponse|\Illuminate\Http\Response|mixed
     */
    public function postConsent()
    {
        try {
            $data = Request::all();
            $rules = array
            (
                'trust' => 'required|oauth2_trust_response',
            );
            // Create a new validator instance.
            $validator = Validator::make($data, $rules);
            if ($validator->passes()) {
                if (is_null($this->consent_strategy)) {

                    Log::error(sprintf("UserController::postConsent consent strategy is null. request %s %s", Request::method(), Request::path()));

                    return Response::view
                    (
                        'errors.400',
                        [
                            'error' => "Bad Request",
                            'error_description' => "Generic Error"
                        ],
                        400
                    );
                }

                return $this->consent_strategy->postConsent(Request::input("trust"));
            }
            return Redirect::action('UserController@getConsent')->withErrors($validator);
        } catch (Exception $ex) {
            Log::error($ex);
            return Redirect::action('UserController@getConsent');
        }
    }

    public function getIdentity($identifier)
    {
        try {
            $user = $this->auth_service->getUserByOpenId($identifier);
            if (is_null($user)) {
                return View::make("errors.404");
            }

            if ($this->isDiscoveryRequest()) {
                /*
                * If the Claimed Identifier was not previously discovered by the Relying Party
                * (the "openid.identity" in the request was "http://specs.openid.net/auth/2.0/identifier_select"
                * or a different Identifier, or if the OP is sending an unsolicited positive assertion),
                * the Relying Party MUST perform discovery on the Claimed Identifier in
                * the response to make sure that the OP is authorized to make assertions about the Claimed Identifier.
                */
                return $this->discovery->user($identifier);
            }

            $redirect = Session::get(Authenticate::BackurlSessionKey);
            if (!empty($redirect)) {
                Session::forget(Authenticate::BackurlSessionKey);
                Session::save();
                return Redirect::to($redirect);
            }

            $current_user = $this->auth_service->getCurrentUser();
            $another_user = false;
            if ($current_user && $current_user->getIdentifier() != $user->getIdentifier()) {
                $another_user = true;
            }

            $assets_url = $this->utils_configuration_service->getConfigValue("Assets.Url");
            $pic_url = $user->getPic();
            $pic_url = str_contains($pic_url, 'http') ? $pic_url : $assets_url . $pic_url;

            $params = [
                'show_fullname' => $user->getShowProfileFullName(),
                'username' => $user->getFullName(),
                'show_email' => $user->getShowProfileEmail(),
                'email' => $user->getEmail(),
                'identifier' => $user->getIdentifier(),
                'show_pic' => $user->getShowProfilePic(),
                'pic' => $pic_url,
                'another_user' => $another_user,
            ];

            return View::make("identity", $params);
        } catch (Exception $ex) {
            Log::error($ex);
            return View::make("errors.404");
        }
    }

    public function logout()
    {
        $user = $this->auth_service->getCurrentUser();
        // RevokeUserGrantsOnExplicitLogout::dispatch($user)->afterResponse();
        $this->auth_service->signOut();
        return Redirect::action("UserController@getLogin");
    }

    public function getProfile()
    {
        $user = $this->auth_service->getCurrentUser();
        $sites = $user->getTrustedSites();
        $actions = $user->getLatestNActions(10);

        // init database
        $isoCodes = new IsoCodesFactory();

        // get languages database
        $languages = $isoCodes->getLanguages()->toArray();
        $lang2Code = [];
        foreach ($languages as $lang) {
            if (!empty($lang->getAlpha2()))
                $lang2Code[] = $lang;
        }

        $status = $this->recovery_code_service->getStatus($user);
        $window_open = $this->recovery_code_service->isWithinEnrollmentWindow($user);

        return View::make("profile", array_merge([
            'user' => json_encode(SerializerRegistry::getInstance()->getSerializer(
                $user, SerializerRegistry::SerializerType_Admin)->serialize()),
            "openid_url" => $this->server_configuration_service->getUserIdentityEndpointURL($user->getIdentifier()),
            "sites" => $sites,
            'actions' => $actions,
            'countries' => CountryList::getCountries(),
            'languages' => $lang2Code,
            // the stored flag, not the effective requirement: the profile needs to tell a
            // self-enrolled user (can turn it off) from one enforced by group (cannot)
            'two_factor_enabled' => $user->isTwoFactorEnabled(),
            'two_factor_enforced' => $user->isTwoFactorEnforcedByGroup(),
            // the global kill-switch: while it is off no sign-in is challenged and the profile
            // says so instead of presenting the stored setting as in force
            'two_factor_globally_enabled' => (bool) config('two_factor.enabled', true),
            // The session completed a 2FA challenge within the enrollment window:
            // a batch can be generated without the password.
            'recovery_codes_window_open' => $window_open,
            // Enrollment is required AND reachable now: the panel offers "Set up recovery codes".
            'recovery_codes_enrollment_available' => $status->isEnrollmentRequired() && $window_open,
        ], $status->toArray()));
    }

    public function deleteTrustedSite($id)
    {
        $this->trusted_sites_service->delete($id);
        return Redirect::action("UserController@getProfile");
    }

}