<?php

require_once __DIR__ . '/../src/CheckIfDead.php';

use Wikimedia\DeadlinkChecker\CheckIfDead;

$checker = new CheckIfDead();
foreach ( [
	'https://example.org/café/menu%2Ftoday' => 'https://example.org/caf%C3%A9/menu%2Ftoday',
	'https://example.org/catalog?q=café;item=A%2520B' => 'https://example.org/catalog?q=caf%C3%A9;item=A%2520B',
	'https://example.org/100%' => 'https://example.org/100%25',
	'https://example.org/?q=first+last&label=first%20last' => 'https://example.org/?q=first+last&label=first%20last',
] as $given => $expected ) {
	foreach ( [ false, true ] as $preserve ) {
		if ( $checker->sanitizeURL( $given, false, $preserve ) !== $expected ||
			$checker->sanitizeURL( $expected, false, $preserve ) !== $expected ) {
			throw new RuntimeException( 'URL encoding must preserve separators and be idempotent' );
		}
	}
}
