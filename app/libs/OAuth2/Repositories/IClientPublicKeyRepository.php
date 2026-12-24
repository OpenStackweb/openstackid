<?php namespace OAuth2\Repositories;
use Models\OAuth2\ClientPublicKey;
/**
 * Interface IClientPublicKeyRepository
 * @package OAuth2\Repositories
 */
interface IClientPublicKeyRepository extends IAsymmetricKeyRepository
{
    /**
     * @param string $fingerprint
     * @return ClientPublicKey|null
     */
    public function getByFingerprint(string $fingerprint): ?ClientPublicKey;
}