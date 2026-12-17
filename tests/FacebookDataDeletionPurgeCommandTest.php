<?php namespace Tests;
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
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Class FacebookDataDeletionPurgeCommandTest
 * @package Tests
 */
final class FacebookDataDeletionPurgeCommandTest extends BrowserKitTestCase
{
    const Command = 'idp:facebook-data-deletion-purge';

    protected function prepareForTests(): void
    {
        parent::prepareForTests();
        DB::table('facebook_deletion_requests')->delete();
    }

    private function insertRequest(string $external_id, int $days_ago): void
    {
        $created_at = now()->subDays($days_ago)->format('Y-m-d H:i:s');
        DB::table('facebook_deletion_requests')->insert([
            'provider' => 'facebook',
            'external_id' => $external_id,
            'confirmation_code' => hash('sha256', $external_id),
            'status' => IFacebookDataDeletionService::StatusNotFound,
            'user_id' => null,
            'created_at' => $created_at,
            'updated_at' => $created_at,
        ]);
    }

    public function testPurgeDeletesTheRequestsOlderThanTheRetentionPeriodAndKeepsTheRest(): void
    {
        $retention = IFacebookDataDeletionService::RetentionDays;
        $this->insertRequest('777000111', $retention + 1);
        $this->insertRequest('777000222', $retention - 1);

        $exit_code = Artisan::call(self::Command);

        $this->assertSame(0, $exit_code);
        $this->assertSame(0, DB::table('facebook_deletion_requests')->where('external_id', '777000111')->count());
        $this->assertSame(1, DB::table('facebook_deletion_requests')->where('external_id', '777000222')->count());
        $this->assertStringContainsString('Purged 1 Facebook data deletion requests', Artisan::output());
    }

    public function testAPurgedRequestNoLongerHasAStatusPage(): void
    {
        $this->insertRequest('777000333', IFacebookDataDeletionService::RetentionDays + 1);

        Artisan::call(self::Command);

        $this->get('/api/public/v1/facebook/data-deletion/status/' . hash('sha256', '777000333'));
        $this->assertResponseStatus(404);
    }

    public function testPurgeRunsEveryDay(): void
    {
        $events = array_filter(
            $this->app->make(Schedule::class)->events(),
            fn($event) => str_contains((string)$event->command, self::Command)
        );

        $this->assertCount(1, $events);
        $this->assertSame('30 4 * * *', array_values($events)[0]->expression);
    }
}
