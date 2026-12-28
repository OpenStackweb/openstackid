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

use Auth\User;
use Exception;
use Illuminate\Support\Facades\DB;
use LaravelDoctrine\ORM\Facades\EntityManager;
use RuntimeException;
use libs\utils\ITransactionService;
use Utils\Services\ICheckPointService;

/**
 * Class CheckPointServiceTest
 * @package Tests
 */
final class CheckPointServiceTest extends OpenStackIDBaseTestCase
{
    /**
     * A rolled back transaction clears the entity manager the session user was loaded with; the exception
     * that rolled it back is still recorded for that user.
     */
    public function testTracksTheExceptionOfASessionUserAfterARolledBackTransaction(): void
    {
        $user = EntityManager::getRepository(User::class)->findOneBy(['email' => 'sebastian@tipit.net']);
        $this->be($user, 'web');

        $exception = new RuntimeException('thrown inside a transaction');
        try {
            app(ITransactionService::class)->transaction(function () use ($exception) {
                throw $exception;
            });
        } catch (Exception $ex) {
            $this->assertSame($exception, $ex);
        }

        app(ICheckPointService::class)->trackException($exception);

        $this->assertTrue(
            DB::table('user_exceptions_trail')
                ->where('user_id', $user->getId())
                ->where('exception_type', RuntimeException::class)
                ->exists()
        );
    }
}
