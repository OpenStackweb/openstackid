<?php namespace OAuth2\Models;
/**
 * Interface IPrincipal
 * @package OAuth2\Models
 */
interface IPrincipal
{
    /**
     * @return int
     */
    public function getAuthTime();

    /**
     * @return int
     */
    public function getUserId();

    /**
     * OP Browser state
     * @return string
     */
    public function getOPBrowserState();

    /**
     * True when a "remember me" cookie signed the user in on this session: the user did not
     * authenticate, so getAuthTime() is when the session was restored, not an authentication.
     * @return bool
     */
    public function isRecalled(): bool;
}