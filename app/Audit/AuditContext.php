<?php namespace App\Audit;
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

use Auth\Repositories\IUserRepository;
use Auth\User;
use Illuminate\Support\Facades\Auth;
use OAuth2\IResourceServerContext;
use Illuminate\Support\Facades\Log;
class AuditContext
{

    public const CONTAINER_KEY = 'audit.context';


    public const UI_CONTEXT_CONTAINER_KEY = 'ui.context';

    private const ACTOR_CONTAINER_KEY = 'audit.actor';

    public function __construct(
        public ?int $userId = null,
        public ?string $userEmail = null,
        public ?string $userFirstName = null,
        public ?string $userLastName = null,
        public ?string $uiApp = null,
        public ?string $uiFlow = null,
        public ?string $route = null,
        public ?string $rawRoute = null,
        public ?string $httpMethod = null,
        public ?string $clientIp = null,
        public ?string $userAgent = null,
    ) {
    }

    /**
     * Names who makes the changes that are about to be stored, when the session does not tell it yet:
     * a sign-in stores its changes before the user is signed in. It takes precedence over the
     * authenticated user until it is set to null.
     */
    public static function setActor(?User $actor): void
    {
        if (is_null($actor))
            app()->forgetInstance(self::ACTOR_CONTAINER_KEY);
        else
            app()->instance(self::ACTOR_CONTAINER_KEY, $actor);
    }

    /**
     * Get the explicit actor, or the currently authenticated user from either OAuth2 or UI context
     * 
     * @return \Auth\User|null
     */
    public static function getCurrentUser()
    {
        if (app()->bound(self::ACTOR_CONTAINER_KEY))
            return app(self::ACTOR_CONTAINER_KEY);

        $resourceContext = app(IResourceServerContext::class);
        $clientId = $resourceContext->getCurrentClientId();
        $userId = $resourceContext->getCurrentUserId();
        
        if (!empty($clientId) && $userId) {
            // OAuth2 context: user authenticated via API
            return app(IUserRepository::class)->getById($userId);
        }
        
        // UI context: user logged in at IDP
        return Auth::user();
    }

    /**
     * Create an AuditContext from the current request
     * Handles both OAuth2 and UI authentication contexts
     */
    public static function fromCurrentRequest(): ?self
    {
        try {
            $user = self::getCurrentUser();
            
            if (!$user) {
                return null;
            }
            
            $req = request();
            
            return new self(
                userId: $user->getId(),
                userEmail: $user->getEmail(),
                userFirstName: $user->getFirstName(),
                userLastName: $user->getLastName(),
                route: $req?->path(),
                httpMethod: $req?->method(),
                clientIp: $req?->ip(),
                userAgent: $req?->userAgent(),
            );
        } catch (\Exception $e) {
            Log::warning('AuditContext::fromCurrentRequest Failed to build audit context from request', [
                'error' => $e->getMessage()
            ]);
            return null;
        }
    }
}