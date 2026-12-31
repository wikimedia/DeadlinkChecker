<?php
require_once __DIR__ . '/BotContractChecker.php';

/** Keeps a record of the calls to the methods that the bot overrides */
class HandshakeRetryChecker extends BotContractChecker {
	/** @var array */
	public $optionCalls = [];
	/** @var array */
	public $resultCalls = [];
	/** @var bool Whether to follow redirects, for servers that only redirect to themselves */
	public $followRedirects = false;

	/** @inheritDoc */
	protected function getCurlOptions( $url, $full = false, $tor = false, $httpVersion = CURL_HTTP_VERSION_NONE ) {
		$this->optionCalls[] = [ $url, $full, $tor, $httpVersion ];
		$options = parent::getCurlOptions( $url, $full, $tor, $httpVersion );
		$options[CURLOPT_FOLLOWLOCATION] = $this->followRedirects;
		return $options;
	}

	/** @inheritDoc */
	protected function processCurlResults( $curlInfo, $full = false, $httpVersion = CURL_HTTP_VERSION_NONE ) {
		$this->resultCalls[] = [ $full, $httpVersion, $this->details[$curlInfo['rawurl']]['http_code'],
			$curlInfo['curl_error'], $curlInfo['curl_error_msg'] ];
		return parent::processCurlResults( $curlInfo, $full, $httpVersion );
	}
}
