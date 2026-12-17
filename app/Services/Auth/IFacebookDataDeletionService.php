<?php namespace App\Services\Auth;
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
use App\libs\Auth\SocialLoginProviders;

/**
 * Interface IFacebookDataDeletionService
 * @package App\Services\Auth
 */
interface IFacebookDataDeletionService
{
    const StatusCompleted = 'completed';

    const StatusNotFound = 'not_found';

    /**
     * Days a request is kept. Facebook keeps each "Download User Identifiers"
     * file for 60 days, so a request handled by the callback can still show up
     * in a backfill within that window; past it, the stored app-scoped ID is
     * deleted, as Facebook asks for every record of it.
     */
    const RetentionDays = 90;

    /**
     * Idempotently unlinks the Facebook identity from every matching user (if any)
     * and returns a confirmation code + status URL, per Facebook's Data Deletion
     * Request Callback contract. A repeat returns the first confirmation code.
     *
     * @param string $external_id
     * @param string $provider
     * @return array{confirmation_code: string, status: string, url: string}
     */
    public function processDeletionRequest(string $external_id, string $provider = SocialLoginProviders::Facebook): array;

    /**
     * @param string $confirmation_code
     * @return array|null
     */
    public function getStatus(string $confirmation_code): ?array;

    /**
     * Deletes the requests older than RetentionDays, with their app-scoped IDs
     * and confirmation codes: their status pages answer 404 afterwards.
     * @return int the number of deleted requests
     */
    public function purgeExpiredRequests(): int;
}
