<?php

require_once __DIR__ . '/../src/CheckIfDead.php';

use Wikimedia\DeadlinkChecker\CheckIfDead;

class SnapshotHttpChecker extends CheckIfDead {
	/** @var int[] */
	public $errorsByUrl = [];

	/** @inheritDoc */
	protected function getCurlOptions( $url, $full = false, $tor = false, $httpVersion = CURL_HTTP_VERSION_NONE ) {
		$options = parent::getCurlOptions( $url, $full, $tor, $httpVersion );
		$options[CURLOPT_PROXY] = '';
		unset( $options[CURLOPT_COOKIEJAR] );
		return $options;
	}

	/** @inheritDoc */
	protected function processCurlResults( $curlInfo, $full = false, $httpVersion = CURL_HTTP_VERSION_NONE ) {
		if ( $full ) {
			$this->errorsByUrl[$curlInfo['rawurl']] = $curlInfo['curl_error'];
		}
		return parent::processCurlResults( $curlInfo, $full, $httpVersion );
	}

	/**
	 * @param string $url
	 * @return bool|null
	 */
	public function nextGroup( $url ) {
		return $this->performFullRequest( [ $url ], [ CURL_HTTP_VERSION_NONE ] )[$url];
	}
}
