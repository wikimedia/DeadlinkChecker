<?php
// Serve one loopback connection per request, closing each after its response.
if ( PHP_SAPI !== 'cli' || ( $argv[1] ?? '' ) !== '--fixture' ) {
	return;
}
$listener = stream_socket_server( 'tcp://127.0.0.1:0' );
if ( !$listener ) {
	exit( 1 );
}
echo stream_socket_get_name( $listener, false ) . "\n";
fflush( STDOUT );
while ( true ) {
	$client = stream_socket_accept( $listener, 10 );
	if ( !$client ) {
		break;
	}
	stream_set_timeout( $client, 3 );
	$request = fgets( $client );
	do {
		$line = fgets( $client );
	} while ( $line !== false && trim( $line ) !== '' );
	if ( preg_match( '~^(HEAD|GET) /article%20name/([0-9]{3}) HTTP/~', $request, $match ) ) {
		$code = (int)$match[2];
		if ( $code === 405 && $match[1] === 'GET' ) {
			$code = 200;
		}
		$body = $match[1] === 'GET' ? "fixture response $code" : '';
		fwrite( $client, "HTTP/1.1 $code Fixture\r\nConnection: close\r\n\r\n$body" );
	}
	fclose( $client );
}
