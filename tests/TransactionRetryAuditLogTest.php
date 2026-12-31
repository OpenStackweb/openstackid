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

use App\Audit\AuditEventListener;
use App\Jobs\EmitAuditLogJob;
use Auth\User;
use Doctrine\ORM\Events;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use LaravelDoctrine\ORM\Facades\Registry;
use libs\utils\ITransactionService;
use Tests\Concerns\CreatesPlainUsers;
use Tests\Concerns\InjectsDeadlock;

/**
 * The audit listener runs during the flush, before the commit: what it queues for an attempt that
 * is rolled back describes a change that did not happen.
 */
final class TransactionRetryAuditLogTest extends OpenStackIDBaseTestCase
{
    use InjectsDeadlock;
    use CreatesPlainUsers;

    private int $user_id;
    private string $env;

    protected function prepareForTests(): void
    {
        parent::prepareForTests();
        $this->user_id = $this->createPlainUser('audited')->getId();
        App::make(ITransactionService::class)->transaction(fn() => null);
        Config::set('opentelemetry.enabled', true);
        // the listener does nothing under the testing environment
        $this->env = $this->app['env'];
        $this->app['env'] = 'production';
        Queue::fake();
    }

    protected function tearDown(): void
    {
        $this->app['env'] = $this->env;
        parent::tearDown();
    }

    public function testAnEntityChangeIsAuditedOnceWhenItsTransactionIsRetried(): void
    {
        // the listener of the application runs first, the deadlock hits after it
        $this->ensureAuditListener();
        $state = $this->deadlockOnceOnUpdateOf(User::class);

        App::make(ITransactionService::class)->transaction(fn() => $this->rename('Retried'));

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame('Retried', DB::table('users')->where('id', $this->user_id)->value('first_name'));
        Queue::assertPushed(EmitAuditLogJob::class, 1);
    }

    public function testAChangeThatIsRolledBackIsNotAudited(): void
    {
        $this->ensureAuditListener();

        try {
            App::make(ITransactionService::class)->transaction(function () {
                $this->rename('Discarded');
                Registry::getManager('model')->flush();
                throw new \DomainException('rejected after the flush');
            });
            $this->fail('the transaction was expected to fail');
        } catch (\DomainException) {
        }

        Queue::assertNotPushed(EmitAuditLogJob::class);
    }

    public function testAChangeFlushedOutsideTheTransactionServiceIsStillAudited(): void
    {
        $this->ensureAuditListener();

        $this->rename('Direct');
        Registry::getManager('model')->flush();

        Queue::assertPushed(EmitAuditLogJob::class, 1);
    }

    private function rename(string $name): void
    {
        // from the registry, as the repositories do: a retry runs on a new manager
        Registry::getManager('model')->find(User::class, $this->user_id)->setFirstName($name);
    }

    /** Registered by config/doctrine.php: fails here if that wiring is ever gone. */
    private function ensureAuditListener(): void
    {
        $listeners = Registry::getManager('model')->getEventManager()->getListeners(Events::onFlush);
        $this->assertNotEmpty(array_filter($listeners, fn($l) => $l instanceof AuditEventListener || $l === AuditEventListener::class));
    }
}
