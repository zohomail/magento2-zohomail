<?php

namespace Zoho\ZohoMail\Helper;

use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;

class PendingAuthorization
{
    private const LIFETIME = 300;

    public function __construct(
        private Session $session,
        private CacheInterface $cache,
        private EncryptorInterface $encryptor,
        private LockManagerInterface $lockManager
    ) {
    }

    public function create(array $context): string
    {
        $state = bin2hex(random_bytes(32));
        $context['expiresAt'] = time() + self::LIFETIME;
        $data = $this->encryptor->encrypt(json_encode($context, JSON_THROW_ON_ERROR));
        if (!$this->cache->save($data, $this->getKey($state), [], self::LIFETIME)) {
            throw new LocalizedException(__('Unable to start Zoho Mail authorization.'));
        }

        return $state;
    }

    public function consume($state, $store): array
    {
        if (!is_string($state) || !preg_match('/\A[0-9a-f]{64}\z/', $state)
            || (!is_string($store) && !is_int($store))
        ) {
            throw $this->invalidState();
        }

        $key = $this->getKey($state);
        $lock = substr($key, 0, 48);
        if (!$this->lockManager->lock($lock, 0)) {
            throw $this->invalidState();
        }

        try {
            $data = $this->cache->load($key);
            if ($data === false) {
                throw $this->invalidState();
            }
            $context = json_decode($this->encryptor->decrypt($data), true, 512, JSON_THROW_ON_ERROR);
            if ($context['expiresAt'] <= time() || (string)$context['storeId'] !== (string)$store
                || !$this->cache->remove($key)
            ) {
                throw $this->invalidState();
            }

            return $context;
        } finally {
            $this->lockManager->unlock($lock);
        }
    }

    private function getKey(string $state): string
    {
        if (!$this->session->isLoggedIn()) {
            throw $this->invalidState();
        }

        return 'zohomail_oauth_' . hash('sha256', implode(':', [
            $this->session->getSessionId(), $this->session->getUser()->getId(), $state
        ]));
    }

    private function invalidState(): LocalizedException
    {
        return new LocalizedException(__('Invalid or expired Zoho Mail authorization. Start again from settings.'));
    }
}
