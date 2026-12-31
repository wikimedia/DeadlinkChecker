<?php

require_once __DIR__ . '/SnapshotHttpChecker.php';
require_once __DIR__ . '/SnapshotBudgetChecker.php';

/** @covers \Wikimedia\DeadlinkChecker\CheckIfDead */
class SnapshotHttpTest extends \PHPUnit\Framework\TestCase {
	/** @var resource */
	private static $server;
	/** @var string */
	private static $base;
	/** @var SnapshotHttpChecker */
	private $checker;
	/** @var bool|null */
	private $previousTor;

	public static function setUpBeforeClass(): void {
		if ( !function_exists( 'proc_open' ) ) {
			self::markTestSkipped( 'Loopback fixture requires proc_open.' );
		}
		self::$server = self::startFixture( [ PHP_BINARY, __DIR__ . '/fixtures/snapshot-server.php' ], $pipes );
		stream_set_timeout( $pipes[1], 10 );
		$address = trim( (string)fgets( $pipes[1] ) );
		fclose( $pipes[1] );
		self::assertMatchesRegularExpression( '/^127\.0\.0\.1:\d+$/', $address );
		self::$base = 'http://' . $address;
	}

	/**
	 * @param string[] $command
	 * @param array &$pipes
	 * @return resource
	 */
	private static function startFixture( $command, &$pipes ) {
		if ( PHP_VERSION_ID < 70400 ) {
			$command = ( DIRECTORY_SEPARATOR === '/' ? 'exec ' : '' ) .
				implode( ' ', array_map( 'escapeshellarg', $command ) );
		}
		// phpcs:ignore MediaWiki.Usage.ForbiddenFunctions.proc_open -- Fixed local PHP fixture, no user input.
		$process = proc_open( $command, [ 1 => [ 'pipe', 'w' ] ], $pipes );
		self::assertIsResource( $process );
		return $process;
	}

	public static function tearDownAfterClass(): void {
		if ( self::$server ) {
			proc_terminate( self::$server );
			proc_close( self::$server );
		}
	}

	protected function setUp(): void {
		$this->previousTor = SnapshotHttpChecker::isTorEnabled();
		SnapshotBudgetChecker::setTor( false );
		$this->checker = new SnapshotHttpChecker( 10, 15, false, false );
	}

	protected function tearDown(): void {
		SnapshotBudgetChecker::setTor( $this->previousTor );
		unset( $this->checker );
	}

	/** @dataProvider provideResponses */
	public function testResponse( $path, $expected, $error ) {
		if ( $path === '/gzip' && ( !function_exists( 'gzencode' ) ||
			!( curl_version()['features'] & CURL_VERSION_LIBZ ) ) ) {
			$this->markTestSkipped( 'Requires gzip support.' );
		}
		$url = self::$base . $path;
		$this->assertSame( $expected, $this->checker->isLinkDead( $url ) );
		$this->assertSame( [ $url => '' ], $this->checker->getRequestSnapshots() );
		$this->assertSame( [ $url ], $this->checker->getDiscardedSnapshots() );
		$this->assertSame( 0, $this->checker->errorsByUrl[$url] );
		$this->assertSame( $error ? [ $url => $error ] : [], $this->checker->getErrors() );
		if ( $path === '/gzip' ) {
			$this->assertLessThan( 8388608, $this->checker->getRequestDetails()[$url]['size_download'] );
		}
	}

	public static function provideResponses() {
		return [
			'one byte over' => [ '/over', false, null ],
			'headers count' => [ '/headers', false, null ],
			'decoded gzip' => [ '/gzip', false, null ],
			'chunked' => [ '/chunked', false, null ],
			'two redirects' => [ '/redirect', false, null ],
			'dead' => [ '/missing', true, 'RESPONSE CODE: 404' ],
			'rate limited' => [ '/busy', null, 'RESPONSE CODE: 429' ],
		];
	}

	public function testOriginalUrlIsUsedForDiscardedSnapshot() {
		$url = str_replace( 'http:', 'HTTP:', self::$base ) . '/large';
		$this->assertFalse( $this->checker->isLinkDead( $url ) );
		$this->assertSame( [ $url ], $this->checker->getDiscardedSnapshots() );
		$this->assertSame( [ $url => '' ], $this->checker->getRequestSnapshots() );
	}

	public function testChunkedBodyIsDecoded() {
		$url = self::$base . '/chunked-small';
		$this->assertFalse( $this->checker->isLinkDead( $url ) );
		$this->assertStringEndsWith( str_repeat( 'x', 65536 ) . 'end', $this->checker->getRequestSnapshots()[$url] );
		$this->assertSame( [], $this->checker->getDiscardedSnapshots() );
	}

	public function testInterleavedRequests() {
		$urls = [ self::$base . '/pair1', self::$base . '/pair2' ];
		$this->assertSame( array_fill_keys( $urls, false ), $this->checker->areLinksDead( $urls ) );
		$this->assertSame( array_fill_keys( $urls, '' ), $this->checker->getRequestSnapshots() );
		$this->assertEqualsCanonicalizing( $urls, $this->checker->getDiscardedSnapshots() );
		$this->assertSame( array_fill_keys( $urls, 0 ), $this->checker->errorsByUrl );
	}

	public function testExactBatchAndReset() {
		$urls = [];
		for ( $i = 0; $i < 4; $i++ ) {
			$urls[] = self::$base . '/exact' . $i;
		}
		$this->assertSame( array_fill_keys( $urls, false ), $this->checker->areLinksDead( $urls ) );
		$this->assertSame( array_fill_keys( $urls, 8388608 ),
			array_map( 'strlen', $this->checker->getRequestSnapshots() ) );
		$this->assertSame( [], $this->checker->getDiscardedSnapshots() );
		$small = self::$base . '/small';
		$this->assertFalse( $this->checker->nextGroup( $small ) );
		$this->assertSame( [ $small ], $this->checker->getDiscardedSnapshots() );
		$this->assertFalse( $this->checker->isLinkDead( $small ) );
		$this->assertSame( [ $small ], array_keys( $this->checker->getRequestSnapshots() ) );
		$this->assertStringEndsWith( 'xxx', $this->checker->getRequestSnapshots()[$small] );
		$this->assertSame( [], $this->checker->getDiscardedSnapshots() );
		$this->assertFalse( $this->checker->isLinkDead( self::$base . '/head' ) );
		$this->assertSame( [], $this->checker->getRequestSnapshots() );
	}

	public function testRepeatedBatchesReleaseBodies() {
		$url = self::$base . '/large';
		$this->assertFalse( $this->checker->isLinkDead( $url ) );
		gc_collect_cycles();
		$baseline = memory_get_usage();
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertFalse( $this->checker->isLinkDead( $url ) );
			$this->assertSame( [ $url ], $this->checker->getDiscardedSnapshots() );
		}
		gc_collect_cycles();
		// Allow allocator noise but fail if even one full body remains live.
		$this->assertLessThan( 8388608, memory_get_usage() - $baseline );
	}

	public function testConcurrentSmallAndOversizedResponses() {
		$large = self::$base . '/pair1';
		$small = self::$base . '/pair-small';
		$this->assertSame( [ $large => false, $small => false ],
			$this->checker->areLinksDead( [ $large, $small ] ) );
		$snapshots = $this->checker->getRequestSnapshots();
		$this->assertSame( '', $snapshots[$large] );
		$this->assertStringEndsWith( 'xxx', $snapshots[$small] );
		$this->assertSame( [ $large ], $this->checker->getDiscardedSnapshots() );
		$this->assertSame( 8388608 + 32768, (int)$this->checker->getRequestDetails()[$large]['size_download'] );
	}

	public function testConcurrentMixedHttpStatuses() {
		$ok = self::$base . '/large';
		$missing = self::$base . '/missing';
		$busy = self::$base . '/busy';
		$urls = [ $ok, $missing, $busy ];
		$this->assertSame( [ $ok => false, $missing => true, $busy => null ],
			$this->checker->areLinksDead( $urls ) );
		$this->assertSame( [ $missing => 'RESPONSE CODE: 404', $busy => 'RESPONSE CODE: 429' ],
			$this->checker->getErrors() );
		$this->assertEqualsCanonicalizing( $urls, $this->checker->getDiscardedSnapshots() );
		$this->assertSame( array_fill_keys( $urls, '' ), $this->checker->getRequestSnapshots() );
	}

	public function testRedirectHeadersAloneExceedBudget() {
		// Each response fits on its own. Together the two header blocks exceed 100 bytes.
		$checker = new class( 10, 15, false, false ) extends SnapshotHttpChecker {
			protected const MAX_SNAPSHOT_BYTES = 100;
		};
		$small = self::$base . '/small';
		$hop = self::$base . '/short-hop';
		$this->assertFalse( $checker->isLinkDead( $small ) );
		$this->assertStringEndsWith( 'xxx', $checker->getRequestSnapshots()[$small] );
		$this->assertFalse( $checker->isLinkDead( $hop ) );
		$this->assertSame( 1, $checker->getRequestDetails()[$hop]['redirect_count'] );
		$this->assertSame( [ $hop => '' ], $checker->getRequestSnapshots() );
		$this->assertSame( [ $hop ], $checker->getDiscardedSnapshots() );
	}

	public function testOversizedResponseUnderMemoryLimit() {
		$process = self::startFixture( [
			PHP_BINARY, '-d', 'memory_limit=32M', __DIR__ . '/fixtures/snapshot-client.php', self::$base
		], $pipes );
		$output = stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		$this->assertSame( 0, proc_close( $process ), $output );
		$url = self::$base . '/stream';
		$this->assertSame( [ false, 64 * 1024 * 1024, [ $url => '' ], [ $url ] ], json_decode( $output, true ) );
	}
}
