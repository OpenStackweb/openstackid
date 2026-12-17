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
use App\libs\Utils\CSVReader;
use App\Services\Auth\IFacebookDataDeletionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use LaravelDoctrine\ORM\Facades\EntityManager;

/**
 * Class FacebookDataDeletionBackfill
 * Processes the "Download User Identifiers" CSV Facebook lets admins export
 * from the app dashboard's Advanced Settings, unlinking each app-scoped ID
 * from its matching OpenStackID user (same logic as the live callback).
 * @package App\Console\Commands
 */
final class FacebookDataDeletionBackfill extends Command
{
    /**
     * The console command name.
     *
     * @var string
     */
    protected $name = 'idp:facebook-data-deletion-backfill';

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'idp:facebook-data-deletion-backfill {path : Absolute path to the Facebook user identifiers CSV}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Process a Facebook "Download User Identifiers" CSV export, unlinking each app-scoped ID from its OpenStackID user.';

    /**
     * @var IFacebookDataDeletionService
     */
    private $service;

    /**
     * FacebookDataDeletionBackfill constructor.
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
        $path = $this->argument('path');

        if (!is_readable($path)) {
            $this->error(sprintf("File %s is not readable.", $path));
            return 1;
        }

        $completed = 0;
        $not_found = 0;
        $skipped = 0;
        $invalid = 0;
        $failed = 0;
        $line_number = 0;

        try {
            $reader = new CSVReader($path);
        } catch (\Exception $ex) {
            $this->error(sprintf("Unable to open file %s.", $path));
            return 1;
        }

        // the file has no header: one id per line, possibly followed by other columns
        while (($columns = $reader->getLine()) !== false) {
            $line_number++;
            $external_id = trim((string)($columns[0] ?? ''), " \t\n\r\0\x0B\"'");

            if ($external_id === '') {
                $skipped++;
                continue;
            }

            // app-scoped ids are numeric: anything else (a header row, a stray
            // value) is reported instead of being recorded as a request
            if (!ctype_digit($external_id)) {
                $invalid++;
                Log::warning(sprintf("FacebookDataDeletionBackfill::handle line %s is not a numeric id", $line_number));
                continue;
            }

            try {
                $result = $this->service->processDeletionRequest($external_id);
            } catch (\Exception $ex) {
                // keep going: a re-run is safe and retries this one
                $failed++;
                Log::error(sprintf("FacebookDataDeletionBackfill::handle line %s failed: %s", $line_number, $ex->getMessage()));
                continue;
            } finally {
                // the request is committed or rolled back: detach the users it loaded,
                // so the unit of work does not grow with the file and every flush
                // stays cheap (same as EnforceAdmin2FACommand)
                EntityManager::clear();
            }

            if ($result['status'] === IFacebookDataDeletionService::StatusCompleted) {
                $completed++;
            } else {
                $not_found++;
            }

            Log::debug(sprintf("FacebookDataDeletionBackfill::handle processed request with status %s", $result['status']));
        }

        $summary = sprintf
        (
            "Processed CSV: %d completed, %d not found, %d skipped blank lines, %d invalid, %d failed.",
            $completed, $not_found, $skipped, $invalid, $failed
        );

        if ($invalid > 0 || $failed > 0) {
            $this->error($summary . " See the log for the line numbers; re-running the command is safe.");
            return 1;
        }

        $this->info($summary);
        return 0;
    }
}
