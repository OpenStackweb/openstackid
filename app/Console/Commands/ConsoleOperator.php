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

/**
 * Class ConsoleOperator
 * Who runs a privileged console command, as user@host, for its accountability trail.
 * @package App\Console\Commands
 */
final class ConsoleOperator
{
    public static function current(): string
    {
        return sprintf('%s@%s', self::processUser(), gethostname());
    }

    /**
     * The OS user running this process. get_current_user() is not used: it
     * returns the owner of the artisan script file, not who ran the command.
     */
    private static function processUser(): string
    {
        if (function_exists('posix_geteuid')) {
            $uid = posix_geteuid();
            $info = function_exists('posix_getpwuid') ? posix_getpwuid($uid) : false;
            return is_array($info) && !empty($info['name']) ? $info['name'] : (string)$uid;
        }
        return get_current_user();
    }
}
