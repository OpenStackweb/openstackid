<?php namespace App\Jobs;
/*
 * Copyright 2024 OpenStack Foundation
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
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use OAuth2\Services\ITokenService;
use Utils\IPHelper;

/**
 * Class RevokeUserGrants
 * @package App\Jobs
 */
abstract class RevokeUserGrants implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 5;

    public $timeout = 0;

    /**
     * @var int
     */
    protected int $user_id;

    /**
     * @var string|null
     */
    protected ?string $client_id;

    /**
     * @var string
     */
    protected string $reason;

    /**
     * @var string
     */
    protected string $client_ip;

    /**
     * Who asked for the revocation, when it is not the owner of the grants (an administrator).
     * @var int|null
     */
    protected ?int $actor_id;

    /**
     * When set, only the grants created at or before it are revoked: a delayed run or a retry of a job
     * queued by a lock must not revoke what the user got after the account was unlocked. It defaults to null so a
     * job serialized before this property existed (still on the queue during a deploy) revokes everything, as it did.
     * @var \DateTimeInterface|null
     */
    protected ?\DateTimeInterface $issued_before = null;

    /**
     * @param User $user
     * @param string|null $client_id  null = revoke across all clients
     * @param string $reason          audit message suffix
     * @param int|null $actor_id      the administrator who asked for it; null when the owner did (or the system)
     * @param \DateTimeInterface|null $issued_before revoke only the grants created at or before it
     */
    public function __construct(User $user, ?string $client_id, string $reason, ?int $actor_id = null, ?\DateTimeInterface $issued_before = null)
    {
        $this->actor_id      = $actor_id;
        $this->issued_before = $issued_before;
        $this->user_id    = $user->getId();
        $this->client_id  = $client_id;
        $this->reason     = $reason;
        $this->client_ip  = IPHelper::getUserIp();
        Log::debug(sprintf(
            "RevokeUserGrants::constructor user %s client_id %s reason %s",
            $this->user_id,
            $client_id ?? 'N/A',
            $reason
        ));
    }

    public function handle(ITokenService $service): void
    {
        Log::debug("RevokeUserGrants::handle");

        try {
            if (is_null($this->issued_before))
                $service->revokeUsersToken($this->user_id, $this->client_id);
            else
                $service->revokeUsersToken($this->user_id, $this->client_id, $this->issued_before);
        } catch (\Exception $ex) {
            Log::warning(sprintf("RevokeUserGrants::handle attempt %d failed: %s",
                $this->attempts(), $ex->getMessage()));
            throw $ex;
        }

        $scope = !empty($this->client_id)
            ? sprintf("client %s", $this->client_id)
            : "all clients";

        $action = sprintf(
            "Revoking all grants for user %s on %s due to %s.",
            $this->user_id,
            $scope,
            $this->reason
        );

        AddUserAction::dispatch($this->user_id, $this->client_ip, $action);

        // Emit to OTEL audit log (Elasticsearch) if enabled
        if (config('opentelemetry.enabled', false)) {
            EmitAuditLogJob::dispatch('audit.security.tokens_revoked', [
                'audit.action'      => 'revoke_tokens',
                'audit.entity'      => 'User',
                'audit.entity_id'   => (string) $this->user_id,
                'audit.timestamp'   => now()->toISOString(),
                'audit.description' => $action,
                'audit.reason'      => $this->reason,
                'audit.scope'       => $scope,
                // auth.user.id is who acted (see AuditLogOtlpStrategy), audit.entity_id who was affected
                'auth.user.id'      => $this->actor_id ?? $this->user_id,
                'client.ip'         => $this->client_ip,
                'elasticsearch.index' => config('opentelemetry.logs.elasticsearch_index', 'logs-audit'),
            ]);
        }
    }

    public function failed(\Throwable $exception): void
    {
        Log::error(sprintf("RevokeUserGrants::failed %s", $exception->getMessage()));
    }
}
