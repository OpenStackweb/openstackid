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
 * Class Version20261223150000
 * Records which client created a client through the service-client API.
 * Clients created in the web console keep it null.
 * @package Database\Migrations
 */
class Version20261223150000 extends AbstractMigration
{
    const TableName = 'oauth2_client';
    const ColumnName = 'created_by_client_id';
    const IndexName = 'IDX_OAUTH2_CLIENT_CREATED_BY_CLIENT_ID';
    const ForeignKeyName = 'FK_OAUTH2_CLIENT_CREATED_BY_CLIENT_ID';

    /**
     * @param Schema $schema
     */
    public function up(Schema $schema): void
    {
        $builder = new Builder($schema);
        if ($builder->hasTable(self::TableName) && !$builder->hasColumn(self::TableName, self::ColumnName)) {
            $builder->table(self::TableName, function (Table $table) {
                $table->bigInteger(self::ColumnName)->setUnsigned(true)->setNotnull(false)->setDefault(null);
                $table->index(self::ColumnName, self::IndexName);
                $table->foreign(self::TableName, self::ColumnName, "id", ["onDelete" => "SET NULL"], self::ForeignKeyName);
            });
        }
    }

    /**
     * @param Schema $schema
     */
    public function down(Schema $schema): void
    {
        if (!$schema->hasTable(self::TableName)) return;
        $table = $schema->getTable(self::TableName);
        if (!$table->hasColumn(self::ColumnName)) return;
        if ($table->hasForeignKey(self::ForeignKeyName))
            $table->removeForeignKey(self::ForeignKeyName);
        if ($table->hasIndex(self::IndexName))
            $table->dropIndex(self::IndexName);
        $table->dropColumn(self::ColumnName);
    }
}
