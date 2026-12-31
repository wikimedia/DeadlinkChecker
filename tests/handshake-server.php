<?php
// Loopback server that refuses every TLS handshake, and answers plain HTTP requests with the status in their path.
// GET /contacts lists all contacts so far: the client's port, and then its HTTP request or the numbers of the key
// exchange methods it offered.
if ( PHP_SAPI !== 'cli' || ( $argv[1] ?? '' ) !== '--fixture' ) {
	return;
}

// Reads the key exchange methods from the first message of a TLS client
$readOfferedMethods = static function ( $hello ) {
	// Skip the headers, version and random value, and then three lists: session ID, ciphers and compression methods
	$position = 43;
	$position += 1 + ord( $hello[$position] );
	$position += 2 + unpack( 'n', $hello, $position )[1];
	$position += 1 + ord( $hello[$position] );
	// The rest are extensions.  Number 10 has the list we are looking for.
	$position += 2;
	while ( $position < strlen( $hello ) ) {
		[ 'type' => $type, 'size' => $size ] = unpack( 'ntype/nsize', $hello, $position );
		if ( $type === 10 ) {
			return array_values( unpack( 'n*', substr( $hello, $position + 6, $size - 2 ) ) );
		}
		$position += 4 + $size;
	}
	return [];
};

$listener = stream_socket_server( 'tcp://127.0.0.1:0' );
if ( !$listener ) {
	exit( 1 );
}
echo stream_socket_get_name( $listener, false ) . "\n";
fflush( STDOUT );
$contacts = [];
while ( true ) {
	$client = stream_socket_accept( $listener, 10, $peer );
	if ( !$client ) {
		break;
	}
	stream_set_timeout( $client, 3 );
	$port = (int)substr( strrchr( $peer, ':' ), 1 );
	$start = (string)fread( $client, 5 );
	if ( $start === '' ) {
		$contacts[] = [ $port, [] ];
	} elseif ( $start[0] === "\x16" ) {
		$hello = $start . stream_get_contents( $client, unpack( 'n', $start, 3 )[1] );
		$methods = $readOfferedMethods( $hello );
		$contacts[] = [ $port, $methods ];
		// The checker doesn't trust a failure within the first millisecond.  Take half a second for the unusual offer with
		// MLKEM768, so that the two requests can be told apart.
		usleep( in_array( 0x0201, $methods ) ? 500000 : 5000 );
		// Fatal alert 40: handshake failure
		fwrite( $client, "\x15\x03\x03\x00\x02\x02\x28" );
	} else {
		[ $method, $path ] = explode( ' ', $start . fgets( $client ) );
		do {
			$line = fgets( $client );
		} while ( $line !== false && trim( $line ) !== '' );
		if ( $path === '/contacts' ) {
			fwrite( $client, "HTTP/1.0 200 OK\r\n\r\n" . json_encode( $contacts ) );
		} else {
			$contacts[] = [ $port, "$method $path" ];
			if ( in_array( $path, [ '/unreadable', '/moved' ] ) ) {
				// Refuse HEAD, so that the page is requested
				$answer = $method === 'HEAD' ? "405 Fixture" : ( $path === '/moved' ?
					"302 Fixture\r\nLocation: https://" . stream_socket_get_name( $listener, false ) . '/page' :
					"200 Fixture\r\nContent-Encoding: gzip" );
			} else {
				$answer = substr( $path, 1 ) . ' Fixture';
			}
			$body = $method === 'HEAD' ? '' : 'fixture response';
			fwrite( $client, "HTTP/1.1 $answer\r\nConnection: close\r\n\r\n$body" );
		}
	}
	fclose( $client );
}
