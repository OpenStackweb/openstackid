<?php namespace App\Console\Commands;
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

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use OAuth2\Repositories\IClientRepository;
use OAuth2\Services\IClientService;
use OAuth2\Services\ITokenService;

/**
 * Class DeleteClientCommand
 * Deletes one OAuth2 client, whoever owns it, and revokes its tokens. It is the way out when nobody
 * else can: the console lets only a client's owner delete it, and a service deletes only the clients
 * it created (ADR 0003). It is a privileged operation that only runs with server access: the
 * mandatory --reason and the log entry are the accountability trail.
 * @package App\Console\Commands
 */
final class DeleteClientCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'idp:delete-client {client_id : client_id of the client to delete} {--reason= : Why the client is deleted (required, logged)}';

    /**
     * @var string
     */
    protected $description = 'Delete an OAuth2 client, whoever owns it, and revoke its access and refresh tokens';

    /**
     * $token_service is taken for what building it does: its constructor registers the
     * oauth2.client.delete listener that revokes a deleted client's tokens. Nothing else builds it in an
     * Artisan process, so without it the client would go and its tokens would stay valid. The console's
     * ClientApiController takes it for the same reason.
     */
    public function handle(IClientRepository $client_repository, IClientService $client_service, ITokenService $token_service): int
    {
        $reason = trim((string)$this->option('reason'));
        if ($reason === '') {
            $this->error('The --reason option is required.');
            return self::FAILURE;
        }

        $client_id = trim((string)$this->argument('client_id'));
        $client = $client_repository->getClientById($client_id);
        if (is_null($client)) {
            $this->error(sprintf('Client %s not found.', $client_id));
            return self::FAILURE;
        }
        $app_name = $client->getApplicationName();

        // the service dispatches oauth2.client.delete, which the token service's listener answers by revoking
        // the client's tokens, and evicts the client's cache entry
        $client_service->delete(intval($client->getId()));

        $operator = ConsoleOperator::current();
        Log::warning(sprintf(
            'DeleteClientCommand: client %s (%s) deleted, reason: %s, operator: %s',
            $client_id,
            $app_name,
            $reason,
            $operator
        ));
        $this->info(sprintf(
            'Client %s (%s) deleted and its tokens revoked (reason: %s, operator: %s)',
            $client_id,
            $app_name,
            $reason,
            $operator
        ));
        return self::SUCCESS;
    }
}
