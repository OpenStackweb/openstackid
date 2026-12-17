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
use App\Services\Auth\IFacebookDataDeletionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Class FacebookDataDeletionPurge
 * Deletes the Facebook data deletion requests older than the retention period,
 * so the app-scoped IDs they store are not kept indefinitely.
 * @package App\Console\Commands
 */
final class FacebookDataDeletionPurge extends Command
{
    /**
     * The console command name.
     *
     * @var string
     */
    protected $name = 'idp:facebook-data-deletion-purge';

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'idp:facebook-data-deletion-purge';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Delete the Facebook data deletion requests older than the retention period.';

    /**
     * @var IFacebookDataDeletionService
     */
    private $service;

    /**
     * FacebookDataDeletionPurge constructor.
     * @param IFacebookDataDeletionService $service
     */
    public function __construct(IFacebookDataDeletionService $service)
    {
        parent::__construct();
        $this->service = $service;
    }

    /**
     * @return int
     */
    public function handle()
    {
        $deleted = $this->service->purgeExpiredRequests();

        $message = sprintf(
            "Purged %d Facebook data deletion requests older than %d days.",
            $deleted,
            IFacebookDataDeletionService::RetentionDays
        );

        Log::info(sprintf("FacebookDataDeletionPurge::handle %s", $message));
        $this->info($message);
        return 0;
    }
}
