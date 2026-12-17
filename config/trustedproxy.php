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

return [
    /*
     * The proxies in front of the app whose X-Forwarded-For is trusted, as a comma-separated list
     * of addresses or CIDR ranges, e.g. "172.30.0.25" or "10.130.0.0/16". Other entries, such as
     * "*" or "REMOTE_ADDR", are ignored. Unset, empty or with no address: the private and loopback
     * ranges in App\Http\Middleware\TrustProxies.
     */
    'proxies' => env('TRUSTED_PROXIES'),
];
