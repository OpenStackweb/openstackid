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
 * Class Version20261224150000
 * The fingerprint of a key registered through the service-client API, unique, so that two registrations
 * of one key can not both commit a client. Keys added in the web console and server keys keep it null.
 * @package Database\Migrations
 */
class Version20261224150000 extends AbstractMigration
{
    const TableName = 'oauth2_asymmetric_keys';
    const ColumnName = 'fingerprint';
    const IndexName = 'UNIQ_OAUTH2_ASYMMETRIC_KEYS_FINGERPRINT';

    /**
     * @param Schema $schema
     */
    public function up(Schema $schema): void
    {
        $builder = new Builder($schema);
        if ($builder->hasTable(self::TableName) && !$builder->hasColumn(self::TableName, self::ColumnName)) {
            $builder->table(self::TableName, function (Table $table) {
                $table->string(self::ColumnName, 64)->setNotnull(false)->setDefault(null);
                $table->unique(self::ColumnName, self::IndexName);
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
        if ($table->hasIndex(self::IndexName))
            $table->dropIndex(self::IndexName);
        $table->dropColumn(self::ColumnName);
    }
}
