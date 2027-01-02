<?php namespace Tests\unit;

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

use Services\OAuth2\TokenService;
use DateTime;
use DateTimeZone;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use Mockery;
use Models\OAuth2\Client;
use Models\OAuth2\RefreshToken as RefreshTokenDB;
use OAuth2\Exceptions\ReplayAttackRefreshTokenException;
use Auth\Repositories\IUserRepository;
use OAuth2\Repositories\IAccessTokenRepository;
use OAuth2\Repositories\IClientRepository;
use App\libs\OAuth2\Repositories\IOAuth2OTPRepository;
use OAuth2\Repositories\IRefreshTokenRepository;
use OAuth2\Repositories\IResourceServerRepository;
use OAuth2\Repositories\IServerPrivateKeyRepository;
use OAuth2\Services\IApiScopeService;
use OAuth2\Services\IClientJWKSetReader;
use OAuth2\Services\IClientService;
use OAuth2\Services\IPrincipalService;
use OAuth2\Services\ISecurityContextService;
use OAuth2\Services\IUserConsentService;
use OAuth2\Builders\IdTokenBuilder;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use libs\utils\ITransactionService;
use Utils\Services\IAuthService;
use Utils\Services\ICacheService;
use Utils\Services\IServerConfigurationService;
use Utils\Services\ILockManagerService;
use App\Http\Utils\IUserIPHelperProvider;
use App\Services\Auth\IUserService;
use Utils\Services\IdentifierGenerator;

/**
 * Class TokenServiceExpiredRefreshTokenTest
 *
 * An access token must stay valid when its associated refresh token expired by lifetime, but must
 * still be rejected when that refresh token was explicitly invalidated (rotation / replay detection).
 * The refresh grant keeps rejecting expired refresh tokens.
 * @package Tests\unit
 */
final class TokenServiceExpiredRefreshTokenTest extends TestCase
{
    private const AccessTokenValue  = 'access-token-value';
    private const RefreshTokenValue = 'hashed-refresh-token-value';

    private $refresh_token_repository;
    private $cache_service;
    private $configuration_service;
    private TokenService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);

        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $app = new Container();
        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('debug', 'info', 'warning', 'error', 'critical', 'log')
            ->zeroOrMoreTimes()
            ->andReturnNull();
        $app->instance('log', $logger);
        $app->instance('events', new Dispatcher($app));
        Facade::setFacadeApplication($app);

        $tx_service = Mockery::mock(ITransactionService::class);
        $tx_service->shouldReceive('transaction')->andReturnUsing(fn(callable $callback) => $callback());

        $this->refresh_token_repository = Mockery::mock(IRefreshTokenRepository::class);
        $this->cache_service            = Mockery::mock(ICacheService::class);
        $this->configuration_service    = Mockery::mock(IServerConfigurationService::class);

        // the access token is alive on cache, so the DB / lock path is never taken
        $this->cache_service->shouldReceive('exists')->with(hash('sha256', self::AccessTokenValue))->andReturnTrue();
        $this->configuration_service->shouldReceive('getConfigValue')->andReturn(600);

        $this->service = new TokenService
        (
            Mockery::mock(IClientService::class),
            Mockery::mock(ILockManagerService::class),
            $this->configuration_service,
            $this->cache_service,
            Mockery::mock(IAuthService::class),
            Mockery::mock(IUserConsentService::class),
            Mockery::mock(IdentifierGenerator::class),
            Mockery::mock(IServerPrivateKeyRepository::class),
            Mockery::mock(IClientJWKSetReader::class),
            Mockery::mock(ISecurityContextService::class),
            Mockery::mock(IPrincipalService::class),
            Mockery::mock(IdTokenBuilder::class),
            Mockery::mock(IClientRepository::class),
            Mockery::mock(IAccessTokenRepository::class),
            $this->refresh_token_repository,
            Mockery::mock(IResourceServerRepository::class),
            Mockery::mock(IOAuth2OTPRepository::class),
            Mockery::mock(IUserIPHelperProvider::class),
            Mockery::mock(IApiScopeService::class),
            Mockery::mock(IUserService::class),
            $tx_service,
            Mockery::mock(IUserRepository::class)
        );
    }

    protected function tearDown(): void
    {
        Mockery::close();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        parent::tearDown();
    }

    /**
     * @param int $lifetime refresh token lifetime in seconds (0 is infinite)
     * @param int $age seconds elapsed since it was issued
     * @param bool $void explicitly invalidated
     */
    private function buildRefreshToken(int $lifetime, int $age, bool $void = false): RefreshTokenDB
    {
        $client = Mockery::mock(Client::class);
        $client->shouldReceive('getClientId')->andReturn('client-id');

        $refresh_token = new RefreshTokenDB();
        $set = function (string $property, $value) use ($refresh_token) {
            $ref = new \ReflectionProperty($refresh_token, $property);
            $ref->setAccessible(true);
            $ref->setValue($refresh_token, $value);
        };
        $set('value', self::RefreshTokenValue);
        $set('lifetime', $lifetime);
        $set('void', $void);
        $set('scope', 'openid');
        $set('audience', 'audience');
        $set('from_ip', '127.0.0.1');
        $set('client', $client);
        $set('created_at', new DateTime(gmdate('Y-m-d H:i:s', time() - $age), new DateTimeZone('UTC')));

        return $refresh_token;
    }

    private function arrangeAccessTokenOnCache(): void
    {
        $this->cache_service->shouldReceive('getHash')->andReturn([
            'user_id'       => '1',
            'client_id'     => 'client-id',
            'scope'         => 'openid',
            'auth_code'     => 'auth-code',
            'issued'        => gmdate('Y-m-d H:i:s'),
            'lifetime'      => '3600',
            'from_ip'       => '127.0.0.1',
            'audience'      => 'audience',
            'refresh_token' => self::RefreshTokenValue,
        ]);
    }

    private function arrangeRefreshToken(RefreshTokenDB $refresh_token): void
    {
        $this->refresh_token_repository
            ->shouldReceive('getByValueCacheable')
            ->with(self::RefreshTokenValue)
            ->andReturn($refresh_token);
    }

    public function testEntityDistinguishesExpirationFromInvalidation(): void
    {
        $alive       = $this->buildRefreshToken(100, 10);
        $expired     = $this->buildRefreshToken(100, 200);
        $infinite    = $this->buildRefreshToken(0, 10 * 365 * 24 * 3600);
        $invalidated = $this->buildRefreshToken(100, 10, true);
        $both        = $this->buildRefreshToken(100, 200, true);

        $this->assertFalse($alive->isExpired());
        $this->assertFalse($alive->isInvalidated());
        $this->assertFalse($alive->isVoid());

        $this->assertTrue($expired->isExpired());
        $this->assertFalse($expired->isInvalidated());
        $this->assertTrue($expired->isVoid());

        $this->assertFalse($infinite->isExpired());
        $this->assertFalse($infinite->isVoid());

        $this->assertFalse($invalidated->isExpired());
        $this->assertTrue($invalidated->isInvalidated());
        $this->assertTrue($invalidated->isVoid());

        $this->assertTrue($both->isExpired());
        $this->assertTrue($both->isInvalidated());
    }

    public function testValidAccessTokenWithAliveRefreshTokenIsAccepted(): void
    {
        $this->arrangeAccessTokenOnCache();
        $this->arrangeRefreshToken($this->buildRefreshToken(100, 10));

        $access_token = $this->service->getAccessToken(self::AccessTokenValue);

        $this->assertNotNull($access_token);
        $this->assertNotNull($access_token->getRefreshToken());
        $this->assertSame(self::RefreshTokenValue, $access_token->getRefreshToken()->getValue());
    }

    public function testValidAccessTokenWithExpiredRefreshTokenIsAcceptedWithoutIt(): void
    {
        $this->arrangeAccessTokenOnCache();
        $this->arrangeRefreshToken($this->buildRefreshToken(100, 200));

        $access_token = $this->service->getAccessToken(self::AccessTokenValue);

        $this->assertNotNull($access_token);
        $this->assertSame(self::AccessTokenValue, $access_token->getValue());
        $this->assertNull($access_token->getRefreshToken());
    }

    public function testValidAccessTokenWithInvalidatedRefreshTokenIsStillRejected(): void
    {
        $this->arrangeAccessTokenOnCache();
        $this->arrangeRefreshToken($this->buildRefreshToken(100, 10, true));

        $this->expectException(ReplayAttackRefreshTokenException::class);
        $this->service->getAccessToken(self::AccessTokenValue);
    }

    public function testValidAccessTokenWithInvalidatedAndExpiredRefreshTokenIsStillRejected(): void
    {
        $this->arrangeAccessTokenOnCache();
        $this->arrangeRefreshToken($this->buildRefreshToken(100, 200, true));

        $this->expectException(ReplayAttackRefreshTokenException::class);
        $this->service->getAccessToken(self::AccessTokenValue);
    }

    public function testRefreshGrantStillRejectsExpiredRefreshToken(): void
    {
        $this->arrangeRefreshToken($this->buildRefreshToken(100, 200));

        $this->expectException(ReplayAttackRefreshTokenException::class);
        $this->service->getRefreshToken(self::RefreshTokenValue, true);
    }

    public function testRefreshGrantStillRejectsInvalidatedRefreshToken(): void
    {
        $this->arrangeRefreshToken($this->buildRefreshToken(100, 10, true));

        $this->expectException(ReplayAttackRefreshTokenException::class);
        $this->service->getRefreshToken(self::RefreshTokenValue, true);
    }

    public function testRefreshGrantAcceptsAliveRefreshToken(): void
    {
        $this->arrangeRefreshToken($this->buildRefreshToken(100, 10));

        $refresh_token = $this->service->getRefreshToken(self::RefreshTokenValue, true);

        $this->assertSame(self::RefreshTokenValue, $refresh_token->getValue());
        $this->assertSame('client-id', $refresh_token->getClientId());
    }
}
