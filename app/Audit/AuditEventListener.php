<?php
namespace App\Audit;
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

use App\Audit\Interfaces\IAuditStrategy;
use App\libs\Auth\Models\UserRecoveryCode;
use App\libs\Auth\Models\UserRegistrationRequest;
use App\Repositories\DoctrineUserRepository;
use Auth\Repositories\IUserRepository;
use Auth\User;
use Auth\UserPasswordResetRequest;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Http\Request;
use Models\OAuth2\AccessToken;
use Models\OAuth2\Client;
use Models\OAuth2\OAuth2OTP;
use Models\OAuth2\RefreshToken;
use Models\OAuth2\ServerPrivateKey;
use Models\OpenId\OpenIdAssociation;
use OAuth2\IResourceServerContext;

/**
 * Class AuditEventListener
 * @package App\Audit
 */
class AuditEventListener
{
    private const ROUTE_METHOD_SEPARATOR = '|';

    // Distinct markers, so a redacted change still has old != new, like every change Doctrine
    // reports: a rotation (both sides set) would otherwise look unchanged to whoever compares
    // the two values, and EntityUpdateAuditLogFormatter would drop it from the audit.
    private const REDACTED_OLD = '[redacted_old]';
    private const REDACTED_NEW = '[redacted_new]';

    /**
     * Fields whose values never reach an audit strategy, per entity class (subclasses included).
     * The strategies log the change set at debug level and send it to OTEL, so these values
     * would end up in the log stack and the audit index. Keys are entity property names.
     */
    private const SENSITIVE_FIELDS = [
        User::class => [
            'external_id',
            'external_pic',
            'password',
            'password_salt',
            'password_enc',
            'remember_token',
            'email_verified_token_hash',
        ],
        Client::class => ['client_secret'],
        ServerPrivateKey::class => ['pem_content', 'password'],
        OpenIdAssociation::class => ['secret'],
        OAuth2OTP::class => ['value'],
        AccessToken::class => ['value'],
        RefreshToken::class => ['value'],
        UserRecoveryCode::class => ['code_hash'],
        UserPasswordResetRequest::class => ['hash'],
        UserRegistrationRequest::class => ['hash'],
    ];

    /**
     * Replaces the old and new values of the entity's sensitive fields with a marker for each
     * side. A null stays null, so the audit still tells a field that was set from one that was
     * cleared.
     * @param object $entity
     * @param array $change_set field => [old value, new value]
     * @return array
     */
    private static function redact(object $entity, array $change_set): array
    {
        foreach (self::SENSITIVE_FIELDS as $class => $fields) {
            if (!($entity instanceof $class)) {
                continue;
            }
            foreach ($fields as $field) {
                if (!array_key_exists($field, $change_set)) {
                    continue;
                }
                [$old_value, $new_value] = $change_set[$field];
                $change_set[$field] = [
                    is_null($old_value) ? null : self::REDACTED_OLD,
                    is_null($new_value) ? null : self::REDACTED_NEW,
                ];
            }
        }
        return $change_set;
    }

    public function onFlush(OnFlushEventArgs $eventArgs): void
    {
        if (app()->environment('testing')) {
            return;
        }
        $em = $eventArgs->getObjectManager();
        $uow = $em->getUnitOfWork();
        // Strategy selection based on environment configuration
        $strategy = $this->getAuditStrategy($em);
        if (!$strategy) {
            return; // No audit strategy enabled
        }

        $ctx = $this->buildAuditContext();

        try {
            foreach ($uow->getScheduledEntityInsertions() as $entity) {
                $strategy->audit($entity, [], IAuditStrategy::EVENT_ENTITY_CREATION, $ctx);
            }

            foreach ($uow->getScheduledEntityUpdates() as $entity) {
                $strategy->audit($entity, self::redact($entity, $uow->getEntityChangeSet($entity)), IAuditStrategy::EVENT_ENTITY_UPDATE, $ctx);
            }

            foreach ($uow->getScheduledEntityDeletions() as $entity) {
                $strategy->audit($entity, [], IAuditStrategy::EVENT_ENTITY_DELETION, $ctx);
            }

            foreach ($uow->getScheduledCollectionUpdates() as $col) {
                $strategy->audit($col, [], IAuditStrategy::EVENT_COLLECTION_UPDATE, $ctx);
            }
        } catch (\Exception $e) {
            Log::error('Audit event listener failed', [
                'error' => $e->getMessage(),
                'strategy_class' => get_class($strategy),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    /**
     * Get the appropriate audit strategy based on environment configuration
     */
    private function getAuditStrategy($em): ?IAuditStrategy
    {
        // Check if OTLP audit is enabled
        if (config('opentelemetry.enabled', false)) {
            try {
                Log::debug("AuditEventListener::getAuditStrategy strategy AuditLogOtlpStrategy");
                return App::make(AuditLogOtlpStrategy::class);
            } catch (\Exception $e) {
                Log::warning('Failed to create OTLP audit strategy, falling back to database', [
                    'error' => $e->getMessage()
                ]);
            }
        }

        // Use database strategy (either as default or fallback)
        Log::debug("AuditEventListener::getAuditStrategy strategy AuditLogStrategy");
        return new AuditLogStrategy($em);
    }

    private function buildAuditContext(): AuditContext
    {
        if (app()->runningInConsole()) {
            if (app()->bound(AuditContext::CONTAINER_KEY)) {
                $context = app(AuditContext::CONTAINER_KEY);
                if ($context instanceof AuditContext) {
                    return $context;
                }
            }
        }

        /***
           * here we have 2 cases
           * 1. we are connecting to the IDP using an external API ( under oauth2 ) so the
           * resource context have a client id and have a user id
           * 2. we are logged at idp and using the UI ( $user = Auth::user() )
       ***/

        $user = AuditContext::getCurrentUser();

        $defaultUiContext = [
            'app'  => null,
            'flow' => null
        ];

        $uiContext = [
            ...$defaultUiContext,
            // ...app()->bound('ui.context') ? app('ui.context') : [],
        ];

        $req = request();
        $rawRoute = null;
        // does not resolve the route when app is running in console mode
        if ($req instanceof Request && !app()->runningInConsole()) {
            try {
                $route = Route::getRoutes()->match($req);
                $method = $route->methods[0] ?? 'UNKNOWN';
                $rawRoute = $method . self::ROUTE_METHOD_SEPARATOR . $route->uri;
            } catch (\Exception $e) {
                Log::warning($e);
            }
        }

        return new AuditContext(
            userId: $user?->getId(),
            userEmail: $user?->getEmail(),
            userFirstName: $user?->getFirstName(),
            userLastName: $user?->getLastName(),
            uiApp: $uiContext['app'],
            uiFlow: $uiContext['flow'],
            route: $req?->path(),
            httpMethod: $req?->method(),
            clientIp: $req?->ip(),
            userAgent: $req?->userAgent(),
            rawRoute: $rawRoute
        );
    }


}