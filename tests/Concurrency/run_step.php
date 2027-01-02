<?php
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

/**
 * Runs one step of a concurrency scenario of TokenRevocationConcurrencyTest in its own process (its own DB and
 * redis connections, as a concurrent request or queue worker), and prints the outcome as one JSON line.
 *
 * usage: php tests/Concurrency/run_step.php <step> <json encoded arguments>
 *
 * steps:
 *  token_endpoint  {"params": {...}, "client_id": "...", "client_secret": "..."}  POST /oauth2/token
 *  introspect      {"token": "...", "client_id": "...", "client_secret": "..."}  POST /oauth2/token/introspection
 *  revoke_all      {"user_id": 1}                                                  ITokenService::revokeUsersToken
 *  revoke_refresh_token {"refresh_token": "..."}   ITokenService::revokeRefreshToken (takes no lock of the user)
 *  lock_and_revoke {"user_id": 1}         IUserService::lockUserAndRevokeTokens, then the revocation, in this process
 */

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use OAuth2\Services\ITokenService;
use OpenId\Services\IUserService;

require __DIR__ . '/../../vendor/autoload.php';

$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();

$step = $argv[1] ?? '';
$args = json_decode($argv[2] ?? '{}', true);

try {
    switch ($step) {
        case 'token_endpoint':
            $request = Request::create('/oauth2/token', 'POST', $args['params'], [], [], [
                'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode($args['client_id'] . ':' . $args['client_secret']),
                'REMOTE_ADDR'        => '127.0.0.1',
            ]);
            $response = $app->make(HttpKernel::class)->handle($request);
            $result = ['status' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true)];
            break;
        case 'introspect':
            $request = Request::create('/oauth2/token/introspection', 'POST', ['token' => $args['token']], [], [], [
                'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode($args['client_id'] . ':' . $args['client_secret']),
                'REMOTE_ADDR'        => '127.0.0.1',
            ]);
            $response = $app->make(HttpKernel::class)->handle($request);
            $result = ['status' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true)];
            break;
        case 'revoke_all':
            $app->make(ITokenService::class)->revokeUsersToken(intval($args['user_id']));
            $result = ['status' => 'done'];
            break;
        case 'revoke_refresh_token':
            $revoked = $app->make(ITokenService::class)->revokeRefreshToken($args['refresh_token']);
            $result = ['status' => 'done', 'revoked' => $revoked];
            break;
        case 'lock_and_revoke':
            // lockUserAndRevokeTokens queues the revocation; here it runs in this process, right after the lock commits
            $app->make(IUserService::class)->lockUserAndRevokeTokens(intval($args['user_id']));
            $app->make(ITokenService::class)->revokeUsersToken(intval($args['user_id']));
            $result = ['status' => 'done'];
            break;
        default:
            throw new InvalidArgumentException(sprintf('unknown step %s', $step));
    }
} catch (Throwable $ex) {
    $result = ['status' => 'exception', 'class' => get_class($ex), 'message' => $ex->getMessage()];
}

fwrite(STDOUT, PHP_EOL . json_encode($result) . PHP_EOL);
