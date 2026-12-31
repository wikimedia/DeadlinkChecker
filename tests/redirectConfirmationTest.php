<?php
require_once __DIR__ . '/../src/CheckIfDead.php';

use PHPUnit\Framework\Attributes\DataProvider;
use Wikimedia\DeadlinkChecker\CheckIfDead;

class redirectConfirmationTest extends \PHPUnit\Framework\TestCase {

	private $responseFile;

	protected function setUp(): void {
		$this->responseFile = tempnam( sys_get_temp_dir(), 'cid-redirect-' );
		file_put_contents( $this->responseFile, 'offline response' );
	}

	protected function tearDown(): void {
		unlink( $this->responseFile );
	}

	#[DataProvider( 'provideFullRequestResults' )]
	public function testFullRequestResults( $requested, $final, $requestedVersion, $actualVersion, $expected ) {
		$checker = new RedirectConfirmationChecker( $this->responseFile, [
			$requested => [ 'effective_url' => $final, 'http_version' => $actualVersion ]
		] );
		$this->assertSame( [ $requested => $expected ],
			$checker->checkFull( [ $requested ], [ $requestedVersion ] ) );
		$this->assertSame( $requestedVersion, $checker->observedVersions[$requested] );
		if ( $expected === true ) {
			$this->assertSame( 'REDIRECT TO ROOT', $checker->getErrors()[$requested] );
		}
	}

	public static function provideFullRequestResults() {
		// Reported URL from https://phabricator.wikimedia.org/T341645.
		$url = 'http://nybrovikings.com/uppdatering-kring-ungdom-och-juniorverksamheten/';
		return [
			'HTTP 1.1 root' => [ $url, 'http://nybrovikings.com/', CURL_HTTP_VERSION_1_1, CURL_HTTP_VERSION_1_1, true ],
			'HTTP 2 root' => [ $url, 'https://www.nybrovikings.com/', CURL_HTTP_VERSION_2_0, CURL_HTTP_VERSION_2_0, true ],
			'root without slash' => [ $url, 'https://nybrovikings.com', CURL_HTTP_VERSION_1_1, CURL_HTTP_VERSION_1_1, true ],
			'fragment on root' => [ $url, 'https://nybrovikings.com/#home', CURL_HTTP_VERSION_1_1, CURL_HTTP_VERSION_1_1, true ],
			'HTTP version mismatch' => [ $url, 'https://nybrovikings.com/', CURL_HTTP_VERSION_1_1, CURL_HTTP_VERSION_2_0, null ],
			'HTTPS canonicalization' => [ $url, str_replace( 'http://', 'https://www.', $url ), CURL_HTTP_VERSION_2_0, CURL_HTTP_VERSION_2_0, false ],
			'homepage canonicalization' => [ 'http://nybrovikings.com/', 'https://www.nybrovikings.com/', CURL_HTTP_VERSION_2_0, CURL_HTTP_VERSION_2_0, false ],
			'moved article' => [ $url, 'https://nybrovikings.com/news/updated-article/', CURL_HTTP_VERSION_1_1, CURL_HTTP_VERSION_1_1, false ],
			'root query retains target' => [ $url, 'https://nybrovikings.com/?article=123', CURL_HTTP_VERSION_1_1, CURL_HTTP_VERSION_1_1, false ],
			'unrelated host' => [ $url, 'https://example.org/', CURL_HTTP_VERSION_1_1, CURL_HTTP_VERSION_1_1, false ]
		];
	}

	#[DataProvider( 'provideStatusResults' )]
	public function testStatusRequiresFullConfirmation( $url, $code, $version, $expected, $error ) {
		$checker = new RedirectConfirmationChecker( $this->responseFile, [
			$url => [ 'effective_url' => $url, 'http_code' => $code, 'http_version' => $version ]
		] );
		$this->assertSame( $expected === true ? null : $expected, $checker->checkHeaders( $url ) );
		$this->assertSame( [ $url => $expected ], $checker->checkFull( [ $url ], [ $version ] ) );
		$this->assertSame( $version, $checker->observedVersions[$url] );
		if ( $error !== null ) {
			$this->assertSame( $error, $checker->getErrors()[$url] );
		}
	}

	public static function provideStatusResults() {
		return [
			'HTTP unexpected status' => [ 'https://example.org/article', 299, CURL_HTTP_VERSION_1_1,
				true, 'HTTP RESPONSE CODE: 299' ],
			'FTP unexpected status' => [ 'ftp://example.org/article', 999, CURL_HTTP_VERSION_NONE,
				true, 'FTP RESPONSE CODE: 999' ],
			'HTTP not found' => [ 'https://example.org/article', 404, CURL_HTTP_VERSION_1_1,
				true, 'RESPONSE CODE: 404' ],
			'HTTP forbidden' => [ 'https://example.org/article', 403, CURL_HTTP_VERSION_1_1,
				true, 'RESPONSE CODE: 403' ],
			// See https://phabricator.wikimedia.org/T445230.
			'HTTP not acceptable (bot blocking)' => [ 'https://example.org/article', 406, CURL_HTTP_VERSION_1_1,
				null, 'RESPONSE CODE: 406' ],
			'HTTP too many requests' => [ 'https://example.org/article', 429, CURL_HTTP_VERSION_1_1,
				null, 'RESPONSE CODE: 429' ],
			'HTTP success' => [ 'https://example.org/article', 200, CURL_HTTP_VERSION_1_1, false, null ],
			'FTP success' => [ 'ftp://example.org/article', 250, CURL_HTTP_VERSION_NONE, false, null ],
		];
	}

	public function testUnexpectedHttpStatusWithVersionMismatchStaysUncertain() {
		$url = 'https://example.org/article';
		$checker = new RedirectConfirmationChecker( $this->responseFile, [
			$url => [ 'effective_url' => $url, 'http_code' => 299, 'http_version' => CURL_HTTP_VERSION_2_0 ]
		] );
		$this->assertSame( [ $url => null ], $checker->checkFull( [ $url ], [ CURL_HTTP_VERSION_1_1 ] ) );
		$this->assertSame( CURL_HTTP_VERSION_1_1, $checker->observedVersions[$url] );
	}

	#[DataProvider( 'provideNoResponseResults' )]
	public function testNoResponseSafeguard( $full, $time, $expected ) {
		$url = 'https://example.org/article';
		$checker = new RedirectConfirmationChecker( $this->responseFile, [
			$url => [ 'effective_url' => $url, 'http_code' => 0, 'http_version' => CURL_HTTP_VERSION_1_1,
				'exec_time' => $time ]
		] );
		$result = $full ? $checker->checkFull( [ $url ], [ CURL_HTTP_VERSION_1_1 ] )[$url] :
			$checker->checkHeaders( $url );
		$this->assertSame( $expected, $result );
		if ( $full && $time < 1000 ) {
			$this->assertSame( 'NO RESPONSE FROM SERVER - POTENTIAL FALSE POSITIVE', $checker->getErrors()[$url] );
		}
	}

	public static function provideNoResponseResults() {
		return [
			'headers immediate failure' => [ false, 0, null ],
			'headers longer failure' => [ false, 2000, null ],
			'full zero time' => [ true, 0, null ],
			'full one microsecond' => [ true, 1, null ],
			'full below threshold' => [ true, 999, null ],
			'full at threshold' => [ true, 1000, true ],
			'full above threshold' => [ true, 2000, true ],
		];
	}

	public function testHeaderResultStillNeedsFullConfirmation() {
		$url = 'http://nybrovikings.com/uppdatering-kring-ungdom-och-juniorverksamheten/';
		$checker = new RedirectConfirmationChecker( $this->responseFile, [
			$url => [ 'effective_url' => 'https://nybrovikings.com/', 'http_version' => CURL_HTTP_VERSION_1_1 ]
		] );
		$this->assertNull( $checker->checkHeaders( $url ) );
	}

	public function testFullBatchKeepsEachRequestsHttpVersion() {
		$first = 'http://nybrovikings.com/uppdatering-kring-ungdom-och-juniorverksamheten/';
		$second = 'https://example.org/article';
		$checker = new RedirectConfirmationChecker( $this->responseFile, [
			$first => [ 'effective_url' => 'https://nybrovikings.com/', 'http_version' => CURL_HTTP_VERSION_1_1 ],
			$second => [ 'effective_url' => 'https://example.org/', 'http_version' => CURL_HTTP_VERSION_2_0 ]
		] );
		$this->assertSame( [ $first => true, $second => true ],
			$checker->checkFull( [ $first, $second ], [ CURL_HTTP_VERSION_1_1, CURL_HTTP_VERSION_2_0 ] ) );
		$this->assertSame( [ $first => CURL_HTTP_VERSION_1_1, $second => CURL_HTTP_VERSION_2_0 ],
			$checker->observedVersions );
	}
}

/** Run the real full-request loop with local bytes and fixed HTTP evidence. */
class RedirectConfirmationChecker extends CheckIfDead {

	private $responseFile;
	private $responses;
	public $observedVersions = [];

	public function __construct( $responseFile, $responses ) {
		parent::__construct();
		$this->responseFile = $responseFile;
		$this->responses = $responses;
	}

	public function checkFull( $urls, $versions ) {
		return $this->performFullRequest( $urls, $versions );
	}

	public function checkHeaders( $url ) {
		return $this->processCurlResults( [ 'url' => $url, 'rawurl' => $url ], false );
	}

	protected function getCurlOptions( $url, $full = false, $tor = false, $httpVersion = CURL_HTTP_VERSION_NONE ) {
		return [ CURLOPT_URL => 'file://' . $this->responseFile, CURLOPT_RETURNTRANSFER => true ];
	}

	protected function processCurlResults( $curlInfo, $full = false, $httpVersion = CURL_HTTP_VERSION_NONE ) {
		$this->observedVersions[$curlInfo['rawurl']] = $httpVersion;
		$curlInfo = array_replace( $curlInfo, [ 'http_code' => 200, 'curl_error' => 0 ],
			$this->responses[$curlInfo['rawurl']] );
		return parent::processCurlResults( $curlInfo, $full, $httpVersion );
	}
}
