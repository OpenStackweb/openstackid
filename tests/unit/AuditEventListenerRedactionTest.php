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
use App\Jobs\EmitAuditLogJob;
use App\libs\Auth\Models\UserRecoveryCode;
use App\libs\Auth\Models\UserRegistrationRequest;
use Auth\User;
use Auth\UserPasswordResetRequest;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\UnitOfWork;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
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
 * OTEL, so the values of sensitive fields must be gone before the listener calls it,
 * and a change to one of them must still be audited.
 */
final class AuditEventListenerRedactionTest extends TestCase
{
    private const RedactedOld = '[redacted_old]';
    private const RedactedNew = '[redacted_new]';

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    /**
     * Runs AuditEventListener::onFlush, with the OTLP strategy enabled, on one scheduled update.
     */
    private function flush(object $entity, array $change_set): void
    {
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
    }

    /**
     * Returns the change set that reached the strategy, or null when it was not called.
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

        $this->flush($entity, $change_set);
        return $received;
    }

    /**
     * Returns the descriptions of the audit entries the real OTLP strategy emitted.
     */
    private function emittedDescriptions(object $entity, array $change_set): array
    {
        Queue::fake();

        $this->flush($entity, $change_set);
        return Queue::pushed(EmitAuditLogJob::class)
            ->map(fn(EmitAuditLogJob $job) => $job->auditData['audit.description'] ?? null)
            ->values()
            ->all();
    }

    public function testAFacebookUnlinkReachesTheStrategyWithoutTheIdOrThePicture(): void
    {
        $received = $this->auditedChangeSet(new User(), [
            'external_id' => ['218471', null],
            'external_pic' => ['https://graph.facebook.com/218471/picture', null],
            'external_provider' => ['facebook', null],
        ]);

        $this->assertSame([
            'external_id' => [self::RedactedOld, null],
            'external_pic' => [self::RedactedOld, null],
            'external_provider' => ['facebook', null],
        ], $received);
    }

    public function testAPasswordChangeReachesTheStrategyRedactedWithDifferentOldAndNewMarkers(): void
    {
        $received = $this->auditedChangeSet(new User(), [
            'password' => ['old-hash', 'new-hash'],
            'password_salt' => ['old-salt', 'new-salt'],
            'password_enc' => ['old-enc', 'new-enc'],
        ]);

        $this->assertSame([
            'password' => [self::RedactedOld, self::RedactedNew],
            'password_salt' => [self::RedactedOld, self::RedactedNew],
            'password_enc' => [self::RedactedOld, self::RedactedNew],
        ], $received);
    }

    public function testUserTokensAreRedactedAndAValueSetFromNullKeepsItsNull(): void
    {
        $received = $this->auditedChangeSet(new User(), [
            'remember_token' => [null, 'remember-me'],
            'email_verified_token_hash' => ['token-hash', null],
        ]);

        $this->assertSame([
            'remember_token' => [null, self::RedactedNew],
            'email_verified_token_hash' => [self::RedactedOld, null],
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
        $rotated = [self::RedactedOld, self::RedactedNew];
        $cases = [
            [Mockery::mock(Client::class), ['client_secret' => ['old-secret', 'new-secret'], 'app_name' => ['a', 'b']], ['client_secret' => $rotated, 'app_name' => ['a', 'b']]],
            [Mockery::mock(ServerPrivateKey::class), ['pem_content' => ['old-pem', 'new-pem'], 'password' => ['old', 'new']], ['pem_content' => $rotated, 'password' => $rotated]],
            [Mockery::mock(OpenIdAssociation::class), ['secret' => ['old', 'new']], ['secret' => $rotated]],
            [Mockery::mock(OAuth2OTP::class), ['value' => ['123456', '654321']], ['value' => $rotated]],
            [Mockery::mock(AccessToken::class), ['value' => ['old', 'new']], ['value' => $rotated]],
            [Mockery::mock(RefreshToken::class), ['value' => ['old', 'new']], ['value' => $rotated]],
            [Mockery::mock(UserRecoveryCode::class), ['code_hash' => ['old', 'new']], ['code_hash' => $rotated]],
            [Mockery::mock(UserPasswordResetRequest::class), ['hash' => ['old', 'new']], ['hash' => $rotated]],
            [Mockery::mock(UserRegistrationRequest::class), ['hash' => ['old', 'new']], ['hash' => $rotated]],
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

        $this->assertStringContainsString('Property "external_id" of entity "User" has changed from "[redacted_old]" to ""', $description);
        $this->assertStringContainsString('Property "external_pic" of entity "User" has changed from "[redacted_old]" to ""', $description);
        $this->assertStringNotContainsString('218471', $description);
    }

    public function testAPasswordRotationIsStillAuditedWithoutTheHashes(): void
    {
        $descriptions = $this->emittedDescriptions(new User(), [
            'password' => ['old-hash', 'new-hash'],
            'password_salt' => ['old-salt', 'new-salt'],
        ]);

        $this->assertCount(1, $descriptions);
        $this->assertStringContainsString('Property "password" of entity "User" has changed from "[redacted_old]" to "[redacted_new]"', $descriptions[0]);
        $this->assertStringContainsString('Property "password_salt" of entity "User" has changed from "[redacted_old]" to "[redacted_new]"', $descriptions[0]);
        foreach (['old-hash', 'new-hash', 'old-salt', 'new-salt'] as $value) {
            $this->assertStringNotContainsString($value, $descriptions[0]);
        }
    }

    public function testARotationAlongsideAnotherFieldKeepsBothInTheAuditEntry(): void
    {
        $descriptions = $this->emittedDescriptions(new User(), [
            'remember_token' => ['old-token', 'new-token'],
            'first_name' => ['Ada', 'Grace'],
        ]);

        $this->assertCount(1, $descriptions);
        $this->assertStringContainsString('Property "remember_token" of entity "User" has changed from "[redacted_old]" to "[redacted_new]"', $descriptions[0]);
        $this->assertStringContainsString('Property "first_name" of entity "User" has changed from "Ada" to "Grace"', $descriptions[0]);
        $this->assertStringNotContainsString('old-token', $descriptions[0]);
        $this->assertStringNotContainsString('new-token', $descriptions[0]);
    }
}
