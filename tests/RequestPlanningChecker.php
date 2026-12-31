<?php
require_once __DIR__ . '/../vendor/autoload.php';

use Wikimedia\DeadlinkChecker\CheckIfDead;

class RequestPlanningChecker extends CheckIfDead {
	/**
	 * @param array $urls
	 * @return array
	 */
	public function batches( $urls ) {
		$this->queueRequests( $urls );
		return $this->curlQueue;
	}

	/**
	 * @param string|false $url
	 * @return string
	 */
	public function requestType( $url ) {
		return $this->getRequestType( $url );
	}

	/**
	 * @param string $url
	 * @param bool $full
	 * @param int $version
	 * @param bool $tor
	 * @return array
	 */
	public function options( $url, $full, $version, $tor = false ) {
		return $this->getCurlOptions( $url, $full, $tor, $version );
	}

	/**
	 * @param bool|null $enabled
	 * @return void
	 */
	public static function setTor( $enabled ) {
		self::$torEnabled = $enabled;
	}

	/**
	 * @param int $code
	 * @param int $error
	 * @param bool $full
	 * @return bool|null
	 */
	public function classify( $code, $error, $full ) {
		return $this->processCurlResults( [
			'url' => 'https://example.org/a',
			'effective_url' => 'https://example.org/a',
			'rawurl' => 'original',
			'http_code' => $code,
			'http_version' => CURL_HTTP_VERSION_NONE,
			'curl_error' => $error,
			'curl_error_msg' => 'fixture',
			'exec_time' => 5000
		], $full );
	}
}
