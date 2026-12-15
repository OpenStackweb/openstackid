<?php namespace App\Http\Utils;
/**
 * Copyright 2019 OpenStack Foundation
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
 * Interface IUserIPHelperProvider
 * @package App\Http\Utils
 */
interface IUserIPHelperProvider
{
    public function getCurrentUserIpAddress():string;

    /**
     * The client's address as the proxy in front of the app saw it, for limits keyed by the
     * client: unlike getCurrentUserIpAddress(), a client cannot choose it.
     *
     * In every deployment the app sits behind proxies (the k8s gateway or the Cloudflare
     * tunnel), so REMOTE_ADDR is a private address. The proxy that faced the client appends the
     * client's address as the last X-Forwarded-For entry; the entries to its left come from the
     * request, so only the last one is used. When REMOTE_ADDR is public there is no proxy and
     * the header is ignored.
     * @return string
     */
    public function getEdgeClientIpAddress(): string;
}
