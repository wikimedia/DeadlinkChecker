<?php
require_once __DIR__ . '/../src/CheckIfDead.php';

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

	/** @dataProvider provideFullRequestResults */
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

	public function provideFullRequestResults() {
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
