<?php namespace Auth\Exceptions;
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
use Exception;

/**
 * Class TwoFactorRateLimitedException
 *
 * Raised by a service when a rate limit of the ITwoFactorRateLimitService is
 * reached below the HTTP layer (the 2fa.rate middleware cannot see the
 * failures of the current-password check of the user update, see SDS
 * idp-mfa.md section 4.12). Controllers map it to a 429 with the
 * Retry-After header.
 *
 * @package Auth\Exceptions
 */
final class TwoFactorRateLimitedException extends Exception
{
    public function __construct(
        private readonly int $retry_after_seconds,
        private readonly int $limit,
        string $message = ""
    )
    {
        parent::__construct($message, 0, null);
    }

    /**
     * @return int seconds until the window of the limit resets
     */
    public function getRetryAfterSeconds(): int
    {
        return $this->retry_after_seconds;
    }

    /**
     * @return int max attempts of the window
     */
    public function getLimit(): int
    {
        return $this->limit;
    }
}
