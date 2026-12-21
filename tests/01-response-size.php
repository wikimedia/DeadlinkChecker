<?php

require_once __DIR__ . '/../src/CheckIfDead.php';

use Wikimedia\DeadlinkChecker\CheckIfDead;

class SnapshotBudgetChecker extends CheckIfDead {
	protected const MAX_SNAPSHOT_BYTES = 5;
	protected const MAX_BATCH_SNAPSHOT_BYTES = 8;

	public function append( &$body, $chunk ) {
		return $this->appendSnapshotChunk( $body, $chunk );
	}
}

$checker = new SnapshotBudgetChecker();
$first = $second = '';
if ( !$checker->append( $first, 'one' ) || !$checker->append( $first, '23' ) ||
	$checker->append( $first, '4' ) || $first !== 'one23' ||
	!$checker->append( $second, 'two' ) || $checker->append( $second, '4' ) || $second !== 'two'
) {
	throw new RuntimeException( 'Response and batch limits must preserve only accepted bytes' );
}

class SnapshotTransferChecker extends SnapshotBudgetChecker {
	public $fixture;

	public function transfer( $url ) {
		return $this->performFullRequest( [ $url ], [ CURL_HTTP_VERSION_NONE ] );
	}

	protected function getCurlOptions( $url, $full = false, $tor = false, $httpVersion = CURL_HTTP_VERSION_NONE ) {
		return [ CURLOPT_URL => 'file://' . $this->fixture, CURLOPT_RETURNTRANSFER => true ];
	}

	protected function processCurlResults( $curlInfo, $full = false, $httpVersion = CURL_HTTP_VERSION_NONE ) {
		return false;
	}
}

$url = 'https://example.org/';
$fixture = tempnam( sys_get_temp_dir(), 'deadlink-snapshot-' );
try {
	$checker = new SnapshotTransferChecker();
	$checker->fixture = $fixture;
	file_put_contents( $fixture, 'small' );
	if ( $checker->transfer( $url ) !== [ $url => false ] || $checker->getRequestSnapshots()[$url] !== 'small' ) {
		throw new RuntimeException( 'A completed response within the limit must remain available' );
	}
	file_put_contents( $fixture, 'sample' );
	if ( $checker->transfer( $url ) !== [ $url => null ] || $checker->getRequestSnapshots()[$url] !== '' ) {
		throw new RuntimeException( 'A response over the limit must remain inconclusive' );
	}
} finally {
	unlink( $fixture );
}
