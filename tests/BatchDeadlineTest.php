<?php

require_once __DIR__ . '/../src/CheckIfDead.php';

use Wikimedia\DeadlinkChecker\CheckIfDead;

class BatchDeadlineTest extends \PHPUnit\Framework\TestCase {
	private const A = 'https://a.example/';
	private const B = 'https://b.example/';
	private $fixture;
	private $checker;
	private $previousTor;

	protected function setUp(): void {
		$this->previousTor = CheckIfDead::isTorEnabled();
		BatchDeadlineChecker::setTor( false );
		$this->fixture = tempnam( sys_get_temp_dir(), 'deadline-' );
		file_put_contents( $this->fixture, 'ok' );
		$this->checker = new BatchDeadlineChecker( 20, 60, false, false, false, '127.0.0.1', false, 5 );
		$this->checker->fixture = $this->fixture;
	}

	protected function tearDown(): void {
		BatchDeadlineChecker::setTor( $this->previousTor );
		unlink( $this->fixture );
	}

	public function testAlreadyExpiredBeforeProbe() {
		BatchDeadlineChecker::setTor( null );
		$this->checker->expire = 'immediate';
		$urls = [ self::A, self::B ];
		$this->assertSame( array_fill_keys( $urls, null ), $this->checker->areLinksDead( $urls ) );
		$this->assertSame( [], $this->checker->started );
	}

	public function testEmptyAndUnsupported() {
		$this->assertSame( [], $this->checker->areLinksDead( [] ) );
		$this->assertNull( $this->checker->isLinkDead( 'chrome://example/' ) );
		$this->assertTrue( $this->checker->isLinkDead( 'https:///bad' ) );
		$this->assertSame( [], $this->checker->started );
	}

	/** @dataProvider provideTimeouts */
	public function testTimeoutOrigin( $seconds, $milliseconds, $limited ) {
		$this->checker->seconds = $seconds;
		$this->assertFalse( $this->checker->isLinkDead( self::A ) );
		$this->assertSame( [ $milliseconds, $limited ], $this->checker->observed );
		// A batch-limited timeout is inconclusive even before the next clock tick.
		$this->assertSame( !$limited, $this->checker->acceptTimeout( $limited ) );
	}

	public static function provideTimeouts() {
		return [ [ 0, 5000, true ], [ 2, 2000, false ], [ 5, 5000, true ], [ 60, 5000, true ] ];
	}

	public function testProbeInterruptedAndRetried() {
		BatchDeadlineChecker::setTor( null );
		$this->checker->expire = 'probe';
		$this->assertNull( $this->checker->isLinkDead( self::A ) );
		$this->assertNull( CheckIfDead::isTorEnabled() );
		$this->checker->expire = '';
		$this->assertFalse( $this->checker->isLinkDead( self::A ) );
		$this->assertSame( 2, $this->checker->probes );
	}

	/** @dataProvider providePhases */
	public function testExpiryStopsSetupAndNextCallGetsFreshBudget( $phase ) {
		$this->checker->expire = $phase;
		$this->checker->fallback = true;
		$this->assertSame( [ self::A => null, self::B => null ],
			$this->checker->areLinksDead( [ self::A, self::B ] ) );
		$this->assertSame( [ self::A ], $this->checker->started[$phase] );
		$this->assertSame( [], $this->checker->getRequestSnapshots() );
		$this->checker->expire = '';
		$this->assertFalse( $this->checker->isLinkDead( self::B ) );
		$this->assertSame( [ self::B => 'ok' ], $this->checker->getRequestSnapshots() );
	}

	public static function providePhases() {
		return [ [ 'header' ], [ 'full' ] ];
	}

	public function testCompletedGroupSurvivesExpiry() {
		$this->checker->queueByDomain();
		$this->checker->expire = 'processed';
		$second = self::A . 'two';
		$this->assertSame( [ self::A => false, $second => null ],
			$this->checker->areLinksDead( [ self::A, $second ] ) );
		$this->assertSame( [ self::A ], $this->checker->started['header'] );
	}

	public function testAliasesDoNotOverwriteIndependentResult() {
		$a = 'https://A.example';
		$b = 'https://a.example:443/';
		$this->checker->fallback = [ $a, $b ];
		$this->checker->answers = [ $a => true, $b => null ];
		$this->assertSame( [ self::A => false, $a => true, $b => null ],
			$this->checker->areLinksDead( [ self::A, $a, $b ] ) );
		$this->assertSame( [ self::A, self::A ], $this->checker->started['full'] );
		$this->assertSame( [ $a => 'ok', $b => 'ok' ], $this->checker->getRequestSnapshots() );
	}

	public function testExceptionClearsDeadline() {
		$this->checker->expire = 'throw';
		try {
			$this->checker->isLinkDead( self::A );
			$this->fail( 'The fixture should throw.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'fixture', $e->getMessage() );
		}
		$options = [ CURLOPT_TIMEOUT => 0 ];
		$this->assertFalse( $this->checker->applyOutsideBatch( $options ) );
		$this->assertSame( [ CURLOPT_TIMEOUT => 0 ], $options );
	}
}

class BatchDeadlineChecker extends CheckIfDead {
	public $fixture;
	public $now = 0;
	public $seconds = 0;
	public $expire = '';
	public $started = [];
	public $fallback = [];
	public $answers = [];
	public $probes = 0;
	public $observed;

	public static function setTor( $value ) {
		self::$torEnabled = $value;
	}

	public function queueByDomain() {
		$this->queuedTesting = true;
	}

	protected function monotonicSeconds() {
		if ( $this->expire === 'immediate' ) {
			$this->now += 5;
		}
		return $this->now;
	}

	public function applyOutsideBatch( &$options ) {
		return $this->applyBatchTimeout( $options );
	}

	public function acceptTimeout( $limited ) {
		$handle = curl_init();
		$id = is_object( $handle ) ? spl_object_id( $handle ) : (int)$handle;
		return $this->requestCompleted( [ $id => CURLE_OPERATION_TIMEDOUT ], $handle, $limited );
	}

	protected function applyBatchTimeout( &$options ) {
		$limited = parent::applyBatchTimeout( $options );
		$this->observed = [ $options[CURLOPT_TIMEOUT_MS] ?? null, $limited ];
		return $limited;
	}

	protected function getCurlOptions( $url, $full = false, $tor = false, $httpVersion = CURL_HTTP_VERSION_NONE ) {
		$phase = $tor ? 'probe' : ( $full ? 'full' : 'header' );
		$this->started[$phase][] = $url;
		if ( $tor ) {
			$this->probes++;
		}
		if ( $this->expire === 'throw' ) {
			throw new RuntimeException( 'fixture' );
		}
		if ( $this->expire === $phase ) {
			$this->now += 5;
		}
		return [
			CURLOPT_URL => 'file://' . $this->fixture . ( $tor ? '.missing' : '' ),
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => $this->seconds
		];
	}

	protected function processCurlResults( $curlInfo, $full = false, $httpVersion = CURL_HTTP_VERSION_NONE ) {
		if ( $this->expire === 'processed' ) {
			$this->now += 5;
		}
		$key = $curlInfo['rawurl'];
		if ( $full ) {
			return array_key_exists( $key, $this->answers ) ? $this->answers[$key] : false;
		}
		return $this->fallback === true || in_array( $key, $this->fallback, true ) ? null : false;
	}
}
