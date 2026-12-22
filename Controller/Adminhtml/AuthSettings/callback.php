<?php

namespace Zoho\ZohoMail\Controller\Adminhtml\AuthSettings;

use Magento\Backend\App\Action;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Exception\LocalizedException;
use Zoho\ZohoMail\Helper\Config;
use Zoho\ZohoMail\Helper\PendingAuthorization;
use Zoho\ZohoMail\Helper\ZConstants;
use Zoho\ZohoMail\Helper\ZohoMailApi as ZohoMailApi;
class Callback extends Action
{
    public const ADMIN_RESOURCE = 'Zoho_ZohoMail::authsettings';

    protected $httpRequest;
    protected $helper;

    protected $resultPageFactory;
    public function __construct(
        Action\Context $context,
        HttpRequest $httpRequest,
        Config $helper,
        private PendingAuthorization $pendingAuthorization,
        private RawFactory $rawFactory
    ) {
        parent::__construct($context);
        $this->httpRequest = $httpRequest;
        $this->helper = $helper;
    }

    /**
     * Override the method to bypass the secret key requirement for this action.
     *
     * @return bool
     */
    protected function _validateSecretKey()
    {
        return true; // Disable the secret key requirement for this action
    }

    public function execute()
    {
        try {
            // Step 1: Get the authorization code from the OAuth provider's redirect
            $authCode = $this->httpRequest->getParam('code');
            $context = $this->pendingAuthorization->consume(
                $this->httpRequest->getParam('state'),
                $this->httpRequest->getParam('store')
            );
            if (!is_string($authCode) || $authCode === '') {
                throw new LocalizedException(__('Authorization code missing.'));
            }
            $clientId = $context['clientId'];
            $clientSecret = $context['clientSecret'];
            $domain = $context['domain'];
            $storeId = $context['storeId'];
            $url = 'https://accounts.' . ZConstants::$domains[$domain] . '/oauth/v2/token';
            $curl = curl_init();
            curl_setopt_array($curl, array(
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_ENCODING => "",
                CURLOPT_MAXREDIRS => 10,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query([
                    'code' => $authCode,
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                    'redirect_uri' => $context['redirectUri'],
                    'grant_type' => 'authorization_code'
                ], '', '&', PHP_QUERY_RFC3986)
            ));
            $response = curl_exec($curl);
            $httpcode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            curl_close($curl);
            $body = is_string($response) ? json_decode($response, true) : null;
            if (
                $httpcode === 200 && is_array($body) && !array_key_exists('error', $body)
                && is_string($body['refresh_token'] ?? null) && $body['refresh_token'] !== ''
                && is_string($body['access_token'] ?? null) && $body['access_token'] !== ''
            ) {
                $zmailApi = new ZohoMailApi($this->helper, $storeId);
                $this->helper->setStoreConfig('domain', $domain, $storeId);
                $this->helper->setStoreConfig('client_id', base64_encode($clientId), $storeId);
                $this->helper->setStoreConfig('client_secret', base64_encode($clientSecret), $storeId);
                $this->helper->setStoreConfig('refresh_token', base64_encode($body['refresh_token']), $storeId);
                $this->helper->setStoreConfig('access_token', base64_encode($body['access_token']), $storeId);
                $this->helper->setStoreConfig('timestamp', time(), $storeId);
                $respObj = ['result' => 'success'];
                $this->helper->flushCache();
                $emailDetail = $zmailApi->getZohoMailAccountDetails();
                $sendMailList = $emailDetail['sendmail_details'];
                $accountId = $emailDetail['account_id'];
                $mailAccountID = $this->helper->getStoreConfig('account_id', $storeId);
                $isMailConfigured = true;
                if (isset($mailAccountID)) {
                    if ($accountId == $mailAccountID) {
                        foreach (ZConstants::$email_types as $email_type) {
                            $fromAddress = $this->helper->getZeptoEmailAddress($email_type['id'], $storeId);
                            if (!in_array($fromAddress, $sendMailList)) {
                                $isMailConfigured = false;
                            }
                        }
                    } else {
                        $isMailConfigured = false;
                    }
                    if (!$isMailConfigured) {
                        $this->helper->deleteAccountConfig($storeId);
                        $this->helper->flushCache();
                    }
                }

            } else {
                $respObj = ['result' => 'error'];
            }
        } catch (\Exception $exception) {
            $respObj = ['result' => 'error'];
        }
        return $this->rawFactory->create()->setHeader('Cache-Control', 'no-store', true)
            ->setContents('<script>if (window.opener) { window.opener.postMessage('
                . json_encode($respObj) . ', window.location.origin); window.close(); }</script>');
    }

    // Additional methods (getAccessToken, storeAccessToken, etc.) here...
}
