<?php
require_once __DIR__ . '/BotContractChecker.php';

use PHPUnit\Framework\Attributes\CoversClass;
use Wikimedia\DeadlinkChecker\CheckIfDead;

#[CoversClass( CheckIfDead::class )]
class BotContractTest extends PHPUnit\Framework\TestCase {
	public function testUnsupportedAndMalformedInputs() {
		$previous = BotContractChecker::isTorEnabled();
		BotContractChecker::setTor( false );
		try {
			$checker = new BotContractChecker( 2, 3, false, false );
			$hidden = 'http://site.onion/page';
			$this->assertSame( [ '' => true, $hidden => null ],
				$checker->areLinksDead( [ 8 => '', 12 => $hidden ] ) );
			$this->assertSame( [ '' => 'MALFORMED URL' ], $checker->getErrors() );
			$this->assertSame( [ '' => null ], $checker->getRequestDetails() );
			$this->assertSame( [ '' => true ], $checker->areLinksDead( [ null ] ) );
			$this->assertTrue( $checker->isLinkDead( null ) );
			$null = "http://127.0.0.1/#\0";
			$this->assertSame( [ $null => true ], $checker->areLinksDead( [ $null ] ) );
			$this->assertSame( [ $null => 'MALFORMED URL' ], $checker->getErrors() );
			$this->assertSame( [ $null => null ], $checker->getRequestDetails() );
			$this->assertSame( [], $checker->areLinksDead( [] ) );
			$this->assertSame( [], $checker->getErrors() );
			$this->assertSame( [], $checker->getRequestDetails() );
		} finally {
			BotContractChecker::setTor( $previous );
		}
	}

	public function testBotBatch() {
		if ( !function_exists( 'proc_open' ) ) {
			$this->markTestSkipped( 'Loopback HTTP fixture requires proc_open' );
		}
		// Only the PHP executable and the fixed local fixture path enter this command.
		// phpcs:disable MediaWiki.Usage.ForbiddenFunctions
		$command = escapeshellarg( PHP_BINARY ) . ' -n ' .
			escapeshellarg( __DIR__ . '/bot-response.php' ) . ' --fixture';
		if ( DIRECTORY_SEPARATOR === '/' ) {
			$command = 'exec ' . $command;
		}
		$server = proc_open( $command, [ 1 => [ 'pipe', 'w' ] ], $pipes );
		// phpcs:enable MediaWiki.Usage.ForbiddenFunctions
		$this->assertIsResource( $server );
		$previous = BotContractChecker::isTorEnabled();
		try {
			stream_set_timeout( $pipes[1], 5 );
			$line = fgets( $pipes[1] );
			$this->assertSame( 1, preg_match( '~127\.0\.0\.1:([0-9]+)~', $line, $matches ), (string)$line );
			$base = 'http://127.0.0.1:' . $matches[1];
			BotContractChecker::setTor( false );
			$checker = new BotContractChecker( 3, 5, 'Bot fixture', false );
			$expected = [ 200 => false, 405 => false, 404 => true, 410 => true, 406 => null, 429 => null, 503 => true ];
			$urls = [];
			foreach ( $expected as $code => $state ) {
				$urls[$code] = "$base/article name/$code";
			}
			$results = $checker->areLinksDead( $urls );
			$details = $checker->getRequestDetails();
			$errors = $checker->getErrors();
			$snapshots = $checker->getRequestSnapshots();
			$this->assertCount( count( $urls ), $results );
			foreach ( $urls as $code => $url ) {
				$this->assertArrayHasKey( $url, $results );
				$this->assertSame( $expected[$code], $results[$url] );
				$status = $code === 405 ? 200 : $code;
				$this->assertSame( $status, $details[$url]['http_code'] );
				$this->assertGreaterThanOrEqual( 0, $details[$url]['total_time'] );
				if ( $code !== 200 ) {
					$this->assertStringContainsString( "fixture response $status", $snapshots[$url] );
				}
				if ( $status === 200 ) {
					$this->assertArrayNotHasKey( $url, $errors );
				} else {
					$this->assertSame( "RESPONSE CODE: $code", $errors[$url] );
				}
			}
			$this->assertFalse( $checker->isLinkDead( $urls[200] ) );
			$this->assertSame( [], $checker->getErrors() );
			$this->assertSame( [ $urls[200] ], array_keys( $checker->getRequestDetails() ) );

			// Set IABOT_ROOT to run the actual bot scheduler against this checkout.
			if ( getenv( 'IABOT_ROOT' ) ) {
				require_once getenv( 'IABOT_ROOT' ) . '/app/src/Core/parse.php';
				require_once __DIR__ . '/BotContractParser.php';
				$checker->batchesSeen = [];
				$parser = new BotContractParser( $checker );
				$batch = [ 17 => $urls[404], 21 => $urls[200], 35 => $urls[429] ];
				[ $states, $messages, $info ] = $parser->checkBatch( $batch );
				$this->assertSame( [ 21, 35, 17 ], array_map( 'key', $checker->batchesSeen ) );
				$this->assertSame( [ $urls[200] => false, $urls[429] => null, $urls[404] => true ], $states );
				$this->assertSame( 'RESPONSE CODE: 429', $messages[$urls[429]] );
				$this->assertSame( 'RESPONSE CODE: 404', $messages[$urls[404]] );
				$this->assertSame( [ 200, 429, 404 ], array_column( $info, 'http_code' ) );
			}
		} finally {
			BotContractChecker::setTor( $previous );
			proc_terminate( $server );
			fclose( $pipes[1] );
			proc_close( $server );
		}
	}
}
