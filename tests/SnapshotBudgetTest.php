<?php

require_once __DIR__ . '/../src/CheckIfDead.php';

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Wikimedia\DeadlinkChecker\CheckIfDead;

require_once __DIR__ . '/SnapshotBudgetChecker.php';

#[CoversClass( CheckIfDead::class )]
class SnapshotBudgetTest extends \PHPUnit\Framework\TestCase {
	/** @var SnapshotBudgetChecker */
	private $checker;
	/** @var string */
	private $fixture;
	/** @var bool */
	private $previousTor;
	private const A = 'https://a.example/';
	private const B = 'https://b.example/';

	protected function setUp(): void {
		$this->previousTor = CheckIfDead::isTorEnabled();
		SnapshotBudgetChecker::setTor( false );
		$this->fixture = tempnam( sys_get_temp_dir(), 'snapshot-' );
		$this->checker = new SnapshotBudgetChecker();
		$this->checker->fixture = $this->fixture;
	}

	protected function tearDown(): void {
		SnapshotBudgetChecker::setTor( $this->previousTor );
		unlink( $this->fixture );
	}

	public function testChunkBoundaries() {
		$a = $b = '';
		$this->assertTrue( $this->checker->append( $a, 'one' ) );
		$this->assertTrue( $this->checker->append( $a, '23' ) );
		$this->assertFalse( $this->checker->append( $a, '4' ) );
		$this->assertSame( 'one23', $a );
		$this->assertTrue( $this->checker->append( $b, 'two' ) );
		$this->assertFalse( $this->checker->append( $b, '4' ) );
		$this->assertSame( 'two', $b );
	}

	public function testDiscardedBytesStillCount() {
		$body = '';
		$this->assertTrue( $this->checker->append( $body, '1234' ) );
		$this->assertFalse( $this->checker->append( $body, '56' ) );
		$body = '';
		$this->assertFalse( $this->checker->append( $body, '12345' ) );
		$this->assertTrue( $this->checker->append( $body, '1234' ) );
	}

	#[DataProvider( 'provideBodies' )]
	public function testTransfer( $body, $snapshot ) {
		file_put_contents( $this->fixture, $body );
		$this->assertFalse( $this->checker->isLinkDead( self::A ) );
		$this->assertSame( [ self::A => $snapshot ], $this->checker->getRequestSnapshots() );
		$this->assertSame( [], $this->checker->getErrors() );
		$this->assertSame( 0, $this->checker->transferError );
	}

	public static function provideBodies() {
		foreach ( [ '', '0', 'abcd', 'small', "a\0bcd", 'ééa' ] as $body ) {
			yield [ $body, $body ];
		}
		foreach ( [ 'sample', "a\0bcde", 'ééé', str_repeat( 'x', 131073 ) ] as $body ) {
			yield [ $body, '' ];
		}
	}

	public function testEmptyAndDiscardedSnapshotsHaveDistinctMetadata() {
		file_put_contents( $this->fixture, '' );
		$this->assertFalse( $this->checker->transfer( self::A ) );
		file_put_contents( $this->fixture, 'sample' );
		$this->assertFalse( $this->checker->transfer( self::B ) );
		$this->assertSame( [ self::A => '', self::B => '' ], $this->checker->getRequestSnapshots() );
		$this->assertSame( [ self::B ], $this->checker->getDiscardedSnapshots() );
		file_put_contents( $this->fixture, 'ok' );
		$this->assertFalse( $this->checker->transfer( self::B ) );
		$this->assertSame( [], $this->checker->getDiscardedSnapshots() );
	}

	public function testDiscardIsPermanentAcrossChunks() {
		$body = str_repeat( 'x', 262144 ) . 'end';
		file_put_contents( $this->fixture, $body );
		$this->assertFalse( $this->checker->transfer( self::A ) );
		$this->assertSame( 1, $this->checker->attempts );
		$this->assertSame( '', $this->checker->getRequestSnapshots()[self::A] );
		$this->assertSame( 0, $this->checker->transferError );
		$this->assertSame( strlen( $body ), (int)$this->checker->downloaded() );
	}

	#[DataProvider( 'provideResults' )]
	public function testClassification( $body, $code, $error, $expected, $message, $prefill ) {
		if ( $prefill ) {
			file_put_contents( $this->fixture, '12345' );
			$this->assertFalse( $this->checker->transfer( self::B ) );
		}
		file_put_contents( $this->fixture, $body );
		$this->checker->status = $code;
		$this->checker->error = $error;
		$this->assertSame( $expected, $this->checker->transfer( self::A ) );
		$this->assertSame( 0, $this->checker->transferError );
		$this->assertSame( $message === null ? [] : [ self::A => $message ], $this->checker->getErrors() );
		$this->assertSame( $prefill || strlen( $body ) > 5 ? '' : $body,
			$this->checker->getRequestSnapshots()[self::A] );
		if ( $prefill ) {
			$this->assertSame( '12345', $this->checker->getRequestSnapshots()[self::B] );
		}
	}

	public static function provideResults() {
		foreach ( [ 'retained' => 'small', 'individual' => 'sample', 'batch' => 'four' ] as $case => $body ) {
			$codes = [ 200 => false, 404 => true, 410 => true, 500 => true, 406 => null, 429 => null ];
			foreach ( $codes as $code => $result ) {
				yield "$case HTTP $code" => [
					$body, $code, 0, $result, $code === 200 ? null : "RESPONSE CODE: $code", $case === 'batch'
				];
			}
			foreach ( [ 28, 52, 61 ] as $error ) {
				yield "$case curl $error" => [
					$body, 200, $error, true, "Curl Error $error: fixture", $case === 'batch'
				];
			}
		}
	}

	#[DataProvider( 'provideBatchSequences' )]
	public function testBatchSequence( $sizes, $expected ) {
		$snapshots = [];
		foreach ( $sizes as $index => $size ) {
			$url = self::A . $index;
			$body = str_repeat( (string)$index, $size );
			file_put_contents( $this->fixture, $body );
			$this->assertFalse( $this->checker->transfer( $url ) );
			$this->assertSame( 0, $this->checker->transferError );
			$snapshots[$url] = $expected[$index] ? $body : '';
			$this->assertSame( $snapshots, $this->checker->getRequestSnapshots() );
			$this->assertSame( [], $this->checker->getErrors() );
		}
	}

	public static function provideBatchSequences() {
		return [
			'exact fill' => [ [ 5, 3, 1 ], [ true, true, false ] ],
			'remaining byte' => [ [ 4, 3, 2, 1 ], [ true, true, false, true ] ],
			'failed reservation' => [ [ 5, 4, 3 ], [ true, false, true ] ],
			'repeated overflow' => [ [ 4, 4, 5, 1, 2 ], [ true, true, false, false, false ] ],
			'individual then batch' => [ [ 6, 5, 3, 1 ], [ false, true, true, false ] ],
			'both limits' => [ [ 3, 6, 5 ], [ true, false, true ] ],
		];
	}

	public function testConcurrentTransfersAndFreshBatch() {
		file_put_contents( $this->fixture, '1234' );
		$this->assertSame( [ self::A => false, self::B => false ],
			$this->checker->areLinksDead( [ self::A, self::B ] ) );
		file_put_contents( $this->fixture, '12345' );
		$result = $this->checker->areLinksDead( [ self::A, self::B ] );
		$this->assertSame( [ self::A => false, self::B => false ], $result );
		$snapshots = array_values( $this->checker->getRequestSnapshots() );
		sort( $snapshots );
		$this->assertSame( [ '', '12345' ], $snapshots );
		$this->assertSame( [], $this->checker->getErrors() );
		$this->assertFalse( $this->checker->isLinkDead( self::B ) );
		$this->assertSame( [ self::B => '12345' ], $this->checker->getRequestSnapshots() );
		$this->assertSame( [], $this->checker->getErrors() );
	}

	public function testSmallTransferAfterOversize() {
		file_put_contents( $this->fixture, 'sample' );
		$this->assertFalse( $this->checker->transfer( self::A ) );
		file_put_contents( $this->fixture, 'ok' );
		$this->assertFalse( $this->checker->transfer( self::B ) );
		$this->assertSame( 'ok', $this->checker->getRequestSnapshots()[self::B] );
	}

	#[DataProvider( 'provideEmptyBatches' )]
	public function testBatchWithoutTransfersClearsSnapshots( $urls, $expected ) {
		file_put_contents( $this->fixture, 'sample' );
		$this->assertFalse( $this->checker->isLinkDead( self::A ) );
		$this->assertSame( [ self::A ], $this->checker->getDiscardedSnapshots() );
		$this->assertSame( $expected, $this->checker->areLinksDead( $urls ) );
		$this->assertSame( [], $this->checker->getRequestSnapshots() );
		$this->assertSame( [], $this->checker->getDiscardedSnapshots() );
	}

	public static function provideEmptyBatches() {
		return [
			'empty' => [ [], [] ],
			'malformed' => [ [ 'http://' ], [ 'http://' => true ] ],
		];
	}

	public function testPreviouslyReturnedSnapshotsRemainValid() {
		file_put_contents( $this->fixture, 'first' );
		$this->assertFalse( $this->checker->isLinkDead( self::A ) );
		$saved = $this->checker->getRequestSnapshots();
		file_put_contents( $this->fixture, 'second' );
		$this->assertFalse( $this->checker->isLinkDead( self::A ) );
		$this->assertSame( [ self::A => '' ], $this->checker->getRequestSnapshots() );
		$this->assertSame( [ self::A => 'first' ], $saved );
	}

	public function testQueuedAliasesBeforeCanonicalUrl() {
		$urls = [ 'HTTPS://a.example/', 'Https://a.example/', self::A ];
		file_put_contents( $this->fixture, 'sample' );
		$this->assertSame( array_fill_keys( $urls, false ), $this->checker->areLinksDead( $urls ) );
		$this->assertSame( array_fill_keys( $urls, '' ), $this->checker->getRequestSnapshots() );
		$this->assertEqualsCanonicalizing( $urls, $this->checker->getDiscardedSnapshots() );
	}

	/** Characterize the existing key loss until URL remapping is fixed separately. */
	public function testUnqueuedCanonicalKeyCollision() {
		$checker = new SnapshotBudgetChecker( 10, 15, false, false );
		$checker->fixture = $this->fixture;
		file_put_contents( $this->fixture, 'sample' );
		$alias = 'HTTPS://a.example/';
		$this->assertSame( [ $alias => false ], $checker->areLinksDead( [ self::A, $alias ] ) );
		$this->assertSame( [ $alias => '' ], $checker->getRequestSnapshots() );
		$this->assertSame( [ $alias ], $checker->getDiscardedSnapshots() );
	}
}
