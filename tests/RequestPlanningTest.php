<?php
require_once __DIR__ . '/../vendor/autoload.php';

require_once __DIR__ . '/RequestPlanningChecker.php';

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Wikimedia\DeadlinkChecker\CheckIfDead;

#[CoversClass( CheckIfDead::class )]
class RequestPlanningTest extends PHPUnit\Framework\TestCase {
	public function testHostScheduling() {
		$checker = new RequestPlanningChecker();
		$a = 'https://a.example/1';
		$b = 'http://a.example/2';
		$c = 'https://c.example/1';
		$d = 'https://c.example/2';
		$this->assertSame( [
			[ 'a.example' => $a, 'c.example' => $c ],
			[ 'a.example' => $b, 'c.example' => $d ],
			[ 'a.example' => $a ]
		], $checker->batches( [ $a, $b, $a, $c, $d ] ) );
		$this->assertSame( [], $checker->batches( [] ) );
		$this->assertSame( [ [ '' => 'file:///path' ] ], $checker->batches( [ 'file:///path' ] ) );
		$parallel = new RequestPlanningChecker( 10, 20, false, false );
		$urls = [ 7 => $a, 12 => $b, 21 => $a ];
		$this->assertSame( [ $urls ], $parallel->batches( $urls ) );
	}

	public static function provideProtocols() {
		return [
			[ false, 'BAD URL' ],
			[ 'example.org/page', 'BAD URL' ],
			[ 'gopher://example.org', 'UNSUPPORTED' ],
			[ 'FTP://example.org', 'FTP' ],
			[ 'Mms://example.org', 'MMS' ],
			[ 'rtsp://example.org', 'RTSP' ],
			[ 'http://example.org/path.onion', 'HTTP' ],
			[ 'HTTPS://site.onion.example/', 'HTTPS' ]
		];
	}

	#[DataProvider( 'provideProtocols' )]
	public function testProtocol( $url, $expected ) {
		$this->assertSame( $expected, ( new RequestPlanningChecker() )->requestType( $url ) );
	}

	public function testProxySelection() {
		$previous = CheckIfDead::isTorEnabled();
		$checker = new RequestPlanningChecker();
		$url = 'https://site.ONION/path';
		try {
			RequestPlanningChecker::setTor( false );
			$this->assertSame( 'UNSUPPORTED', $checker->requestType( $url ) );
			$options = $checker->options( $url, false, CURL_HTTP_VERSION_NONE, true );
			$this->assertArrayNotHasKey( CURLOPT_PROXY, $options );
			RequestPlanningChecker::setTor( true );
			$this->assertSame( 'HTTPS', $checker->requestType( $url ) );
			$options = $checker->options( $url, false, CURL_HTTP_VERSION_NONE, true );
			$this->assertSame( CURLPROXY_SOCKS5_HOSTNAME, $options[CURLOPT_PROXYTYPE] );
			$this->assertTrue( $options[CURLOPT_HTTPPROXYTUNNEL] );
			$direct = $checker->options( $url, false, CURL_HTTP_VERSION_NONE );
			$this->assertArrayNotHasKey( CURLOPT_PROXY, $direct );
		} finally {
			RequestPlanningChecker::setTor( $previous );
		}
	}

	public static function provideHttpVersions() {
		foreach ( [ CURL_HTTP_VERSION_NONE, CURL_HTTP_VERSION_1_0, CURL_HTTP_VERSION_1_1 ] as $version ) {
			yield [ 'https', $version, 'Cache-Control: max-age=0', false ];
		}
		foreach ( [ CURL_HTTP_VERSION_2_0, CURL_HTTP_VERSION_2TLS ] as $version ) {
			yield [ 'http', $version, 'cache-control: max-age=0', false ];
			yield [ 'https', $version, 'cache-control: max-age=0', true ];
		}
	}

	#[DataProvider( 'provideHttpVersions' )]
	public function testHttpOptions( $scheme, $version, $header, $fetch ) {
		$checker = new RequestPlanningChecker( 7, 19, 'Fixture' );
		$url = "$scheme://example.org/article";
		$probe = $checker->options( $url, false, $version );
		$this->assertSame( 7, $probe[CURLOPT_TIMEOUT] );
		$this->assertSame( 'Fixture', $probe[CURLOPT_USERAGENT] );
		$this->assertSame( 1, $probe[CURLOPT_NOBODY] );
		$full = $checker->options( $url, true, $version );
		$this->assertArrayNotHasKey( CURLOPT_NOBODY, $full );
		$this->assertSame( 19, $full[CURLOPT_TIMEOUT] );
		$this->assertSame( $version, $full[CURLOPT_HTTP_VERSION] );
		$this->assertContains( $header, $full[CURLOPT_HTTPHEADER] );
		$this->assertSame( $fetch, in_array( 'sec-fetch-mode: navigate', $full[CURLOPT_HTTPHEADER], true ) );
		$this->assertStringContainsString( 'gzip', $full[CURLOPT_ENCODING] );
	}

	public function testNonHttpOptions() {
		$checker = new RequestPlanningChecker();
		foreach ( [ 'MMS', 'rtsp' ] as $scheme ) {
			$options = $checker->options( "$scheme://example.org/live", true, CURL_HTTP_VERSION_NONE );
			$this->assertSame( 'rtsp://example.org/live', $options[CURLOPT_URL] );
			$this->assertSame( [], $options[CURLOPT_HTTPHEADER] );
			$this->assertArrayNotHasKey( CURLOPT_ENCODING, $options );
		}
		$url = 'ftp://example.org/file';
		$probe = $checker->options( $url, false, CURL_HTTP_VERSION_NONE );
		$this->assertArrayNotHasKey( CURLOPT_USERPWD, $probe );
		$full = $checker->options( $url, true, CURL_HTTP_VERSION_NONE );
		$this->assertStringStartsWith( 'anonymous:', $full[CURLOPT_USERPWD] );
		$this->assertSame( CURLFTPMETHOD_SINGLECWD, $full[CURLOPT_FTP_FILEMETHOD] );
		$this->assertArrayNotHasKey( CURLOPT_HTTPHEADER, $full );
	}

	public function testUnlistedHttpVersion() {
		$checker = new RequestPlanningChecker();
		$options = $checker->options( 'https://example.org/', true, CURL_HTTP_VERSION_3 );
		$this->assertSame( [], $options[CURLOPT_HTTPHEADER] );
	}

	public static function provideFailures() {
		foreach ( [ 400, 404, 406, 410, 429, 500, 503, 599 ] as $code ) {
			yield [ $code, 0, false, null, [] ];
			$result = in_array( $code, [ 406, 429 ], true ) ? null : true;
			yield [ $code, 0, true, $result, [ 'original' => "RESPONSE CODE: $code" ] ];
		}
		foreach ( [ 6, 7, 28, 47, 52, 60 ] as $error ) {
			yield [ 0, $error, true, true, [ 'original' => "Curl Error $error: fixture" ] ];
		}
		yield [ 200, 0, true, false, [] ];
	}

	#[DataProvider( 'provideFailures' )]
	public function testClassification( $code, $error, $full, $expected, $errors ) {
		$checker = new RequestPlanningChecker();
		$this->assertSame( $expected, $checker->classify( $code, $error, $full ) );
		$this->assertSame( $errors, $checker->getErrors() );
	}
}
