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

use Illuminate\Support\Facades\DB;
use OAuth2\OAuth2Protocol;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use Tests\Traits\OAuth2CodeFlow;
use Utils\Services\ICacheService;

/**
 * Class TokenRevocationConcurrencyTest
 * Runs an issuance of tokens and a revocation (or a lock) at the same time, in separate processes, and checks that
 * once both are done the user holds no valid token.
 *
 * The issuance is held in the middle, after it read and checked the refresh token (or the code) and the owner and
 * before it commits: this test holds the row lock of the client, which the insert of the access token waits for
 * (foreign key). The revocation starts while the issuance waits there, then the client row is released.
 * @package Tests
 */
#[Group('concurrency')]
final class TokenRevocationConcurrencyTest extends OpenStackIDBaseTestCase
{
    use OAuth2CodeFlow;

    private const StepTimeout = 60;

    protected function setUp(): void
    {
        parent::setUp();
        if (!function_exists('proc_open'))
            $this->markTestSkipped('proc_open is not available');
        try {
            DB::select('SHOW FULL PROCESSLIST');
        } catch (\Throwable $ex) {
            $this->markTestSkipped('the process list is not readable: ' . $ex->getMessage());
        }
    }

    /**
     * A connection of its own (the DB facade one is used for the assertions) that holds the row lock of the client.
     */
    private function holdTheClientRow(): PDO
    {
        $config = DB::connection()->getConfig();
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%s;dbname=%s', $config['host'], $config['port'], $config['database']),
            $config['username'],
            $config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $pdo->beginTransaction();
        $statement = $pdo->prepare('SELECT id FROM oauth2_client WHERE client_id = ? FOR UPDATE');
        $statement->execute([self::ClientId]);
        $this->assertNotFalse($statement->fetchColumn(), 'the client is seeded');
        return $pdo;
    }

    private function startStep(string $step, array $args): array
    {
        $env = array_merge(getenv(), ['APP_ENV' => 'testing', 'SSL_ENABLED' => 'false', 'XDEBUG_MODE' => 'off']);
        $process = proc_open(
            [PHP_BINARY, base_path('tests/Concurrency/run_step.php'), $step, json_encode($args)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
            $env
        );
        $this->assertIsResource($process, sprintf('step %s could not be started', $step));
        return [$process, $pipes, $step];
    }

    private function isRunning(array $handle): bool
    {
        return proc_get_status($handle[0])['running'];
    }

    private function finishStep(array $handle): array
    {
        [$process, $pipes, $step] = $handle;
        $deadline = time() + self::StepTimeout;
        while ($this->isRunning($handle) && time() < $deadline)
            usleep(50000);
        if ($this->isRunning($handle)) {
            proc_terminate($process, 9);
            $this->fail(sprintf('step %s did not finish in %d seconds', $step, self::StepTimeout));
        }
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $lines = array_values(array_filter(array_map('trim', explode(PHP_EOL, $output))));
        $result = json_decode(end($lines) ?: '', true);
        $this->assertIsArray($result, sprintf("step %s printed no outcome:\n%s\n%s", $step, $output, $errors));
        return $result;
    }

    /**
     * Statements running now on the connections of the DB user (the steps, which wait there for a row lock),
     * whose text contains the given one. SHOW PROCESSLIST lists the connections of the same user without the
     * PROCESS privilege (information_schema.innodb_trx needs it).
     */
    private function runningStatements(string $text): int
    {
        $count = 0;
        foreach (DB::select('SHOW FULL PROCESSLIST') as $process) {
            $process = array_change_key_case((array)$process, CASE_LOWER);
            $info = (string)($process['info'] ?? '');
            if (str_contains($info, 'PROCESSLIST')) continue;
            if (stripos($info, $text) !== false) $count++;
        }
        return $count;
    }

    private function waitUntil(callable $condition, float $seconds): bool
    {
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            if ($condition()) return true;
            usleep(50000);
        }
        return $condition();
    }

    /**
     * @param array $token_request parameters of the token endpoint request of the issuance
     * @param string $revocation step of the revocation
     * @param array $revocation_args arguments of the step of the revocation, besides the user id
     * @return array [outcome of the issuance, outcome of the revocation]
     */
    private function revokeWhileAnIssuanceIsRunning(array $token_request, string $revocation, array $revocation_args = []): array
    {
        $client_row = $this->holdTheClientRow();

        $issuance = $this->startStep('token_endpoint', [
            'params'        => $token_request,
            'client_id'     => self::ClientId,
            'client_secret' => self::ClientSecret,
        ]);
        $this->assertTrue(
            $this->waitUntil(fn() => $this->runningStatements('INSERT INTO oauth2_access_token') >= 1, self::StepTimeout),
            'the issuance did not reach the insert of the access token'
        );

        $revoke = $this->startStep($revocation, array_merge(['user_id' => $this->user->getId()], $revocation_args));
        // the revocation either finishes on its own or waits for the lock the issuance holds (the one of the user, or
        // the one of the refresh token). Releasing
        // the issuance before either happened would let the revocation run after it, and the scenario would pass
        // without having exercised the race
        $this->assertTrue(
            $this->waitUntil(fn() => !$this->isRunning($revoke) || $this->runningStatements('FOR UPDATE') >= 1, 30),
            'the revocation neither finished nor reached a row lock held by the issuance (the one of the user or of the refresh token)'
        );

        $client_row->commit();

        return [$this->finishStep($issuance), $this->finishStep($revoke)];
    }

    private function assertTheUserHoldsNoValidToken(array $issuance): void
    {
        $this->assertEquals(
            0,
            DB::table('oauth2_access_token')->where('user_id', $this->user->getId())->count(),
            'an access token of the user is still stored after the revocation'
        );
        $this->assertEquals(
            0,
            DB::table('oauth2_refresh_token')->where('user_id', $this->user->getId())->where('void', 0)->count(),
            'a refresh token of the user is still valid after the revocation'
        );
        $access_token = $issuance['body']['access_token'] ?? null;
        if (!empty($access_token)) {
            $this->assertFalse(
                app(ICacheService::class)->exists(hash('sha256', $access_token)),
                'the access token issued while the revocation ran is still valid on the cache'
            );
            $response = $this->introspect($access_token);
            $this->assertNotEquals(200, $response->getStatusCode(), 'the access token issued while the revocation ran is still valid');
        }
        $refresh_token = $issuance['body']['refresh_token'] ?? null;
        if (!empty($refresh_token)) {
            $this->refresh($refresh_token);
            $this->assertResponseStatus(400);
        }
    }

    public function testRefreshRunningWhileAllTheTokensOfTheUserAreRevoked(): void
    {
        [, $refresh_token] = $this->issueTokens();

        [$issuance, $revocation] = $this->revokeWhileAnIssuanceIsRunning([
            'grant_type'    => OAuth2Protocol::OAuth2Protocol_GrantType_RefreshToken,
            'refresh_token' => $refresh_token,
        ], 'revoke_all');

        $this->assertEquals('done', $revocation['status'], json_encode($revocation));
        $this->assertContains($issuance['status'], [200, 400], json_encode($issuance));
        $this->assertTheUserHoldsNoValidToken($issuance);
    }

    /**
     * revokeRefreshToken takes no lock of the user: what serializes it with a refresh of the same (not rotated)
     * refresh token is the row lock of the refresh token, taken by the refresh grant and by invalidateRefreshToken.
     *  - without the one of the grant the revocation voids the token and looks for its access tokens while the
     *    refresh has not stored its own yet, and the access token the refresh issues stays valid (final assertions)
     *  - without the one of invalidateRefreshToken the revocation does not queue at its SELECT ... FOR UPDATE
     *    (the synchronization point of the scenario). The end state would still be right here, because the
     *    UPDATE that voids the token waits for the same row, but the revocation would have read the token before
     *    the refresh committed
     */
    public function testRefreshRunningWhileItsRefreshTokenIsRevoked(): void
    {
        // the scenario is the one of a client that does not rotate its refresh tokens (the seeded one does)
        $client = DB::table('oauth2_client')->where('client_id', self::ClientId);
        $rotates = $client->value('rotate_refresh_token');
        $client->update(['rotate_refresh_token' => 0]);

        try {
            [, $refresh_token] = $this->issueTokens();

            [$issuance, $revocation] = $this->revokeWhileAnIssuanceIsRunning([
                'grant_type'    => OAuth2Protocol::OAuth2Protocol_GrantType_RefreshToken,
                'refresh_token' => $refresh_token,
            ], 'revoke_refresh_token', ['refresh_token' => $refresh_token]);
        } finally {
            DB::table('oauth2_client')->where('client_id', self::ClientId)->update(['rotate_refresh_token' => $rotates]);
        }

        $this->assertEquals('done', $revocation['status'], json_encode($revocation));
        $this->assertTrue($revocation['revoked'], 'the revocation answered success: ' . json_encode($revocation));
        // the refresh took the lock of the refresh token first: it commits, and the revocation that waited for it
        // finds the access token it issued
        $this->assertEquals(200, $issuance['status'], json_encode($issuance));
        $this->assertNotEmpty($issuance['body']['access_token'] ?? null, json_encode($issuance));
        $this->assertEquals(
            1,
            DB::table('oauth2_refresh_token')->where('user_id', $this->user->getId())->where('void', 1)->count(),
            'the refresh token was not voided'
        );
        $this->assertTheUserHoldsNoValidToken($issuance);
    }

    public function testRefreshRunningWhileTheUserIsLocked(): void
    {
        [, $refresh_token] = $this->issueTokens();

        [$issuance, $revocation] = $this->revokeWhileAnIssuanceIsRunning([
            'grant_type'    => OAuth2Protocol::OAuth2Protocol_GrantType_RefreshToken,
            'refresh_token' => $refresh_token,
        ], 'lock_and_revoke');

        $this->assertEquals('done', $revocation['status'], json_encode($revocation));
        $this->assertContains($issuance['status'], [200, 400], json_encode($issuance));
        $this->assertEquals(0, DB::table('users')->where('id', $this->user->getId())->value('active'));
        $this->assertTheUserHoldsNoValidToken($issuance);
    }

    public function testCodeExchangeRunningWhileTheUserIsLocked(): void
    {
        $code = $this->issueCode();

        [$issuance, $revocation] = $this->revokeWhileAnIssuanceIsRunning([
            'grant_type'   => OAuth2Protocol::OAuth2Protocol_GrantType_AuthCode,
            'code'         => $code,
            'redirect_uri' => 'https://www.test.com/oauth2',
        ], 'lock_and_revoke');

        $this->assertEquals('done', $revocation['status'], json_encode($revocation));
        $this->assertContains($issuance['status'], [200, 400], json_encode($issuance));
        $this->assertEquals(0, DB::table('users')->where('id', $this->user->getId())->value('active'));
        $this->assertTheUserHoldsNoValidToken($issuance);
    }
}
