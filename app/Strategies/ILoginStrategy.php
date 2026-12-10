<?php namespace Strategies;

use Auth\MFAConstants;

/**
 * Interface ILoginStrategy
 * @package Strategies
 */
interface ILoginStrategy
{
    /**
     * error_code returned by challengeRequired() when factor 1 passed but a
     * 2FA challenge is pending.
     */
    const MFA_REQUIRED = MFAConstants::ERROR_CODE_MFA_REQUIRED;

    /**
     * getLogin() param: the account chooser's URL, given when a guest's login should open
     * on it. Followed only where the strategy would render the HTML login form: a provider
     * the relying party named, or a native client's JSON response, still take precedence.
     */
    const AccountChooserUrlParam = 'account_chooser_url';

    /**
     * @param array $params optional AccountChooserUrlParam
     * @return mixed
     */
    public function  getLogin(array $params = []);

    /**
     * @param array $params
     * @return mixed
     */
    public function  postLogin(array $params = []);

    /**
     * @return mixed
     */
    public function  cancelLogin();

    /**
     * @param array $params
     * @return mixed
     */
    public function errorLogin(array $params);

    /**
     * Factor 1 (password) passed but a 2FA challenge must be completed before
     * a session is established. Distinct from errorLogin(): this is a pending
     * mid-flow state, not a failed attempt.
     *
     * @param array $params
     * @return mixed
     */
    public function challengeRequired(array $params);
}