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

use App\Audit\AuditContext;
use App\Audit\AuditEventListener;
use App\Audit\AuditLogOtlpStrategy;
use App\Audit\ConcreteFormatters\EntityUpdateAuditLogFormatter;
use App\Audit\Interfaces\IAuditStrategy;
use App\libs\Auth\Models\UserRecoveryCode;
use App\libs\Auth\Models\UserRegistrationRequest;
use Auth\User;
use Auth\UserPasswordResetRequest;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\UnitOfWork;
use Illuminate\Support\Facades\Config;
use Mockery;
use Models\OAuth2\AccessToken;
use Models\OAuth2\Client;
use Models\OAuth2\OAuth2OTP;
use Models\OAuth2\RefreshToken;
use Models\OAuth2\ServerPrivateKey;
use Models\OpenId\OpenIdAssociation;
use Models\ServerConfiguration;
use Tests\TestCase;

/**
 * The audit strategy logs the change set it receives at debug level and sends it to
 * OTEL, so the values of sensitive fields must be gone before the listener calls it.
 */
final class AuditEventListenerRedactionTest extends TestCase
{
    private const Redacted = '[redacted]';

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    /**
     * Runs AuditEventListener::onFlush on one scheduled update and returns the change
     * set that reached the strategy, or null when the strategy was not called.
     */
    private function auditedChangeSet(object $entity, array $change_set): ?array
    {
        $received = null;
        $strategy = Mockery::mock(AuditLogOtlpStrategy::class);
        $strategy->shouldReceive('audit')
            ->andReturnUsing(function ($subject, array $set, string $event_type) use ($entity, &$received) {
                if ($subject === $entity && $event_type === IAuditStrategy::EVENT_ENTITY_UPDATE) {
                    $received = $set;
                }
            });
        $this->app->instance(AuditLogOtlpStrategy::class, $strategy);
        Config::set('opentelemetry.enabled', true);

        $uow = Mockery::mock(UnitOfWork::class);
        $uow->shouldReceive('getScheduledEntityInsertions')->andReturn([]);
        $uow->shouldReceive('getScheduledEntityUpdates')->andReturn([$entity]);
        $uow->shouldReceive('getEntityChangeSet')->with($entity)->andReturn($change_set);
        $uow->shouldReceive('getScheduledEntityDeletions')->andReturn([]);
        $uow->shouldReceive('getScheduledCollectionUpdates')->andReturn([]);
        $em = Mockery::mock(EntityManagerInterface::class);
        $em->shouldReceive('getUnitOfWork')->andReturn($uow);

        // onFlush does nothing under the testing environment
        $env = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            (new AuditEventListener())->onFlush(new OnFlushEventArgs($em));
        } finally {
            $this->app['env'] = $env;
        }
        return $received;
    }

    public function testAFacebookUnlinkReachesTheStrategyWithoutTheIdOrThePicture(): void
    {
        $received = $this->auditedChangeSet(new User(), [
            'external_id' => ['218471', null],
            'external_pic' => ['https://graph.facebook.com/218471/picture', null],
            'external_provider' => ['facebook', null],
        ]);

        $this->assertSame([
            'external_id' => [self::Redacted, null],
            'external_pic' => [self::Redacted, null],
            'external_provider' => ['facebook', null],
        ], $received);
    }

    public function testAPasswordChangeReachesTheStrategyRedactedOnBothSides(): void
    {
        $received = $this->auditedChangeSet(new User(), [
            'password' => ['old-hash', 'new-hash'],
            'password_salt' => ['old-salt', 'new-salt'],
            'password_enc' => ['old-enc', 'new-enc'],
        ]);

        $this->assertSame([
            'password' => [self::Redacted, self::Redacted],
            'password_salt' => [self::Redacted, self::Redacted],
            'password_enc' => [self::Redacted, self::Redacted],
        ], $received);
    }

    public function testUserTokensAreRedactedAndAValueSetFromNullKeepsItsNull(): void
    {
        $received = $this->auditedChangeSet(new User(), [
            'remember_token' => [null, 'remember-me'],
            'email_verified_token_hash' => ['token-hash', null],
        ]);

        $this->assertSame([
            'remember_token' => [null, self::Redacted],
            'email_verified_token_hash' => [self::Redacted, null],
        ], $received);
    }

    public function testFieldsThatAreNotSensitiveReachTheStrategyUnchanged(): void
    {
        $change_set = [
            'first_name' => ['Ada', 'Grace'],
            'email' => ['ada@example.com', 'grace@example.com'],
            'active' => [true, false],
        ];

        $this->assertSame($change_set, $this->auditedChangeSet(new User(), $change_set));
    }

    public function testTheSecretsOfTheOtherEntitiesAreRedacted(): void
    {
        $cases = [
            [Mockery::mock(Client::class), ['client_secret' => ['old-secret', 'new-secret'], 'app_name' => ['a', 'b']], ['client_secret' => [self::Redacted, self::Redacted], 'app_name' => ['a', 'b']]],
            [Mockery::mock(ServerPrivateKey::class), ['pem_content' => ['old-pem', 'new-pem'], 'password' => ['old', 'new']], ['pem_content' => [self::Redacted, self::Redacted], 'password' => [self::Redacted, self::Redacted]]],
            [Mockery::mock(OpenIdAssociation::class), ['secret' => ['old', 'new']], ['secret' => [self::Redacted, self::Redacted]]],
            [Mockery::mock(OAuth2OTP::class), ['value' => ['123456', '654321']], ['value' => [self::Redacted, self::Redacted]]],
            [Mockery::mock(AccessToken::class), ['value' => ['old', 'new']], ['value' => [self::Redacted, self::Redacted]]],
            [Mockery::mock(RefreshToken::class), ['value' => ['old', 'new']], ['value' => [self::Redacted, self::Redacted]]],
            [Mockery::mock(UserRecoveryCode::class), ['code_hash' => ['old', 'new']], ['code_hash' => [self::Redacted, self::Redacted]]],
            [Mockery::mock(UserPasswordResetRequest::class), ['hash' => ['old', 'new']], ['hash' => [self::Redacted, self::Redacted]]],
            [Mockery::mock(UserRegistrationRequest::class), ['hash' => ['old', 'new']], ['hash' => [self::Redacted, self::Redacted]]],
        ];
        foreach ($cases as [$entity, $change_set, $expected]) {
            $this->assertSame($expected, $this->auditedChangeSet($entity, $change_set), get_parent_class($entity));
        }
    }

    public function testAFieldIsRedactedOnlyOnTheEntitiesWhereItIsSensitive(): void
    {
        // ServerConfiguration::value is a setting, not a token
        $change_set = ['value' => ['10', '20']];

        $this->assertSame($change_set, $this->auditedChangeSet(Mockery::mock(ServerConfiguration::class), $change_set));
    }

    public function testTheAuditDescriptionOfARedactedUnlinkHasNoValues(): void
    {
        $user = new User();
        $received = $this->auditedChangeSet($user, [
            'external_id' => ['218471', null],
            'external_pic' => ['https://graph.facebook.com/218471/picture', null],
        ]);
        $formatter = new EntityUpdateAuditLogFormatter();
        $formatter->setContext(new AuditContext(userId: 1, userEmail: 'admin@example.com'));

        $description = $formatter->format($user, $received);

        $this->assertStringContainsString('Property "external_id" of entity "User" has changed from "[redacted]" to ""', $description);
        $this->assertStringContainsString('Property "external_pic" of entity "User" has changed from "[redacted]" to ""', $description);
        $this->assertStringNotContainsString('218471', $description);
    }
}
