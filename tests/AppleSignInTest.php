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

use App\libs\Auth\SocialLoginProviders;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Session;
use Laravel\Socialite\Facades\Socialite;
use Tests\Concerns\FakesSocialLogin;

/**
 * Class AppleSignInTest
 *
 * The web Sign in with Apple round trip against the real Socialite provider. Only
 * Apple's HTTP endpoints and signing keys are faked.
 *
 * @package Tests
 */
final class AppleSignInTest extends OpenStackIDBaseTestCase
{
    use FakesSocialLogin;

    private const ClientId = 'com.test.signin';
    private const TeamId   = 'TEAMID1234';
    private const KeyId    = 'KEYID12345';

    private const EnvKeys = [
        'APPLE_CLIENT_ID', 'APPLE_CLIENT_SECRET', 'APPLE_REDIRECT_URI',
        'APPLE_KEY_ID', 'APPLE_TEAM_ID', 'APPLE_PRIVATE_KEY', 'APPLE_PASSPHRASE',
    ];

    private array $originalEnv = [];

    private array $tokenRequests = [];

    protected function prepareForTests(): void
    {
        parent::prepareForTests();
        Session::start();
    }

    protected function tearDown(): void
    {
        foreach ($this->originalEnv as $key => $value) {
            $this->setEnv($key, $value);
        }
        parent::tearDown();
    }

    private function setEnv(string $key, ?string $value): void
    {
        if (is_null($value)) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
            return;
        }
        putenv("$key=$value");
        $_ENV[$key] = $_SERVER[$key] = $value;
    }

    /**
     * Sets the environment and rebuilds services.apple from config/services.php, so the
     * mapping from the APPLE_* variables is under test too.
     */
    private function configureApple(array $env): void
    {
        $env += [
            'APPLE_CLIENT_ID'    => self::ClientId,
            'APPLE_REDIRECT_URI' => '/auth/login/apple/callback',
        ];
        foreach (self::EnvKeys as $key) {
            // a saved null means "was unset": it must survive a second call
            if (!array_key_exists($key, $this->originalEnv)) {
                $this->originalEnv[$key] = getenv($key) === false ? null : getenv($key);
            }
            $this->setEnv($key, $env[$key] ?? null);
        }
        config(['services.apple' => (require base_path('config/services.php'))['apple']]);
    }

    /**
     * @return array{0: string, 1: string} PEM private and public key
     */
    private static function newKey(array $options): array
    {
        $key = openssl_pkey_new($options);
        openssl_pkey_export($key, $private);
        return [$private, openssl_pkey_get_details($key)['key']];
    }

    private static function newAppleDeveloperKey(): array
    {
        return self::newKey(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * Runs redirect + form_post callback, with Apple answering the code exchange with an
     * identity token for the given account.
     */
    private function signInWithApple(string $email): void
    {
        $redirect = $this->socialRedirect('apple');
        parse_str((string)parse_url($redirect->getTargetUrl(), PHP_URL_QUERY), $authorize);
        $this->assertNotEmpty($authorize['state'] ?? null);
        $this->assertNotEmpty($authorize['nonce'] ?? null);

        [$signing_key] = self::newKey(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $rsa = openssl_pkey_get_details(openssl_pkey_get_private($signing_key))['rsa'];
        Cache::put('socialite:Apple-JWKSet', ['keys' => [[
            'kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => 'apple-signing-key',
            'n'   => self::base64Url($rsa['n']), 'e' => self::base64Url($rsa['e']),
        ]]], 60);

        $id_token = JWT::encode([
            'iss' => 'https://appleid.apple.com', 'aud' => self::ClientId, 'sub' => 'apple-' . uniqid(),
            'email' => $email, 'nonce' => $authorize['nonce'], 'iat' => time(), 'exp' => time() + 600,
        ], $signing_key, 'RS256', 'apple-signing-key');

        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], json_encode(['access_token' => 'at', 'id_token' => $id_token, 'expires_in' => 3600])),
        ]));
        $stack->push(Middleware::history($this->tokenRequests));
        config(['services.apple.guzzle' => ['handler' => $stack]]);
        Socialite::forgetDrivers();

        $this->call('POST', '/auth/login/apple/callback', ['code' => 'the-code', 'state' => $authorize['state']]);
    }

    private function sentClientSecret(): string
    {
        $this->assertCount(1, $this->tokenRequests);
        $request = $this->tokenRequests[0]['request'];
        $this->assertSame('https://appleid.apple.com/auth/token', (string)$request->getUri());
        parse_str((string)$request->getBody(), $form);
        return $form['client_secret'];
    }

    public function testClientSecretIsSignedWithThePrivateKey(): void
    {
        [$private_key, $public_key] = self::newAppleDeveloperKey();
        $this->configureApple([
            'APPLE_KEY_ID'      => self::KeyId,
            'APPLE_TEAM_ID'     => self::TeamId,
            'APPLE_PRIVATE_KEY' => $private_key,
        ]);
        $user = $this->createSocialUser('ana', 'apple');

        $this->signInWithApple($user->getEmail());

        $this->assertTrue(Auth::check());
        $this->assertSame($user->getId(), Auth::user()->getId());

        $secret = $this->sentClientSecret();
        $claims = (array)JWT::decode($secret, new Key($public_key, 'ES256'));
        $this->assertSame(self::TeamId, $claims['iss']);
        $this->assertSame(self::ClientId, $claims['sub']);
        $this->assertContains('https://appleid.apple.com', (array)$claims['aud']);
        $header = json_decode(JWT::urlsafeB64Decode(explode('.', $secret)[0]), true);
        $this->assertSame(self::KeyId, $header['kid']);
    }

    public function testStaticClientSecretIsStillUsedWithoutAPrivateKey(): void
    {
        $this->configureApple(['APPLE_CLIENT_SECRET' => 'static-secret']);
        $user = $this->createSocialUser('ana', 'apple');

        $this->signInWithApple($user->getEmail());

        $this->assertTrue(Auth::check());
        $this->assertSame('static-secret', $this->sentClientSecret());
    }

    public function testAppleIsNotEnabledWithIncompleteKeySettingsAndNoSecret(): void
    {
        [$private_key] = self::newAppleDeveloperKey();
        $complete = [
            'APPLE_KEY_ID'      => self::KeyId,
            'APPLE_TEAM_ID'     => self::TeamId,
            'APPLE_PRIVATE_KEY' => $private_key,
        ];

        foreach (array_keys($complete) as $missing) {
            $this->configureApple(array_diff_key($complete, [$missing => true]));
            $this->assertFalse(SocialLoginProviders::isEnabledProvider('apple'), "$missing is missing");
        }
    }
}
