<?php

// Standalone loopback fixture. HEAD forces the checker to perform a full request.
$server = stream_socket_server( 'tcp://127.0.0.1:0' );
if ( !$server ) {
	exit( 1 );
}
echo stream_socket_get_name( $server, false ) . "\n";
fflush( STDOUT );

/**
 * @param resource $socket
 * @param string $data
 */
function wfWriteSnapshotData( $socket, $data ) {
	while ( $data !== '' ) {
		$n = fwrite( $socket, $data );
		if ( !$n ) {
			throw new RuntimeException( 'Local HTTP client disconnected' );
		}
		$data = substr( $data, $n );
	}
}

$pair = [];
while ( true ) {
	$client = stream_socket_accept( $server, 60 );
	if ( !$client ) {
		break;
	}
	stream_set_timeout( $client, 10 );
	[ $method, $path ] = explode( ' ', fgets( $client ) );
	do {
		$line = fgets( $client );
	} while ( $line !== false && trim( $line ) !== '' );
	if ( $method === 'HEAD' ) {
		$code = $path === '/head' ? 200 : 405;
		wfWriteSnapshotData( $client, "HTTP/1.1 $code HEAD\r\nContent-Length: 0\r\nConnection: close\r\n\r\n" );
		fclose( $client );
		continue;
	}
	if ( $path === '/short-hop' ) {
		wfWriteSnapshotData( $client, "HTTP/1.1 302 Found\r\nLocation: /small\r\nContent-Length: 0\r\n\r\n" );
		fclose( $client );
		continue;
	}
	if ( $path === '/redirect' || $path === '/hop' ) {
		$next = $path === '/redirect' ? '/hop' : '/large';
		wfWriteSnapshotData( $client, "HTTP/1.1 302 Found\r\nLocation: $next\r\nContent-Length: 0\r\n\r\n" );
		fclose( $client );
		continue;
	}
	$limit = 8388608;
	$size = $limit + 32768;
	$code = 200;
	$extra = '';
	$body = null;
	if ( $path === '/stream' ) {
		$size = 64 * 1024 * 1024;
	} elseif ( $path === '/gzip' ) {
		$body = gzencode( str_repeat( 'x', $size ) );
		$size = strlen( $body );
		$extra = "Content-Encoding: gzip\r\n";
	} elseif ( $path === '/small' || $path === '/pair-small' ) {
		$size = 3;
	} elseif ( $path === '/headers' ) {
		$size = $limit;
	} elseif ( $path === '/missing' ) {
		$code = 404;
	} elseif ( $path === '/busy' ) {
		$code = 429;
	} elseif ( $path === '/chunked' || $path === '/chunked-small' ) {
		wfWriteSnapshotData( $client, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n" );
		$count = $path === '/chunked' ? 129 : 1;
		for ( $i = 0; $i < $count; $i++ ) {
			wfWriteSnapshotData( $client, "10000\r\n" . str_repeat( 'x', 65536 ) . "\r\n" );
		}
		wfWriteSnapshotData( $client, "3\r\nend\r\n0\r\n\r\n" );
		fclose( $client );
		continue;
	}
	$prefix = "HTTP/1.1 $code Test\r\nConnection: close\r\n" . $extra . 'Content-Length: ';
	if ( strpos( $path, '/exact' ) === 0 || $path === '/over' ) {
		// A seven-digit body length makes the header length predictable.
		$size = $limit - strlen( $prefix . "0000000\r\n\r\n" ) + (int)( $path === '/over' );
	}
	wfWriteSnapshotData( $client, $prefix . $size . "\r\n\r\n" );
	if ( strpos( $path, '/pair' ) === 0 ) {
		// Wait for both GETs, then alternate writes to exercise concurrent callbacks.
		$pair[] = [ $client, $size ];
		if ( count( $pair ) === 2 ) {
			for ( $offset = 0; $offset < max( $pair[0][1], $pair[1][1] ); $offset += 32768 ) {
				foreach ( $pair as [ $peer, $length ] ) {
					if ( $offset < $length ) {
						wfWriteSnapshotData( $peer, str_repeat( 'x', min( 32768, $length - $offset ) ) );
					}
				}
			}
			foreach ( $pair as [ $peer ] ) {
				fclose( $peer );
			}
			$pair = [];
		}
		continue;
	}
	if ( $body !== null ) {
		wfWriteSnapshotData( $client, $body );
	} else {
		for ( $left = $size; $left > 0; $left -= 65536 ) {
			wfWriteSnapshotData( $client, str_repeat( 'x', min( 65536, $left ) ) );
		}
	}
	fclose( $client );
}
