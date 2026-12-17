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
use Doctrine\Migrations\AbstractMigration;
use Doctrine\DBAL\Schema\Schema as Schema;
use LaravelDoctrine\Migrations\Schema\Builder;
use LaravelDoctrine\Migrations\Schema\Table;

/**
 * Class Version20261216200000
 * Index for the lookup by external identity (provider + external id) that
 * the Facebook data deletion callback and backfill run.
 * @package Database\Migrations
 */
class Version20261216200000 extends AbstractMigration
{
    const IndexName = 'IDX_USERS_EXTERNAL_PROVIDER_EXTERNAL_ID';

    /**
     * @param Schema $schema
     */
    public function up(Schema $schema): void
    {
        if ($schema->hasTable("users") && !$schema->getTable("users")->hasIndex(self::IndexName)) {
            $builder = new Builder($schema);
            $builder->table('users', function (Table $table) {
                $table->index(["external_provider", "external_id"], self::IndexName);
            });
        }
    }

    /**
     * @param Schema $schema
     */
    public function down(Schema $schema): void
    {
        if ($schema->hasTable("users") && $schema->getTable("users")->hasIndex(self::IndexName)) {
            $schema->getTable("users")->dropIndex(self::IndexName);
        }
    }
}
