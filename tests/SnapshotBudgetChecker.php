<?php

require_once __DIR__ . '/../src/CheckIfDead.php';

use Wikimedia\DeadlinkChecker\CheckIfDead;

class SnapshotBudgetChecker extends CheckIfDead {
	protected const MAX_SNAPSHOT_BYTES = 5;
	protected const MAX_BATCH_SNAPSHOT_BYTES = 8;
	/** @var string */
	public $fixture;
	/** @var int */
	public $status = 200;
	/** @var int */
	public $error = 0;
	/** @var int|null */
	public $transferError;
	/** @var int */
	public $attempts = 0;

	public function downloaded() {
		return reset( $this->details )['size_download'];
	}

	/**
	 * @inheritDoc
	 */
	protected function appendSnapshotChunk( &$buffer, $chunk ) {
		$this->attempts++;
		return parent::appendSnapshotChunk( $buffer, $chunk );
	}

	/**
	 * @param bool $value
	 */
	public static function setTor( $value ) {
		self::$torEnabled = $value;
	}

	/**
	 * @param string &$body
	 * @param string $chunk
	 * @return bool
	 */
	public function append( &$body, $chunk ) {
		return $this->appendSnapshotChunk( $body, $chunk );
	}

	/**
	 * @param string $url
	 * @return bool|null
	 */
	public function transfer( $url ) {
		return $this->performFullRequest( [ $url ], [ CURL_HTTP_VERSION_NONE ] )[$url];
	}

	/**
	 * @inheritDoc
	 */
	protected function getCurlOptions( $url, $full = false, $tor = false, $httpVersion = CURL_HTTP_VERSION_NONE ) {
		return [ CURLOPT_URL => 'file://' . $this->fixture, CURLOPT_RETURNTRANSFER => true ];
	}

	/**
	 * @inheritDoc
	 */
	protected function processCurlResults( $curlInfo, $full = false, $httpVersion = CURL_HTTP_VERSION_NONE ) {
		if ( !$full ) {
			return null;
		}
		// Keep the real file transfer result separate from simulated HTTP metadata.
		$this->transferError = $curlInfo['curl_error'];
		$curlInfo['effective_url'] = $curlInfo['url'];
		$curlInfo['http_code'] = $this->status;
		if ( $this->error ) {
			$curlInfo['curl_error'] = $this->error;
			$curlInfo['curl_error_msg'] = 'fixture';
		}
		return parent::processCurlResults( $curlInfo, true, $httpVersion );
	}
}
