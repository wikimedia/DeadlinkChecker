<?php

// Run outside PHPUnit so its own memory usage cannot affect the 32 MiB limit.
require_once __DIR__ . '/../SnapshotBudgetChecker.php';
require_once __DIR__ . '/../SnapshotHttpChecker.php';

SnapshotBudgetChecker::setTor( false );
$checker = new SnapshotHttpChecker( 10, 30, false, false );
$url = $argv[1] . '/stream';
$dead = $checker->isLinkDead( $url );
echo json_encode( [
	$dead,
	(int)$checker->getRequestDetails()[$url]['size_download'],
	$checker->getRequestSnapshots(),
	$checker->getDiscardedSnapshots()
] );
