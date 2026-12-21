<?php

namespace Zoho\ZohoMail\Mail;


use InvalidArgumentException;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Mail\Address;
use Magento\Framework\Mail\EmailMessageInterface;
use Magento\Framework\Mail\MessageInterface;
use Magento\Framework\Mail\Transport as MagentoTransport;
use Magento\Framework\Mail\TransportInterface;
use Magento\Framework\Phrase;
use Magento\Store\Model\StoreManagerInterface as StoreManagerInterface;

use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\Part\AbstractMultipartPart;
use Symfony\Component\Mime\Part\AbstractPart;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\TextPart;
use Zend_Mail;
use Magento\Framework\Encryption\EncryptorInterface as EncryptorInterface;
use Zoho\ZohoMail\Helper\Config as OauthConfig;
use Zoho\ZohoMail\Helper\ZeptoAuth as ZeptoAuth;
use Zoho\ZohoMail\Helper\ZohoMailApi as ZohoMailApi;
use Zoho\ZohoMail\Model\AdminNotification as AdminNotification;
use Zoho\ZohoMail\Helper\ZConstants as ZConstants;
class Transport extends MagentoTransport implements TransportInterface
{


    protected $config;
	
	protected $message;
    protected $logger;
	protected $oauthconfig;
	protected $adminNotification;
	protected $parameters;
	protected $storeManager;
	protected $storeId;

	public function __construct(EmailMessageInterface $message, StoreManagerInterface $storeManager, ?LoggerInterface $logger = null, ?OauthConfig $oauthConfig = null)
    {
		$this->message = $message;
		$this->storeManager = $storeManager;
		$this->logger = $logger ?: ObjectManager::getInstance()->get(LoggerInterface::class);
		$this->oauthconfig = $oauthConfig ?: ObjectManager::getInstance()->get(OauthConfig::class);
		if($storeManager->getStore()){
			$this->storeId =$storeManager->getStore()->getId();
		}
		parent::__construct($message, $this->logger);
		
    }

    /**
     * Send a mail using this transport
     *
     * @return void
     */
	public function sendMessage(): void
    {
		if(!isset($this->storeId)){
			parent::sendMessage();
			return;
		}
		$domain = $this->oauthconfig->getStoreConfig('domain',$this->storeId);
		$account_id = $this->oauthconfig->getStoreConfig('account_id',$this->storeId);
		
		$allowed_emails = json_decode($this->oauthconfig->getStoreConfig('allowed_emails',$this->storeId),true);
		if (!is_array($allowed_emails)) {
			$allowed_emails = [];
		}
		
		if(!isset($account_id)){
			
			parent::sendMessage();
			return;
		}
		$zmailApi = new ZohoMailApi($this->oauthconfig,$this->storeId);
		$body = $this->message->getBody();
		if (!$body instanceof AbstractPart) {
			parent::sendMessage();
			return;
		}
        $parsedBody = [
            'text' => '',
			'html' => '',
            'attachments' => []
        ];
		$this->parseMimePart($body, $parsedBody);
        
		
		
		$message = $this->message;
		$fromAddresses = $message->getFrom() ?? [];
		$from = reset($fromAddresses);
		if (!$from instanceof Address || empty($from->getEmail())) {
			parent::sendMessage();
			return;
		}
		$fromAddress = $this->formatAddress($from);

		$mail_data = array();
		if (!in_array(strtolower($from->getEmail()), $allowed_emails, true)){
			$fromAddress = $this->oauthconfig->getTransmailEmailAddress(ZConstants::ident_general,$this->storeId);
		}
		$mail_data['fromAddress'] = $fromAddress;

		$toAddress = $this->formatAddressList($message->getTo());
		if ($toAddress !== '') {
			$mail_data['toAddress'] = $toAddress;
		}
		$ccAddress = $this->formatAddressList($message->getCc());
		if ($ccAddress !== '') {
			$mail_data['ccAddress'] = $ccAddress;
		}
		$bccAddress = $this->formatAddressList($message->getBcc());
		if ($bccAddress !== '') {
			$mail_data['bccAddress'] = $bccAddress;
		}
		if ($message->getSubject() !== null) {
			$mail_data['subject'] = $message->getSubject();
		}
		if($parsedBody['html'] !== ''){
			$mail_data['mailFormat'] = 'html';
			$mail_data['content'] = $parsedBody["html"];
		} else {
			$mail_data['mailFormat'] = 'plaintext';
			$mail_data['content'] = $parsedBody["text"];
		}
		if($parsedBody['attachments']){
			$attachmentRes = $zmailApi->uploadAttachment($parsedBody['attachments']);
			$mail_data['attachments'] = json_decode($attachmentRes)->data;
		}

		
		$respObj = $zmailApi->sendMail($mail_data);
		
    }

	private function formatAddressList(?array $addresses): string
	{
		if (empty($addresses)) {
			return '';
		}

		return implode(',', array_map([$this, 'formatAddress'], $addresses));
	}

	private function formatAddress(Address $address): string
	{
		$email = $address->getEmail() ?? '';
		$name = $address->getName();
		return empty($name) ? $email : $name . ' <' . $email . '>';
	}

	private function parseMimePart(AbstractPart $part, array &$parsedBody): void
	{
		if ($part instanceof AbstractMultipartPart) {
			foreach ($part->getParts() as $childPart) {
				$this->parseMimePart($childPart, $parsedBody);
			}
			return;
		}

		if ($part instanceof DataPart) {
			$parsedBody['attachments'][] = [
				'content' => $part->getBody(),
				'name' => $part->getFilename(),
				'mime_type' => $part->getContentType()
			];
			return;
		}

		if ($part instanceof TextPart) {
			if ($part->getMediaSubtype() === 'html') {
				$parsedBody['html'] .= $part->getBody();
			} else {
				$parsedBody['text'] .= $part->getBody();
			}
		}
	}
	
	private function splitNameAndAddress($emailAddress) {
		$result = [
			'name' => '',
			'address' => ''
			];
		$pos = strpos($emailAddress, '<');
		if($pos !== false) {
			$result['address'] =  substr($emailAddress, $pos+1, strlen($emailAddress)-$pos-2);
			$result['name'] = substr($emailAddress,0,$pos-1);
		} else {
			$result['address'] = $emailAddress;
		}
		
		return $result;
	}
	private function getEmailDetails($emailAddressDetails) {
		if(!is_array($emailAddressDetails)){
			$emailAddressDetails = explode( ',', $emailAddressDetails );
		}
		$result = array();
		
		
		foreach($emailAddressDetails as $emailAddress){
			$emailDetail = array();
			$emailDetail["email_address"] = $this->splitNameAndAddress($emailAddress);
			array_push($result,$emailDetail);
		}
		
		return $result;
	}

}
