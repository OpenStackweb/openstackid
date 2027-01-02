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

use Auth\User;
use Database\Seeders\TestSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use jwa\JSONWebSignatureAndEncryptionAlgorithms;
use jwe\IJWE;
use jwe\impl\JWEFactory;
use jwe\impl\specs\JWE_ParamsSpecification;
use jwk\impl\OctetSequenceJWKFactory;
use jwk\impl\OctetSequenceJWKSpecification;
use jwk\impl\RSAJWKFactory;
use jwk\impl\RSAJWKPEMPrivateKeySpecification;
use jwk\JSONWebKeyPublicKeyUseValues;
use jwk\JSONWebKeyTypes;
use jws\IJWS;
use jws\impl\specs\JWS_ParamsSpecification;
use jws\JWSFactory;
use jwt\impl\JWTClaimSet;
use LaravelDoctrine\ORM\Facades\EntityManager;
use Models\OAuth2\ServerPrivateKey;
use OAuth2\OAuth2Protocol;
use OAuth2\Services\IPrincipalService;
use OpenId\Services\IUserService;
use PHPUnit\Framework\Attributes\DataProvider;
use utils\factories\BasicJWTFactory;
use utils\json_types\JsonValue;
use utils\json_types\NumericDate;
use utils\json_types\StringOrURI;
use Utils\Services\IAuthService;
use Utils\Services\ICacheService;
use Utils\Services\UtilsServiceCatalog;

/**
 * Class OIDCColdSessionReloadTest
 *
 * Covers the native-app SSO handoff scenario: an id_token minted through a
 * back-channel authorization-code exchange (no browser cookies, as a native
 * app does it) is later presented as id_token_hint on /oauth2/auth from a
 * brand-new cold session. processUserHint() must reload the OP session via
 * the token's jti (AuthService::reloadSession) and authenticate the user
 * without any credential prompt.
 */
final class OIDCColdSessionReloadTest extends OpenStackIDBaseTestCase
{
    use \Tests\Concerns\FakesSocialLogin;

    const ClientId     = '.-_~87D8/Vcvr6fvQbH4HyNgwTlfSyQ3x.openstack.client';
    const ClientSecret = 'ITc/6Y5N7kOtGKhgITc/6Y5N7kOtGKhgITc/6Y5N7kOtGKhgITc/6Y5N7kOtGKhg';
    const RedirectUri  = 'https://www.test.com/oauth2';
    const Scope        = 'openid profile email';

    /**
     * @var User
     */
    private $user;

    /**
     * The browser session mintIdTokenHint() authorized on. Not the one the id_token's jti
     * maps to: the code is exchanged on the token endpoint, in its own back-channel session.
     * @var string|null
     */
    private $browser_session_id = null;

    public function createApplication()
    {
        $app = parent::createApplication();
        $app->singleton(UtilsServiceCatalog::ServerConfigurationService, StubServerConfigurationService::class);
        return $app;
    }

    protected function prepareForTests(): void
    {
        parent::prepareForTests();
        $user_repository = EntityManager::getRepository(User::class);
        $this->user = $user_repository->findOneBy(['email' => 'sebastian@tipit.net']);
        Session::start();
    }

    protected function tearDown(): void
    {
        unset($_ENV['id.token.lifetime']);
        parent::tearDown();
    }

    /**
     * Point the session facade at a brand-new anonymous session WITHOUT
     * destroying the previous session's server-side data - a real cold
     * browser never touches sessions it does not own (flush/regenerate here
     * would wipe the very session the id_token's jti references).
     */
    private function startColdSession(): void
    {
        Session::save();
        Session::setId(Str::random(40));
        Session::start();
        Auth::logout();
    }

    private function authorizeParams(): array
    {
        return [
            'client_id'     => self::ClientId,
            'redirect_uri'  => self::RedirectUri,
            'response_type' => OAuth2Protocol::OAuth2Protocol_ResponseType_Code,
            'scope'         => self::Scope,
        ];
    }

    public function testColdSessionReloadFromBackChannelMintedIdTokenHint()
    {
        // Phase A - interactive "browser" session: user logged, consent granted,
        // auth code minted.
        $this->be($this->user);
        Session::put("openid.authorization.response", IAuthService::AuthorizationResponse_AllowOnce);

        $response = $this->action("POST", "OAuth2\OAuth2ProviderController@auth", $this->authorizeParams());

        $this->assertResponseStatus(302);
        $url = $response->getTargetUrl();
        $this->assertTrue(!str_contains($url, '/auth/login'), 'phase A must not require login');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertTrue(isset($query['code']) && !empty($query['code']), 'phase A must return an auth code');
        $code = $query['code'];

        // Phase B - back-channel exchange on a fresh cookie-less session,
        // exactly as a native app redeems the code.
        $this->startColdSession();

        $response = $this->action("POST", "OAuth2\OAuth2ProviderController@token",
            [
                'code'         => $code,
                'redirect_uri' => self::RedirectUri,
                'grant_type'   => OAuth2Protocol::OAuth2Protocol_GrantType_AuthCode,
            ],
            [], [], [],
            ["HTTP_Authorization" => " Basic " . base64_encode(self::ClientId . ':' . self::ClientSecret)]);

        $this->assertResponseStatus(200);
        $json = json_decode($response->getContent());
        $this->assertTrue(!empty($json->id_token), 'exchange must return an id_token');

        // RP-side unwrap: if the id_token is encrypted for the client, decrypt it
        // and use the inner JWS as hint (OIDC Core 3.1.2.1 id_token_hint rules).
        $id_token_hint = $json->id_token;
        $jwt = BasicJWTFactory::build($json->id_token);
        if ($jwt instanceof IJWE) {
            $recipient_key = RSAJWKFactory::build
            (
                new RSAJWKPEMPrivateKeySpecification
                (
                    TestSeeder::$client_private_key_1,
                    RSAJWKPEMPrivateKeySpecification::WithoutPassword,
                    $jwt->getJOSEHeader()->getAlgorithm()->getString()
                )
            );
            $recipient_key->setKeyUse(JSONWebKeyPublicKeyUseValues::Encryption)->setId('recipient_public_key');
            $jwt->setRecipientKey($recipient_key);
            $id_token_hint = $jwt->getPlainText();
            $jwt = BasicJWTFactory::build($id_token_hint);
        }
        $this->assertTrue($jwt instanceof IJWS);

        // Negative control - cold session, no hint: authorize must bounce to login.
        $this->startColdSession();

        $response = $this->action("POST", "OAuth2\OAuth2ProviderController@auth", $this->authorizeParams());

        $this->assertResponseStatus(302);
        $this->assertTrue(str_contains($response->getTargetUrl(), '/auth/login'),
            'cold session without hint must require login');

        // Phase C - cold session WITH the back-channel-minted id_token_hint:
        // reloadSession must authenticate the user and, with former consent on
        // file, redirect straight back with a fresh code. No login prompt.
        $this->startColdSession();

        $params = $this->authorizeParams();
        $params[OAuth2Protocol::OAuth2Protocol_IDTokenHint] = $id_token_hint;

        $response = $this->action("POST", "OAuth2\OAuth2ProviderController@auth", $params);

        $this->assertResponseStatus(302);
        $url = $response->getTargetUrl();
        $this->assertTrue(!str_contains($url, '/auth/login'),
            sprintf('cold session with id_token_hint must not require login, got %s', $url));
        $this->assertTrue(str_starts_with($url, self::RedirectUri),
            sprintf('must redirect back to client, got %s', $url));
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertTrue(isset($query['code']) && !empty($query['code']),
            'cold session with id_token_hint must yield a fresh auth code');

        // The OP session was effectively rebuilt: user is authenticated again.
        $this->assertTrue(Auth::check(), 'reloadSession must leave the user authenticated');
        $this->assertEquals($this->user->getId(), Auth::user()->getId());
    }

    /**
     * A real, correctly-signed id_token_hint whose exp has already passed
     * must not authenticate anyone. A verified signature only proves who
     * issued the token, not that it's still within its validity window -
     * this covers the claim-validation gap raised on PR #158.
     */
    public function testColdSessionRejectsExpiredIdTokenHint()
    {
        // A near-zero id_token lifetime lets a real, back-channel-minted
        // token expire almost immediately, without hand-forging a signature.
        $_ENV['id.token.lifetime'] = 1;

        $this->be($this->user);
        Session::put("openid.authorization.response", IAuthService::AuthorizationResponse_AllowOnce);

        $response = $this->action("POST", "OAuth2\OAuth2ProviderController@auth", $this->authorizeParams());
        parse_str(parse_url($response->getTargetUrl(), PHP_URL_QUERY), $query);
        $code = $query['code'];

        $this->startColdSession();

        $response = $this->action("POST", "OAuth2\OAuth2ProviderController@token",
            [
                'code'         => $code,
                'redirect_uri' => self::RedirectUri,
                'grant_type'   => OAuth2Protocol::OAuth2Protocol_GrantType_AuthCode,
            ],
            [], [], [],
            ["HTTP_Authorization" => " Basic " . base64_encode(self::ClientId . ':' . self::ClientSecret)]);

        $json = json_decode($response->getContent());
        $id_token_hint = $json->id_token;
        $jwt = BasicJWTFactory::build($json->id_token);
        if ($jwt instanceof IJWE) {
            $recipient_key = RSAJWKFactory::build
            (
                new RSAJWKPEMPrivateKeySpecification
                (
                    TestSeeder::$client_private_key_1,
                    RSAJWKPEMPrivateKeySpecification::WithoutPassword,
                    $jwt->getJOSEHeader()->getAlgorithm()->getString()
                )
            );
            $recipient_key->setKeyUse(JSONWebKeyPublicKeyUseValues::Encryption)->setId('recipient_public_key');
            $jwt->setRecipientKey($recipient_key);
            $id_token_hint = $jwt->getPlainText();
        }

        // Let the 1-second id_token_lifetime actually elapse.
        sleep(2);

        $this->startColdSession();

        $params = $this->authorizeParams();
        $params[OAuth2Protocol::OAuth2Protocol_IDTokenHint] = $id_token_hint;

        $response = $this->action("POST", "OAuth2\OAuth2ProviderController@auth", $params);

        $this->assertResponseStatus(302);
        $this->assertTrue(str_contains($response->getTargetUrl(), '/auth/login'),
            sprintf('an expired id_token_hint must require login, got %s', $response->getTargetUrl()));
        $this->assertFalse(Auth::check(), 'an expired id_token_hint must not authenticate anyone');
    }

    /**
     * The seeded test client signs its id_tokens with HS512 - i.e. with the
     * client secret, a key the client itself holds. A token minted with that
     * secret verifies exactly like an IDP-issued one, so it proves nothing
     * about who issued it. When its jti is not in the cache (never minted by
     * the IDP, or long evicted), reloadSession()'s sub-based fallback must NOT
     * turn it into a login for whatever user id the token names.
     */
    public function testColdSessionRejectsClientSignedIdTokenHintWhenJtiIsNotCached()
    {
        $alg = JSONWebSignatureAndEncryptionAlgorithms::HS512;

        $client_jwk = OctetSequenceJWKFactory::build(new OctetSequenceJWKSpecification(self::ClientSecret, $alg));
        $client_jwk->setKeyUse(JSONWebKeyPublicKeyUseValues::Signature);

        $now = time();
        $claim_set = new JWTClaimSet(
            new StringOrURI('https://idp.test'),
            new StringOrURI((string)$this->user->getId()),
            new StringOrURI(self::ClientId),
            new NumericDate($now),
            new NumericDate($now + 600),
            new JsonValue('never-cached-' . Str::random(16))
        );

        $forged_hint = JWSFactory::build(
            new JWS_ParamsSpecification($client_jwk, new StringOrURI($alg), $claim_set)
        )->toCompactSerialization();

        $this->startColdSession();

        $params = $this->authorizeParams();
        $params[OAuth2Protocol::OAuth2Protocol_IDTokenHint] = $forged_hint;

        $response = $this->action("POST", "OAuth2\OAuth2ProviderController@auth", $params);

        $this->assertResponseStatus(302);
        $this->assertTrue(str_contains($response->getTargetUrl(), '/auth/login'),
            sprintf('a client-signed id_token_hint with an unknown jti must require login, got %s', $response->getTargetUrl()));
        $this->assertFalse(Auth::check(), 'a client-signed id_token_hint must never authenticate anyone by sub');
    }

    /**
     * Phases A + B of the native-app handoff: the user is logged in a browser
     * session, consents, and a cookie-less back-channel exchange mints an
     * id_token. Returns the RP-side unwrapped id_token (a JWS), leaving the
     * Session facade on a cold session.
     */
    private function mintIdTokenHint(): string
    {
        $this->be($this->user);
        // what a real login registers (AuthService::loginUser): the session's principal
        // carries the op_browser_state that identifies this browser session across id rotations
        app(IPrincipalService::class)->register($this->user->getId(), time());
        Session::put("openid.authorization.response", IAuthService::AuthorizationResponse_AllowOnce);

        $this->action("POST", "OAuth2\OAuth2ProviderController@auth", $this->authorizeParams());
        $this->assertResponseStatus(302);
        parse_str(parse_url($this->response->getTargetUrl(), PHP_URL_QUERY), $query);
        $this->assertNotEmpty($query['code'] ?? null, 'must return an auth code');
        $this->browser_session_id = Session::getId();

        $this->startColdSession();

        $response = $this->action("POST", "OAuth2\OAuth2ProviderController@token",
            [
                'code'         => $query['code'],
                'redirect_uri' => self::RedirectUri,
                'grant_type'   => OAuth2Protocol::OAuth2Protocol_GrantType_AuthCode,
            ],
            [], [], [],
            ["HTTP_Authorization" => " Basic " . base64_encode(self::ClientId . ':' . self::ClientSecret)]);

        $this->assertResponseStatus(200);
        $json = json_decode($response->getContent());
        $id_token_hint = $json->id_token;
        $jwt = BasicJWTFactory::build($id_token_hint);
        if ($jwt instanceof IJWE) {
            $recipient_key = RSAJWKFactory::build
            (
                new RSAJWKPEMPrivateKeySpecification
                (
                    TestSeeder::$client_private_key_1,
                    RSAJWKPEMPrivateKeySpecification::WithoutPassword,
                    $jwt->getJOSEHeader()->getAlgorithm()->getString()
                )
            );
            $recipient_key->setKeyUse(JSONWebKeyPublicKeyUseValues::Encryption)->setId('recipient_public_key');
            $jwt->setRecipientKey($recipient_key);
            $id_token_hint = $jwt->getPlainText();
        }
        return $id_token_hint;
    }

    /**
     * OAuth2.IdToken.Lifetime can come from the env default, which the admin form
     * does not validate: an id_token must still never outlive the logout
     * revocation markers (AuthService), whose TTL is OAuth2Protocol::MaxIdTokenLifetime.
     */
    public function testIdTokenLifetimeIsClampedToTheRevocationMarkerTtl()
    {
        $_ENV['id.token.lifetime'] = 40 * 24 * 3600; // 40 days

        $claims = BasicJWTFactory::build($this->mintIdTokenHint())->getClaimSet();
        $lifetime = $claims->getExpirationTime()->getValue() - $claims->getIssuedAt()->getValue();

        $this->assertSame(OAuth2Protocol::MaxIdTokenLifetime, $lifetime);

        // the jti mapping the cold-session reload resolves expires with the token, never later
        $ttl = app(ICacheService::class)->ttl($claims->getJWTID()->getValue());
        $this->assertLessThanOrEqual(OAuth2Protocol::MaxIdTokenLifetime, $ttl);
    }

    /**
     * Signs $user in through the real social login (SocialLoginController callback with a
     * faked provider), runs the authorization code flow and returns the id_token the RP
     * gets on the back channel, unwrapped.
     */
    private function mintIdTokenHintAfterSocialLogin(User $user): string
    {
        $this->startColdSession();
        Auth::forgetGuards();
        $this->fakeProvider('facebook', $user->getEmail());
        $this->socialCallback('facebook', $this->stateOf($this->socialRedirect('facebook')));
        $this->assertTrue(Auth::check(), 'precondition: the social callback signs the user in');

        Session::put("openid.authorization.response", IAuthService::AuthorizationResponse_AllowOnce);
        $this->action("POST", "OAuth2\\OAuth2ProviderController@auth", $this->authorizeParams());
        parse_str(parse_url($this->response->getTargetUrl(), PHP_URL_QUERY), $query);
        $this->assertNotEmpty($query['code'] ?? null, 'must return an auth code');
        $this->browser_session_id = Session::getId();

        $this->startColdSession();
        $response = $this->action("POST", "OAuth2\\OAuth2ProviderController@token",
            [
                'code'         => $query['code'],
                'redirect_uri' => self::RedirectUri,
                'grant_type'   => OAuth2Protocol::OAuth2Protocol_GrantType_AuthCode,
            ],
            [], [], [],
            ["HTTP_Authorization" => " Basic " . base64_encode(self::ClientId . ':' . self::ClientSecret)]);
        $this->assertResponseStatus(200);
        $id_token_hint = json_decode($response->getContent())->id_token;
        $jwt = BasicJWTFactory::build($id_token_hint);
        if ($jwt instanceof IJWE) {
            $recipient_key = RSAJWKFactory::build
            (
                new RSAJWKPEMPrivateKeySpecification
                (
                    TestSeeder::$client_private_key_1,
                    RSAJWKPEMPrivateKeySpecification::WithoutPassword,
                    $jwt->getJOSEHeader()->getAlgorithm()->getString()
                )
            );
            $recipient_key->setKeyUse(JSONWebKeyPublicKeyUseValues::Encryption)->setId('recipient_public_key');
            $jwt->setRecipientKey($recipient_key);
            $id_token_hint = $jwt->getPlainText();
        }
        return $id_token_hint;
    }

    /**
     * A social sign-in must register the session principal (auth_time = now). Without it the
     * authorization code carried auth_time 0, so after any logout the cutoff (0 <= logged out
     * at) rejected every later hint of the user, even one minted after signing in again.
     */
    public function testHintMintedAfterSigningInAgainThroughSocialLoginIsRestored()
    {
        $social = $this->createSocialUser('reload', 'facebook');

        // signs in through the social provider, then logs out
        $this->mintIdTokenHintAfterSocialLogin($social);
        Session::save();
        Session::setId($this->browser_session_id);
        Session::start();
        $this->be($social);
        app(IAuthService::class)->signOut();

        // the cutoff compares whole seconds (auth_time <= logged out at)
        sleep(1);

        // signs in again through the provider: an RP gets a new id_token
        $id_token_hint = $this->mintIdTokenHintAfterSocialLogin($social);

        $this->startColdSession();
        Auth::forgetGuards();
        $params = $this->authorizeParams();
        $params[OAuth2Protocol::OAuth2Protocol_IDTokenHint] = $id_token_hint;

        $response = $this->action("POST", "OAuth2\\OAuth2ProviderController@auth", $params);

        $this->assertResponseStatus(302);
        $this->assertFalse(str_contains($response->getTargetUrl(), '/auth/login'),
            sprintf('a hint minted after signing in again must restore the session, got %s', $response->getTargetUrl()));
        $this->assertTrue(Auth::check());
        $this->assertSame($social->getId(), Auth::user()->getId());
    }

    /**
     * A "remember me" cookie restores the sign-in on a new session (SessionGuard::user()
     * through the recaller), without Auth::login(): the session must still get a principal
     * with an auth_time. Without it the authorization code carried auth_time 0, so after any
     * logout of the user the cutoff (0 <= logged out at) rejected the hints of a user who
     * signed in again afterwards.
     */
    public function testHintOfASessionRestoredByTheRememberMeCookieIsRestored()
    {
        // the user logs out
        $this->startColdSession();
        $this->be($this->user);
        app(IAuthService::class)->signOut();

        // the cutoff compares whole seconds (auth_time <= logged out at)
        sleep(1);

        // signs in again with "remember me" (not through startColdSession(): its
        // Auth::logout() would cycle the remember token and void the cookie)
        Session::save();
        Session::setId(Str::random(40));
        Session::start();
        Session::flush();
        Auth::forgetGuards();
        app(IAuthService::class)->loginUser($this->user, true);
        $recaller_name = Auth::guard()->getRecallerName();
        $recaller = null;
        foreach (\Illuminate\Support\Facades\Cookie::getQueuedCookies() as $cookie)
            if ($cookie->getName() === $recaller_name) $recaller = $cookie->getValue();
        $this->assertNotEmpty($recaller, 'precondition: the remember me cookie is set');

        // the session expires: a new, empty one, only the remember me cookie is left
        Session::save();
        Session::setId(Str::random(40));
        Session::start();
        Session::flush();
        Auth::forgetGuards();
        Session::put("openid.authorization.response", IAuthService::AuthorizationResponse_AllowOnce);
        $this->call('GET', action("OAuth2\\OAuth2ProviderController@auth"), $this->authorizeParams(), [
            $recaller_name => encrypt(\Illuminate\Cookie\CookieValuePrefix::create($recaller_name, app('encrypter')->getKey()) . $recaller, false),
        ]);
        $this->assertTrue(Auth::viaRemember(), 'precondition: signed in through the remember me cookie');
        parse_str(parse_url($this->response->getTargetUrl(), PHP_URL_QUERY), $query);
        $this->assertNotEmpty($query['code'] ?? null, 'must return an auth code');

        // the RP exchanges the code on the back channel
        $this->startColdSession();
        $response = $this->action("POST", "OAuth2\\OAuth2ProviderController@token",
            [
                'code'         => $query['code'],
                'redirect_uri' => self::RedirectUri,
                'grant_type'   => OAuth2Protocol::OAuth2Protocol_GrantType_AuthCode,
            ],
            [], [], [],
            ["HTTP_Authorization" => " Basic " . base64_encode(self::ClientId . ':' . self::ClientSecret)]);
        $this->assertResponseStatus(200);
        $id_token_hint = json_decode($response->getContent())->id_token;
        $jwt = BasicJWTFactory::build($id_token_hint);
        if ($jwt instanceof IJWE) {
            $recipient_key = RSAJWKFactory::build
            (
                new RSAJWKPEMPrivateKeySpecification
                (
                    TestSeeder::$client_private_key_1,
                    RSAJWKPEMPrivateKeySpecification::WithoutPassword,
                    $jwt->getJOSEHeader()->getAlgorithm()->getString()
                )
            );
            $recipient_key->setKeyUse(JSONWebKeyPublicKeyUseValues::Encryption)->setId('recipient_public_key');
            $jwt->setRecipientKey($recipient_key);
            $id_token_hint = $jwt->getPlainText();
        }

        $this->startColdSession();
        Auth::forgetGuards();
        $params = $this->authorizeParams();
        $params[OAuth2Protocol::OAuth2Protocol_IDTokenHint] = $id_token_hint;

        $response = $this->action("POST", "OAuth2\\OAuth2ProviderController@auth", $params);

        $this->assertResponseStatus(302);
        $this->assertFalse(str_contains($response->getTargetUrl(), '/auth/login'),
            sprintf('a hint of a session restored by the remember me cookie must restore it, got %s', $response->getTargetUrl()));
        $this->assertTrue(Auth::check());
        $this->assertSame($this->user->getId(), Auth::user()->getId());
    }

    /**
     * A sign-in restored by the "remember me" cookie registers auth_time = now for the logout
     * cutoff, but the user did not authenticate: a max_age request must make them sign in,
     * not get a code whose id_token reports the restoration as a fresh authentication.
     */
    public function testMaxAgeMakesASessionRestoredByTheRememberMeCookieSignIn()
    {
        Session::save();
        Session::setId(Str::random(40));
        Session::start();
        Session::flush();
        Auth::forgetGuards();
        app(IAuthService::class)->loginUser($this->user, true);
        $recaller_name = Auth::guard()->getRecallerName();
        $recaller = null;
        foreach (\Illuminate\Support\Facades\Cookie::getQueuedCookies() as $cookie)
            if ($cookie->getName() === $recaller_name) $recaller = $cookie->getValue();
        $this->assertNotEmpty($recaller, 'precondition: the remember me cookie is set');
        EntityManager::clear();
        $remember_token = EntityManager::getRepository(User::class)->find($this->user->getId())->getRememberToken();
        $this->assertNotEmpty($remember_token, 'precondition: the user has a remember me token');

        // the session expires: a new, empty one, only the remember me cookie is left; the RP
        // asks for a recent authentication, which the cookie restoration is not
        Session::save();
        Session::setId(Str::random(40));
        Session::start();
        Session::flush();
        Auth::forgetGuards();
        Session::put("openid.authorization.response", IAuthService::AuthorizationResponse_AllowOnce);
        $params = $this->authorizeParams();
        $params[OAuth2Protocol::OAuth2Protocol_MaxAge] = 3600;
        $this->call('GET', action("OAuth2\\OAuth2ProviderController@auth"), $params, [
            $recaller_name => encrypt(\Illuminate\Cookie\CookieValuePrefix::create($recaller_name, app('encrypter')->getKey()) . $recaller, false),
        ]);

        $this->assertResponseStatus(302);
        $target = $this->response->getTargetUrl();
        $this->assertStringNotContainsString('code=', $target,
            sprintf('max_age must not be satisfied by the remember me cookie, got %s', $target));
        $this->assertStringContainsString('/auth/login', $target);

        // asking to authenticate here is not a sign-out: the remember me token is not
        // cycled, so the user's other devices keep their remember me cookie
        EntityManager::clear();
        $this->assertSame(
            $remember_token,
            EntityManager::getRepository(User::class)->find($this->user->getId())->getRememberToken(),
            'max_age on a remember me session must not void the remember me cookie of the other devices'
        );
    }

    /**
     * The session id can rotate WITHOUT destroying the old one (UserService::update
     * does Session::regenerate() on a password change): an id_token minted before
     * the rotation keeps pointing at the old id, whose data is still in the store.
     * Logging out on the new id must still revoke that hint.
     *
     * This is the case of an id_token minted on the browser session itself (front
     * channel), so the session the jti maps to is made an authenticated browser
     * session: the user "logged out at" cutoff must reject it even though its guard
     * is logged in.
     */
    public function testLogoutRevokesIdTokenHintMintedBeforeSessionIdRotation()
    {
        $id_token_hint = $this->mintIdTokenHint();

        $jti = BasicJWTFactory::build($id_token_hint)->getClaimSet()->getJWTID()->getValue();
        $minted_session_id = Crypt::decrypt(app(ICacheService::class)->getSingleValue($jti));

        // back on the browser session the hint was minted on, which then rotates its id
        Session::save();
        Session::setId($minted_session_id);
        Session::start();
        $this->be($this->user);
        // the guard's login key, as Auth::login() stores it (without its id migration)
        Session::put(Auth::guard()->getName(), $this->user->getAuthIdentifier());
        Session::save();
        Session::start();
        Session::regenerate(); // destroy = false: the old id keeps its data
        Session::save();
        $rotated_session_id = Session::getId();
        $this->assertNotEquals($minted_session_id, $rotated_session_id);
        $this->assertNotEmpty(
            Session::getHandler()->read($minted_session_id),
            'precondition: the id the hint points at still holds the session data'
        );

        // the user logs out on the rotated id
        app(IAuthService::class)->signOut();
        $this->assertNotEmpty(
            Session::getHandler()->read($minted_session_id),
            'precondition: logout only destroys the id it ran on, not the former one'
        );

        $this->startColdSession();
        // a real request gets a fresh guard: startColdSession()'s Auth::logout() leaves this
        // one flagged as logged out, which would hide that the restored session is authenticated
        Auth::forgetGuards();

        $params = $this->authorizeParams();
        $params[OAuth2Protocol::OAuth2Protocol_IDTokenHint] = $id_token_hint;

        $response = $this->action("POST", "OAuth2\OAuth2ProviderController@auth", $params);

        $this->assertResponseStatus(302);
        $this->assertTrue(str_contains($response->getTargetUrl(), '/auth/login'),
            sprintf('an id_token_hint minted before the id rotation must require login after logout, got %s', $response->getTargetUrl()));
        $this->assertFalse(Auth::check(), 'an id_token_hint minted before the id rotation must not authenticate anyone');
    }

    /**
     * Logging out of the IDP must revoke the session an id_token_hint points
     * at: the hint, presented from a cold session after the logout, can't log
     * the user back in, and the old session id no longer resolves any data
     * in the session store.
     */
    public function testLogoutRevokesIdTokenHintSessionReload()
    {
        $id_token_hint = $this->mintIdTokenHint();

        // the jti maps to the token endpoint's back-channel session, not to the browser's:
        // the browser logout below never touches it
        $jti = BasicJWTFactory::build($id_token_hint)->getClaimSet()->getJWTID()->getValue();
        $back_channel_session_id = Crypt::decrypt(app(ICacheService::class)->getSingleValue($jti));
        $browser_session_id = $this->browser_session_id;
        $this->assertNotEquals($browser_session_id, $back_channel_session_id);

        // the user logs out at the IDP, from their browser session
        Session::save();
        Session::setId($browser_session_id);
        Session::start();
        $this->be($this->user);
        $this->assertNotEmpty(Session::getHandler()->read($browser_session_id), 'precondition: browser session has data');

        // (through the service: an action() request carries no session cookie, so
        // StartSession would run the controller on a brand-new session instead)
        app(IAuthService::class)->signOut();

        $this->assertNotEquals($browser_session_id, Session::getId(), 'logout must rotate the session id');
        $this->assertEmpty(
            Session::getHandler()->read($browser_session_id),
            'the old session id must not resolve any data after logout'
        );

        $this->startColdSession();

        $params = $this->authorizeParams();
        $params[OAuth2Protocol::OAuth2Protocol_IDTokenHint] = $id_token_hint;

        $response = $this->action("POST", "OAuth2\OAuth2ProviderController@auth", $params);

        $this->assertResponseStatus(302);
        $this->assertTrue(str_contains($response->getTargetUrl(), '/auth/login'),
            sprintf('an id_token_hint minted before logout must require login, got %s', $response->getTargetUrl()));
        $this->assertFalse(Auth::check(), 'an id_token_hint minted before logout must not authenticate anyone');
    }

    public static function encryptionKeyRotations(): array
    {
        return [
            'one key'            => [false, true],
            'both active'        => [true, true],
            'old one not active' => [true, false],
        ];
    }

    /**
     * A client with encrypted ID tokens can also send the hint encrypted, with the public key of this server
     * (OpenID Connect Core 3.1.2.1), that it could have read before a key rotation.
     */
    #[DataProvider('encryptionKeyRotations')]
    public function testEncryptedIdTokenHintIsRestored(bool $new_key, bool $old_key_is_active)
    {
        $server_key = $this->addServerEncryptionKey('server-encryption-key');

        $encrypted_hint = JWEFactory::build(new JWE_ParamsSpecification
        (
            $server_key->toJWK(),
            new StringOrURI(JSONWebSignatureAndEncryptionAlgorithms::RSA_OAEP_256),
            new StringOrURI(JSONWebSignatureAndEncryptionAlgorithms::A256CBC_HS512),
            $this->mintIdTokenHint()
        ))->toCompactSerialization();

        $server_key->setActive($old_key_is_active);
        EntityManager::flush();
        if ($new_key) $this->addServerEncryptionKey('new-server-encryption-key');

        $url = $this->authorizeWithHintFromColdSession($encrypted_hint);

        $this->assertStringStartsWith(self::RedirectUri, $url);
        $this->assertStringContainsString('code=', $url);
        $this->assertTrue(Auth::check());
    }

    private function addServerEncryptionKey(string $kid): ServerPrivateKey
    {
        $utc = new \DateTimeZone('UTC');
        openssl_pkey_export(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]), $pem);
        $key = ServerPrivateKey::build
        (
            $kid,
            new \DateTime('-1 day', $utc),
            new \DateTime('+30 days', $utc),
            JSONWebKeyTypes::RSA,
            JSONWebKeyPublicKeyUseValues::Encryption,
            JSONWebSignatureAndEncryptionAlgorithms::RSA_OAEP_256,
            true,
            $pem
        );
        EntityManager::persist($key);
        EntityManager::flush();
        return $key;
    }

    private function userLoggedOutAt(): ?string
    {
        return app(ICacheService::class)->getSingleValue('user.logged_out_at.' . $this->user->getId()) ?: null;
    }

    /**
     * Presents an id_token_hint on /oauth2/auth from a brand-new cold session.
     */
    private function authorizeWithHintFromColdSession(string $id_token_hint): string
    {
        $this->startColdSession();
        Auth::forgetGuards();
        $params = $this->authorizeParams();
        $params[OAuth2Protocol::OAuth2Protocol_IDTokenHint] = $id_token_hint;
        return $this->action("POST", "OAuth2\\OAuth2ProviderController@auth", $params)->getTargetUrl();
    }

    /**
     * Device B holds a hint from before the sign-out; the user signs out on A and signs in
     * again on A. B's RP then presents its stale hint on B's still authenticated session:
     * the hint restores nothing, B's own session serves the request, and neither the
     * cutoff nor the remember me token moves, so A's new hint stays valid.
     */
    public function testStaleHintOnAnotherDeviceDoesNotRevokeASignInAfterTheSignOut()
    {
        app(ICacheService::class)->delete('user.logged_out_at.' . $this->user->getId());
        $stale_hint = $this->mintIdTokenHint();
        // the cutoff compares whole seconds (auth_time <= logged out at)
        sleep(1);

        // device A: the user signs out
        $this->startColdSession();
        Auth::forgetGuards();
        $this->be($this->user);
        app(IAuthService::class)->signOut();
        $signed_out_at = $this->userLoggedOutAt();
        $this->assertNotEmpty($signed_out_at, 'precondition: the sign-out records the cutoff');
        sleep(1);

        // device A: signs in again
        $this->startColdSession();
        Auth::forgetGuards();
        $fresh_hint = $this->mintIdTokenHint();
        sleep(1);

        // device B: still authenticated, its RP presents the stale hint
        $this->startColdSession();
        Auth::forgetGuards();
        $this->be($this->user);
        $params = $this->authorizeParams();
        $params[OAuth2Protocol::OAuth2Protocol_IDTokenHint] = $stale_hint;
        $response = $this->action("POST", "OAuth2\\OAuth2ProviderController@auth", $params);
        $this->assertStringStartsWith(self::RedirectUri, $response->getTargetUrl(),
            'B is signed in as the hint\'s user: its own session serves the request');
        $this->assertTrue(Auth::check(), 'a revoked hint must not sign B out');
        $this->assertSame($signed_out_at, $this->userLoggedOutAt(), 'only a sign-out moves the cutoff');

        $url = $this->authorizeWithHintFromColdSession($fresh_hint);
        $this->assertFalse(str_contains($url, '/auth/login'),
            sprintf('a hint of a sign-in after the sign-out must stay valid, got %s', $url));
        $this->assertTrue(Auth::check());
    }

    /**
     * prompt=login asks the user to authenticate again on this device: it is not a sign-out,
     * so the hints of the user's other sessions stay valid.
     */
    public function testPromptLoginOnAnotherDeviceDoesNotRevokeHints()
    {
        app(ICacheService::class)->delete('user.logged_out_at.' . $this->user->getId());
        $this->startColdSession();
        Auth::forgetGuards();
        $id_token_hint = $this->mintIdTokenHint();
        sleep(1);

        $this->startColdSession();
        Auth::forgetGuards();
        $this->be($this->user);
        $params = $this->authorizeParams();
        $params[OAuth2Protocol::OAuth2Protocol_Prompt] = OAuth2Protocol::OAuth2Protocol_Prompt_Login;
        $response = $this->action("POST", "OAuth2\\OAuth2ProviderController@auth", $params);
        $this->assertTrue(str_contains($response->getTargetUrl(), '/auth/login'),
            sprintf('precondition: prompt=login asks to sign in, got %s', $response->getTargetUrl()));
        $this->assertNull($this->userLoggedOutAt(), 'prompt=login is not a sign-out');

        $url = $this->authorizeWithHintFromColdSession($id_token_hint);
        $this->assertFalse(str_contains($url, '/auth/login'),
            sprintf('prompt=login on another device must not revoke this hint, got %s', $url));
        $this->assertTrue(Auth::check());
    }

    /**
     * The user signs out at the IDP (the RP is not told), signs in again with remember me on
     * the same browser, and the RP sends its old id_token as hint. The hint is revoked and
     * restores nothing, but it must not sign the user out of the session they just opened,
     * nor cycle the remember me token they just got.
     */
    public function testRevokedHintDoesNotSignOutTheSessionOfItsUser()
    {
        app(ICacheService::class)->delete('user.logged_out_at.' . $this->user->getId());
        $this->startColdSession();
        Auth::forgetGuards();
        $old_hint = $this->mintIdTokenHint();
        $browser_session_id = $this->browser_session_id;
        sleep(1);

        // the user signs out on that browser
        Session::save();
        Session::setId($browser_session_id);
        Session::start();
        Auth::forgetGuards();
        $this->be($this->user);
        app(IAuthService::class)->signOut();
        sleep(1);

        // and signs in again on it, with remember me (not through startColdSession(): its
        // Auth::logout() would cycle the remember token)
        Session::save();
        Session::setId(Str::random(40));
        Session::start();
        Session::flush();
        Auth::forgetGuards();
        app(IAuthService::class)->loginUser($this->user, true);
        Session::put("openid.authorization.response", IAuthService::AuthorizationResponse_AllowOnce);
        EntityManager::flush();
        EntityManager::clear();
        $this->user = EntityManager::getRepository(User::class)->find($this->user->getId());
        $remember_token = $this->user->getRememberToken();
        $this->assertNotEmpty($remember_token, 'precondition: the user has a remember me token');
        sleep(1);

        // the RP sends its old id_token as hint
        $this->be($this->user);
        $params = $this->authorizeParams();
        $params[OAuth2Protocol::OAuth2Protocol_IDTokenHint] = $old_hint;
        $response = $this->action("POST", "OAuth2\\OAuth2ProviderController@auth", $params);

        $this->assertStringStartsWith(self::RedirectUri, $response->getTargetUrl(),
            sprintf('the session of the hint\'s user must serve the request, got %s', $response->getTargetUrl()));
        $this->assertTrue(Auth::check(), 'a revoked hint must not sign its user out');
        $this->assertSame($this->user->getId(), Auth::user()->getId());
        EntityManager::clear();
        $this->assertSame(
            $remember_token,
            EntityManager::getRepository(User::class)->find($this->user->getId())->getRememberToken(),
            'a revoked hint must not cycle the remember me token'
        );
    }

    /**
     * A session authenticated by its guard login key but with no principal (a social / OTP /
     * registration sign-in from before they registered it) minted a hybrid flow id_token: its
     * jti maps to that browser session. After the user signs out elsewhere the hint must not
     * restore it: it has no user id to compare with the cutoff.
     */
    public function testHybridHintOfASessionWithoutPrincipalIsNotRestoredAfterSignOut()
    {
        app(ICacheService::class)->delete('user.logged_out_at.' . $this->user->getId());

        $this->startColdSession();
        Auth::forgetGuards();
        $this->be($this->user);
        Session::put("openid.authorization.response", IAuthService::AuthorizationResponse_AllowOnce);
        // the guard's login key, as Auth::login() stores it: authenticated, with no principal
        Session::put(Auth::guard()->getName(), $this->user->getAuthIdentifier());
        $this->assertSame(0, app(IPrincipalService::class)->get()->getUserId(), 'precondition: no principal');

        // hybrid flow: the id_token comes back in the browser redirect
        $params = $this->authorizeParams();
        $params['response_type'] = 'code id_token';
        $params['nonce'] = 'n-0S6_WzA2Mj';
        $this->action("POST", "OAuth2\\OAuth2ProviderController@auth", $params);
        $url = $this->response->getTargetUrl();
        parse_str(parse_url($url, PHP_URL_FRAGMENT) ?: (parse_url($url, PHP_URL_QUERY) ?? ''), $out);
        $this->assertNotEmpty($out['id_token'] ?? null, 'precondition: the hybrid flow returns an id_token, got ' . $url);
        $id_token_hint = $out['id_token'];
        $jwt = BasicJWTFactory::build($id_token_hint);
        if ($jwt instanceof IJWE) {
            $recipient_key = RSAJWKFactory::build
            (
                new RSAJWKPEMPrivateKeySpecification
                (
                    TestSeeder::$client_private_key_1,
                    RSAJWKPEMPrivateKeySpecification::WithoutPassword,
                    $jwt->getJOSEHeader()->getAlgorithm()->getString()
                )
            );
            $recipient_key->setKeyUse(JSONWebKeyPublicKeyUseValues::Encryption)->setId('recipient_public_key');
            $jwt->setRecipientKey($recipient_key);
            $id_token_hint = $jwt->getPlainText();
        }
        $jti = BasicJWTFactory::build($id_token_hint)->getClaimSet()->getJWTID()->getValue();
        $this->assertSame(
            Session::getId(),
            Crypt::decrypt(app(ICacheService::class)->getSingleValue($jti)),
            'precondition: the jti maps to the browser session'
        );
        Session::save();
        sleep(1);

        // the user signs out on another device
        $this->startColdSession();
        Auth::forgetGuards();
        $this->be($this->user);
        app(IAuthService::class)->signOut();

        $url = $this->authorizeWithHintFromColdSession($id_token_hint);
        $this->assertStringContainsString('/auth/login', $url,
            sprintf('a session without principal must not be restored from a hint, got %s', $url));
        $this->assertFalse(Auth::check());
    }

    /**
     * A session restored by the remember me cookie gets a code without max_age; the id_token
     * minted on the back channel is later presented as hint from a cold session with max_age.
     * The restoration time the code carries is not an authentication: the hint's session keeps
     * that provenance through the code exchange, and the request must sign in.
     */
    public function testMaxAgeOnTheHintOfARememberMeSessionMakesTheUserSignIn()
    {
        app(ICacheService::class)->delete('user.logged_out_at.' . $this->user->getId());
        Session::save();
        Session::setId(Str::random(40));
        Session::start();
        Session::flush();
        Auth::forgetGuards();
        app(IAuthService::class)->loginUser($this->user, true);
        $recaller_name = Auth::guard()->getRecallerName();
        $recaller = null;
        foreach (\Illuminate\Support\Facades\Cookie::getQueuedCookies() as $cookie)
            if ($cookie->getName() === $recaller_name) $recaller = $cookie->getValue();
        $this->assertNotEmpty($recaller, 'precondition: the remember me cookie is set');

        // the session expires; only the cookie is left; authorize WITHOUT max_age
        Session::save();
        Session::setId(Str::random(40));
        Session::start();
        Session::flush();
        Auth::forgetGuards();
        Session::put("openid.authorization.response", IAuthService::AuthorizationResponse_AllowOnce);
        $this->call('GET', action("OAuth2\\OAuth2ProviderController@auth"), $this->authorizeParams(), [
            $recaller_name => encrypt(\Illuminate\Cookie\CookieValuePrefix::create($recaller_name, app('encrypter')->getKey()) . $recaller, false),
        ]);
        $this->assertTrue(Auth::viaRemember(), 'precondition: signed in through the remember me cookie');
        parse_str(parse_url($this->response->getTargetUrl(), PHP_URL_QUERY), $query);
        $this->assertNotEmpty($query['code'] ?? null, 'must return an auth code');

        // the RP exchanges the code on the back channel
        $this->startColdSession();
        $response = $this->action("POST", "OAuth2\\OAuth2ProviderController@token",
            [
                'code'         => $query['code'],
                'redirect_uri' => self::RedirectUri,
                'grant_type'   => OAuth2Protocol::OAuth2Protocol_GrantType_AuthCode,
            ],
            [], [], [],
            ["HTTP_Authorization" => " Basic " . base64_encode(self::ClientId . ':' . self::ClientSecret)]);
        $this->assertResponseStatus(200);
        $id_token_hint = json_decode($response->getContent())->id_token;
        $jwt = BasicJWTFactory::build($id_token_hint);
        if ($jwt instanceof IJWE) {
            $recipient_key = RSAJWKFactory::build
            (
                new RSAJWKPEMPrivateKeySpecification
                (
                    TestSeeder::$client_private_key_1,
                    RSAJWKPEMPrivateKeySpecification::WithoutPassword,
                    $jwt->getJOSEHeader()->getAlgorithm()->getString()
                )
            );
            $recipient_key->setKeyUse(JSONWebKeyPublicKeyUseValues::Encryption)->setId('recipient_public_key');
            $jwt->setRecipientKey($recipient_key);
            $id_token_hint = $jwt->getPlainText();
        }

        // the hint comes back from a cold session, now with max_age
        $this->startColdSession();
        Auth::forgetGuards();
        $params = $this->authorizeParams();
        $params[OAuth2Protocol::OAuth2Protocol_IDTokenHint] = $id_token_hint;
        $params[OAuth2Protocol::OAuth2Protocol_MaxAge] = 3600;
        $url = $this->action("POST", "OAuth2\\OAuth2ProviderController@auth", $params)->getTargetUrl();
        $this->assertStringNotContainsString('code=', $url,
            sprintf('max_age must not be satisfied by a remember me restoration, got %s', $url));
        $this->assertStringContainsString('/auth/login', $url);
    }

    /**
     * The client signs its id_tokens with the IDP's own key (RS512) and has no registered
     * signature key, so a hint is verified with the server key: this IDP is proven to have
     * issued it and it gets the sub fallback (the seeded HS512 client never does).
     */
    private function makeTheIdpSignTheClientIdTokens(): void
    {
        $client = EntityManager::getRepository(\Models\OAuth2\Client::class)->findOneBy(['client_id' => self::ClientId]);
        $client->setIdTokenSignedResponseAlg(JSONWebSignatureAndEncryptionAlgorithms::RS512);
        foreach ($client->getPublicKeysByUse(JSONWebKeyPublicKeyUseValues::Signature) as $key)
            $client->getPublicKeys()->removeElement($key);
        EntityManager::flush();
        EntityManager::clear();
    }

    /**
     * A code issued before the user signed out and redeemed after it yields an id_token issued
     * after the sign-out (no auth_time claim, so the sub fallback would take its iat for the
     * authentication time). Its jti maps to the back-channel session, which records the real
     * authentication, before the sign-out: the hint is revoked, whatever its iat.
     */
    public function testHintOfACodeRedeemedAfterTheSignOutIsRevoked()
    {
        $this->makeTheIdpSignTheClientIdTokens();
        app(ICacheService::class)->delete('user.logged_out_at.' . $this->user->getId());

        // the user authenticates and the RP gets a code
        $this->startColdSession();
        Auth::forgetGuards();
        $this->be($this->user);
        app(IPrincipalService::class)->register($this->user->getId(), time());
        Session::put("openid.authorization.response", IAuthService::AuthorizationResponse_AllowOnce);
        $this->action("POST", "OAuth2\\OAuth2ProviderController@auth", $this->authorizeParams());
        parse_str(parse_url($this->response->getTargetUrl(), PHP_URL_QUERY), $query);
        $this->assertNotEmpty($query['code'] ?? null, 'precondition: the authorization returns a code');
        sleep(1);

        // the user signs out; the code is still redeemable
        $this->startColdSession();
        Auth::forgetGuards();
        $this->be($this->user);
        app(IAuthService::class)->signOut();
        $signed_out_at = intval($this->userLoggedOutAt());
        sleep(1);

        // the RP redeems it after the sign-out
        $this->startColdSession();
        $response = $this->action("POST", "OAuth2\\OAuth2ProviderController@token",
            [
                'code'         => $query['code'],
                'redirect_uri' => self::RedirectUri,
                'grant_type'   => OAuth2Protocol::OAuth2Protocol_GrantType_AuthCode,
            ],
            [], [], [],
            ["HTTP_Authorization" => " Basic " . base64_encode(self::ClientId . ':' . self::ClientSecret)]);
        $this->assertResponseStatus(200);
        $id_token_hint = json_decode($response->getContent())->id_token;
        $jwt = BasicJWTFactory::build($id_token_hint);
        if ($jwt instanceof IJWE) {
            $recipient_key = RSAJWKFactory::build
            (
                new RSAJWKPEMPrivateKeySpecification
                (
                    TestSeeder::$client_private_key_1,
                    RSAJWKPEMPrivateKeySpecification::WithoutPassword,
                    $jwt->getJOSEHeader()->getAlgorithm()->getString()
                )
            );
            $recipient_key->setKeyUse(JSONWebKeyPublicKeyUseValues::Encryption)->setId('recipient_public_key');
            $jwt->setRecipientKey($recipient_key);
            $id_token_hint = $jwt->getPlainText();
        }
        $claim_set = BasicJWTFactory::build($id_token_hint)->getClaimSet();
        $this->assertNull($claim_set->getClaimByName(OAuth2Protocol::OAuth2Protocol_AuthTime), 'precondition: no auth_time claim');
        $this->assertGreaterThan($signed_out_at, intval($claim_set->getIssuedAt()->getValue()), 'precondition: issued after the sign-out');

        $url = $this->authorizeWithHintFromColdSession($id_token_hint);
        $this->assertStringContainsString('/auth/login', $url,
            sprintf('a hint of an authentication before the sign-out must not log the user back in, got %s', $url));
        $this->assertFalse(Auth::check());
    }

    public static function accountsWithoutTheLogoutCutoff(): array
    {
        return ['locked' => [true], 'not locked' => [false]];
    }

    /**
     * The logout cutoff a lock writes is kept in the cache and can be lost: the instant of the lock stored in the
     * user still rejects an id_token_hint minted before it, once the account is unlocked. An account that was not
     * locked is the control: its hint restores the session.
     */
    #[DataProvider('accountsWithoutTheLogoutCutoff')]
    public function testHintOfBeforeALockIsRejectedAfterTheUnlockWithoutTheLogoutCutoff(bool $locked)
    {
        $id_token_hint = $this->mintIdTokenHint();

        if ($locked) {
            $user_service = app(IUserService::class);
            $user_service->lockUser($this->user->getId());
            $user_service->unlockUser($this->user->getId());
            $this->assertNotNull($this->userLoggedOutAt(), 'precondition: the lock writes the cutoff');
        }
        app(ICacheService::class)->delete('user.logged_out_at.' . $this->user->getId());
        $this->assertNull($this->userLoggedOutAt());

        $url = $this->authorizeWithHintFromColdSession($id_token_hint);

        if ($locked) {
            $this->assertStringContainsString('/auth/login', $url);
            $this->assertFalse(Auth::check());
            return;
        }
        $this->assertStringStartsWith(self::RedirectUri, $url);
        $this->assertTrue(Auth::check());
    }
}
