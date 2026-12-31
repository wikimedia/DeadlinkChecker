<?php
require_once __DIR__ . '/RequestPlanningChecker.php';

class BotContractChecker extends RequestPlanningChecker {
	/** @var array */
	public $batchesSeen = [];

	/** @inheritDoc */
	public function areLinksDead( $urls ) {
		$this->batchesSeen[] = $urls;
		return parent::areLinksDead( $urls );
	}

	/** @inheritDoc */
	protected function getCurlOptions( $url, $full = false, $tor = false, $httpVersion = CURL_HTTP_VERSION_NONE ) {
		if ( parse_url( $url, PHP_URL_HOST ) !== '127.0.0.1' ) {
			throw new LogicException( 'Expected loopback URL' );
		}
		$options = parent::getCurlOptions( $url, $full, $tor, $httpVersion );
		$options[CURLOPT_PROXY] = '';
		$options[CURLOPT_FOLLOWLOCATION] = false;
		unset( $options[CURLOPT_COOKIEJAR] );
		return $options;
	}
}
