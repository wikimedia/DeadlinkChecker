<?php
require_once __DIR__ . '/HandshakeRetryChecker.php';

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Wikimedia\DeadlinkChecker\CheckIfDead;

/** Some web servers only accept key exchange methods that OpenSSL doesn't offer by default. */
#[CoversClass( CheckIfDead::class )]
class HandshakeRetryTest extends PHPUnit\Framework\TestCase {
	/** Methods that must only appear in a second request, with their TLS numbers */
	private const RARE_METHODS = [
		'SecP256r1MLKEM768' => 0x11eb, 'SecP384r1MLKEM1024' => 0x11ed,
		'MLKEM512' => 0x0200, 'MLKEM768' => 0x0201, 'MLKEM1024' => 0x0202
	];

	/** @var resource[] */
	private $servers = [];
	/** @var array[] Kept open until the servers end */
	private $pipes = [];
	/** @var string[] */
	private $files = [];
	/** @var bool|null */
	private $tor;

	protected function setUp(): void {
		if ( !function_exists( 'proc_open' ) ) {
			$this->markTestSkipped( 'The local servers require proc_open' );
		}
		$this->tor = CheckIfDead::isTorEnabled();
		HandshakeRetryChecker::setTor( false );
	}

	protected function tearDown(): void {
		HandshakeRetryChecker::setTor( $this->tor );
		foreach ( $this->servers as $server ) {
			proc_terminate( $server );
			proc_close( $server );
		}
		array_map( 'unlink', $this->files );
	}

	public function testRefusedHandshakeGetsOneMoreRequest() {
		$server = $this->startFixture();
		$url = "https://$server/page";
		$checker = new HandshakeRetryChecker( 3, 5, false, false );
		$this->assertSame( [ $url => true ], $checker->areLinksDead( [ $url ] ) );

		$contacts = $this->getContacts( $server );
		$this->assertSame( [], array_intersect( self::RARE_METHODS, $contacts[0][1] ), 'Headers' );
		$this->assertSame( [], array_intersect( self::RARE_METHODS, $contacts[1][1] ), 'Full page' );
		if ( $this->knowsRareMethods() ) {
			$this->assertCount( 3, $contacts );
			$this->assertSame( self::RARE_METHODS, array_intersect( self::RARE_METHODS, $contacts[2][1] ) );
			$this->assertSame( [], array_diff( $contacts[1][1], $contacts[2][1] ), 'The usual methods' );
		} else {
			// Other TLS libraries turn down the list, before or after curl has connected
			$this->assertSame( [], $contacts[2][1] ?? [] );
			$this->assertLessThanOrEqual( 3, count( $contacts ) );
		}

		// Everything we report is about the first request for the page.  The server takes longer to refuse the second.
		$details = $checker->getRequestDetails()[$url];
		$this->assertLessThan( 0.4, $details['total_time'] );
		$this->assertSame( [ $url => 'NO RESPONSE FROM SERVER - Curl Error 0:  - Failed after ' .
			$details['total_time_us'] . ' us' ], $checker->getErrors() );
		$this->assertSame( [ false, true ], array_column( $checker->resultCalls, 0 ) );
	}

	public function testOnlyRefusedLinksAreTriedAgain() {
		$server = $this->startFixture();
		$checker = new HandshakeRetryChecker( 3, 5, false, false );
		$expected = [ "http://$server/200" => false, "http://$server/404" => true, "https://$server/a" => true,
			"http://$server/503" => true, "https://$server/b" => true ];
		$this->assertSame( $expected, $checker->areLinksDead( array_keys( $expected ) ) );

		$contacts = array_column( $this->getContacts( $server ), 1 );
		$requests = array_filter( $contacts, 'is_string' );
		sort( $requests );
		$this->assertSame( [ 'GET /404', 'GET /503', 'HEAD /200', 'HEAD /404', 'HEAD /503' ], $requests );
		// Two requests per link, for the headers and for the page, and then one more
		$offers = [];
		foreach ( array_filter( $contacts, 'is_array' ) as $methods ) {
			$offers[] = array_intersect( self::RARE_METHODS, $methods ) ? 'all' : ( $methods ? 'usual' : 'none' );
		}
		$this->assertSame( 4, array_count_values( $offers )['usual'] );
		$this->assertSame( $this->knowsRareMethods() ? 2 : 0, array_count_values( $offers )['all'] ?? 0 );
	}

	/** Reading how the requests ended must not change what happens to a page that arrived with an error. */
	public function testErrorAfterAnAnswerDoesNotCount() {
		$server = $this->startFixture();
		$url = "http://$server/unreadable";
		$checker = new HandshakeRetryChecker( 3, 5, false, false );
		$this->assertSame( [ $url => false ], $checker->areLinksDead( [ $url ] ) );
		$this->assertSame( [], $checker->getErrors() );
		$this->assertSame( [ true, CURL_HTTP_VERSION_1_1, 200, 0, '' ], end( $checker->resultCalls ) );
		$this->assertSame( [ 'HEAD /unreadable', 'GET /unreadable' ],
			array_column( $this->getContacts( $server ), 1 ) );
	}

	/** The site has answered, so there is no reason for an unusual second request to it. */
	public function testRedirectToServerThatRefuses() {
		$server = $this->startFixture();
		$url = "http://$server/moved";
		$checker = new HandshakeRetryChecker( 3, 5, false, false );
		$checker->followRedirects = true;
		$this->assertSame( [ $url => false ], $checker->areLinksDead( [ $url ] ) );
		$contacts = array_column( $this->getContacts( $server ), 1 );
		$this->assertCount( 3, $contacts );
		$this->assertSame( [ 'HEAD /moved', 'GET /moved' ], array_slice( $contacts, 0, 2 ) );
		$this->assertSame( [], array_intersect( self::RARE_METHODS, $contacts[2] ) );
	}

	public static function provideRareMethods() {
		foreach ( self::RARE_METHODS as $method => $number ) {
			yield $method => [ $method, 'ed25519' ];
		}
		yield 'quantum-safe certificate' => [ 'SecP256r1MLKEM768', 'ML-DSA-65' ];
	}

	#[DataProvider( 'provideRareMethods' )]
	public function testQuantumSafeServer( $method, $keyType ) {
		$server = $this->startOpenSSL( $method, $keyType, '-www' );
		$url = "https://$server/";
		$checker = new HandshakeRetryChecker( 3, 5, false, false );
		$this->assertSame( [ $url => false ], $checker->areLinksDead( [ $url ] ) );
		$this->assertSame( [], $checker->getErrors() );
		$this->assertSame( 200, $checker->getRequestDetails()[$url]['http_code'] );
		$this->assertStringContainsString( 's_server', $checker->getRequestSnapshots()[$url] );
		// The bot overrides these two methods, so they have to see the second request as well
		$this->assertSame( [ [ $url, false, false, CURL_HTTP_VERSION_NONE ],
			[ $url, true, false, CURL_HTTP_VERSION_NONE ],
			[ $url, true, false, CURL_HTTP_VERSION_NONE ] ], $checker->optionCalls );
		$this->assertSame( [ [ false, CURL_HTTP_VERSION_NONE, 0, 0, '' ],
			[ true, CURL_HTTP_VERSION_NONE, 200, 0, '' ] ], $checker->resultCalls );
	}

	public function testErrorPageOfQuantumSafeServer() {
		$page = $this->createFile( "HTTP/1.1 404 Not Found\r\n\r\nfixture response" );
		$server = $this->startOpenSSL( 'MLKEM768', 'ed25519', '-HTTP' );
		$url = "https://$server/" . basename( $page );
		$checker = new HandshakeRetryChecker( 3, 5, false, false );
		$this->assertSame( [ $url => true ], $checker->areLinksDead( [ $url ] ) );
		$this->assertSame( [ $url => 'RESPONSE CODE: 404' ], $checker->getErrors() );
		$this->assertStringEndsWith( 'fixture response', $checker->getRequestSnapshots()[$url] );
	}

	/** Callers that watch the time have to see how long such a server kept us waiting. */
	public function testSilentQuantumSafeServer() {
		$server = $this->startOpenSSL( 'MLKEM768', 'ed25519', '-no_ticket' );
		$url = "https://$server/";
		$checker = new HandshakeRetryChecker( 1, 1, false, false );
		$this->assertSame( [ $url => true ], $checker->areLinksDead( [ $url ] ) );
		$details = $checker->getRequestDetails()[$url];
		$this->assertSame( 0, $details['http_code'] );
		$this->assertGreaterThan( 0.9, $details['total_time'] );
	}

	/** @return bool Whether curl's TLS library knows the rare methods */
	private function knowsRareMethods() {
		return preg_match( '~^OpenSSL/([0-9.]+)~', curl_version()['ssl_version'], $match ) &&
			version_compare( $match[1], '3.5', '>=' );
	}

	/** @return string Address of a server that refuses every TLS handshake */
	private function startFixture() {
		$address = $this->startServer( [ PHP_BINARY, '-n', __DIR__ . '/handshake-server.php', '--fixture' ] );
		$this->assertNotNull( $address, 'The fixture did not start' );
		return $address;
	}

	/**
	 * @param string $server Address of the fixture
	 * @return array[] The client's port and its request or offered methods, for each contact
	 */
	private function getContacts( $server ) {
		return json_decode( file_get_contents( "http://$server/contacts" ), true );
	}

	/**
	 * @param string $method The only key exchange method the server accepts
	 * @param string $keyType Type of the server's certificate
	 * @param string $mode Option that chooses what the server answers
	 * @return string Address of a real quantum-safe server
	 */
	private function startOpenSSL( $method, $keyType, $mode ) {
		$tls = curl_version()['ssl_version'];
		if ( !$this->knowsRareMethods() ) {
			$this->markTestSkipped( "$method needs a curl with OpenSSL 3.5 or newer, this one uses $tls" );
		}
		$file = $this->createFile( '' );
		// Only fixed values and the name of a temporary file enter this command.
		// phpcs:disable MediaWiki.Usage.ForbiddenFunctions
		exec( "openssl req -x509 -newkey $keyType -nodes -subj /CN=localhost -addext subjectAltName=IP:127.0.0.1" .
			' -keyout ' . escapeshellarg( $file ) . ' -out ' . escapeshellarg( $file ) . ' 2>&1', $output, $status );
		// phpcs:enable MediaWiki.Usage.ForbiddenFunctions
		$address = $status === 0 ? $this->startServer( [ 'openssl', 's_server', '-accept', '127.0.0.1:0',
			'-groups', $method, '-cert', $file, $mode ] ) : null;
		if ( $address === null ) {
			$this->markTestSkipped( "$method needs the openssl command, version 3.5 or newer" );
		}
		return $address;
	}

	/**
	 * @param string[] $command Program and arguments of a server that prints its address
	 * @return string|null The address, or null if the server didn't start
	 */
	private function startServer( $command ) {
		// phpcs:ignore MediaWiki.Usage.ForbiddenFunctions
		$server = proc_open( $command, [ [ 'pipe', 'r' ], [ 'pipe', 'w' ], [ 'redirect', 1 ] ], $pipes,
			sys_get_temp_dir() );
		$this->assertIsResource( $server );
		$this->servers[] = $server;
		$this->pipes[] = $pipes;
		do {
			$line = fgets( $pipes[1] );
			if ( $line !== false && preg_match( '~127\.0\.0\.1:[0-9]+~', $line, $match ) ) {
				return $match[0];
			}
		} while ( $line !== false );
		return null;
	}

	/**
	 * @param string $content
	 * @return string Name of a temporary file
	 */
	private function createFile( $content ) {
		$file = tempnam( sys_get_temp_dir(), 'handshake' );
		file_put_contents( $file, $content );
		$this->files[] = $file;
		return $file;
	}
}
