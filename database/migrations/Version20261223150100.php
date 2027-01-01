<?php namespace Database\Migrations;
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

use App\libs\OAuth2\IClientScopes;
use Database\Seeders\SeedUtils;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\DBAL\Schema\Schema as Schema;
use LaravelDoctrine\ORM\Facades\EntityManager;
use Models\OAuth2\ApiEndpoint;

/**
 * Class Version20261223150100
 * Seeds the service-client API ("clients"), its oauth2-clients/write scope and its endpoints.
 * @package Database\Migrations
 */
class Version20261223150100 extends AbstractMigration
{
    /**
     * @param Schema $schema
     */
    public function up(Schema $schema): void
    {
        // down() leaves the seeded rows in place, so a migrate after a rollback must not insert them again.
        // The guard checks the endpoint and not the API: the endpoints are saved last, and another
        // resource server may already have an API named "clients".
        if (!is_null(EntityManager::getRepository(ApiEndpoint::class)->findOneBy(['route' => '/api/v1/clients', 'http_method' => 'POST']))) return;
        if (!SeedUtils::seedApi("clients", "OAuth2 Clients API")) return;

        SeedUtils::seedScopes([
            [
                'name'              => IClientScopes::Write,
                'short_description' => 'Allows to create and revoke service clients.',
                'description'       => 'Allows an approved service to create SERVICE clients with a public key and a configured set of scopes, and to revoke the clients it created.',
                'system'            => false,
                'default'           => false,
                'groups'            => false,
            ],
        ], 'clients');

        SeedUtils::seedApiEndpoints('clients', [
            [
                'name'        => 'create-service-client',
                'active'      => true,
                'route'       => '/api/v1/clients',
                'http_method' => 'POST',
                'scopes'      => [
                    IClientScopes::Write
                ],
            ],
            [
                'name'        => 'revoke-service-client',
                'active'      => true,
                'route'       => '/api/v1/clients/{client_id}',
                'http_method' => 'DELETE',
                'scopes'      => [
                    IClientScopes::Write
                ],
            ],
        ]);
    }

    /**
     * @param Schema $schema
     */
    public function down(Schema $schema): void
    {

    }
}
