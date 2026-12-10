<?php namespace Strategies;
/**
 * Copyright 2015 OpenStack Foundation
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

use App\libs\Auth\SocialLoginProviders;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Session;

/**
 * Class DisplayResponseUserAgentStrategy
 * @package Strategies
 */
class DisplayResponseUserAgentStrategy implements IDisplayResponseStrategy
{

    /**
     * @param array $data
     * @return SymfonyResponse
     */
    public function getConsentResponse(array $data = [])
    {
        return Response::view("oauth2.consent", $data, 200);
    }

    /**
     * @param array $data
     * @return SymfonyResponse
     */
    public function getLoginResponse(array $data = [])
    {
        $provider = $data["provider"] ?? null;
        $provided_tenant = $data["tenant"] ?? '';
        Log::debug("DisplayResponseUserAgentStrategy::getLoginResponse", ['provider' => $provider , 'provided_tenant' => $provided_tenant]);
        if(!empty($provider)) {
            return redirect()->route('social_login', ['provider' => $provider]);
        }
        $chooser_url = $data[ILoginStrategy::AccountChooserUrlParam] ?? null;
        if (!empty($chooser_url)) {
            return redirect()->to(self::withTenant($chooser_url, $provided_tenant));
        }
        $data['supported_providers'] = SocialLoginProviders::buildSupportedProviders($provided_tenant);
        return Response::view("auth.login", $data, 200);
    }

    /**
     * The chooser offers each account the providers of the login's tenant. An OAuth2 request
     * keeps its tenant in the memento, which the chooser page does not read, so it goes in the
     * URL; a tenant the URL already names (a standalone login's) is kept.
     * @param string $url
     * @param string|null $tenant
     * @return string
     */
    private static function withTenant(string $url, ?string $tenant): string
    {
        $tenant = trim((string)$tenant);
        if ($tenant === '') return $url;
        parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
        if (array_key_exists('tenant', $query)) return $url;
        return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query(['tenant' => $tenant]);
    }

    /**
     * @param array $data
     * @return SymfonyResponse
     */
    public function getLoginErrorResponse(array $data = [])
    {
        $response =  Redirect::action('UserController@getLogin');

        if(isset($data['error_message']))
            $response = $response->with('flash_notice', $data['error_message']);

        if(isset($data['validator'])) {
            $response = $response->withErrors($data['validator']);
            // remove validator from data bc should not be serialized on session
            unset($data['validator']);
        }

        foreach ($data as $key => $val)
            $response = $response->with($key, $val);

        return $response;
    }

    /**
     * Same redirect+session-flash contract as getLoginErrorResponse(): OAuth2
     * page/popup/touch flows render the same login.js SPA via a native form
     * POST, so the MFA challenge is delivered the same way every other login
     * outcome is. Persistent (not one-shot flash) so the state survives
     * repeated refreshes while the challenge is still pending.
     *
     * @param array $data
     * @return SymfonyResponse
     */
    public function getChallengeRequiredResponse(array $data = [])
    {
        // error_code mirrors what DisplayResponseJsonStrategy sends native
        // clients in JSON.
        Session::put('error_code', ILoginStrategy::MFA_REQUIRED);
        foreach ($data as $key => $val) {
            Session::put($key, $val);
        }
        return Redirect::action('UserController@getLogin');
    }
}