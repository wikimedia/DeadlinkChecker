<?php

require_once __DIR__ . '/../src/CheckIfDead.php';

use Wikimedia\DeadlinkChecker\CheckIfDead;

class ExpiredBatchChecker extends CheckIfDead {
	private $timestamp = 0;

	protected function monotonicSeconds() {
		return $this->timestamp++;
	}
}

$checker = new ExpiredBatchChecker( 20, 60, false, true, false, '127.0.0.1', false, 1 );
$urls = [ 'https://example.org/one', 'https://example.org/two' ];
if ( $checker->areLinksDead( $urls ) !== array_fill_keys( $urls, null ) ||
	$checker->areLinksDead( $urls ) !== array_fill_keys( $urls, null )
) {
	throw new RuntimeException( 'An expired batch must leave every unfinished result unknown' );
}

class PartialBatchChecker extends CheckIfDead {
	public $fixture;
	private $timestamp = 0;

	public function __construct() {
		parent::__construct( 20, 60, false, true, false, '127.0.0.1', false, 5 );
		self::$torEnabled = false;
	}

	protected function monotonicSeconds() {
		return $this->timestamp;
	}

	protected function getCurlOptions( $url, $full = false, $tor = false, $httpVersion = CURL_HTTP_VERSION_NONE ) {
		return [ CURLOPT_URL => 'file://' . $this->fixture, CURLOPT_RETURNTRANSFER => true ];
	}

	protected function processCurlResults( $curlInfo, $full = false, $httpVersion = CURL_HTTP_VERSION_NONE ) {
		$this->timestamp = 5;
		return false;
	}
}

$fixture = tempnam( sys_get_temp_dir(), 'deadlink-deadline-' );
try {
	file_put_contents( $fixture, 'sample' );
	$checker = new PartialBatchChecker();
	$checker->fixture = $fixture;
	if ( $checker->areLinksDead( $urls ) !== [ $urls[0] => false, $urls[1] => null ] ) {
		throw new RuntimeException( 'Keep completed checks when the deadline leaves a later group unstarted' );
	}
} finally {
	unlink( $fixture );
}
