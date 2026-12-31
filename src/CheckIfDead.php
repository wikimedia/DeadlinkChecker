<?php
/**
 * Copyright (c) 2016, Niharika Kohli
 *
 * @license https://www.gnu.org/licenses/gpl.txt
 */

namespace Wikimedia\DeadlinkChecker;

define( 'CHECKIFDEADVERSION', '1.8.3.10' );

class CheckIfDead {

	/**
	 * Curl timeout for header-only page requests (CURLOPT_NOBODY), in seconds
	 */
	protected $curlTimeoutNoBody;

	/**
	 * Curl timeout for full page requests, in seconds
	 */
	protected $curlTimeoutFull;

	/**
	 * Curl queue for delaying requests going to the same domain.
	 */
	protected $curlQueue;

	private $batchTimeout;
	private $batchDeadline;

	/**
	 * UserAgent for the device/browser we are pretending to be
	 */
	// @codingStandardsIgnoreStart Line exceeds 100 characters
	protected $userAgent = "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/105.0.0.0 Safari/537.36";

	// @codingStandardsIgnoreEnd

	/**
	 * User defined UserAgent
	 */
	protected $customUserAgent = false;

	/**
	 * UserAgent for the media player we are pretending to be
	 */
	protected $mediaAgent = "Windows-Media-Player/12.0.15063.608";

	/**
	 *  HTTP/RTSP/MMS codes that do not indicate a dead link
	 */
	protected $goodHttpCodes = [
		100, 101, 102, 103,
		200, 201, 202, 203, 204, 205, 206, 207, 208, 226,
		250, 300, 301, 302, 303, 304, 305, 306, 307, 308,
	];

	/**
	 * FTP codes that do not indicate a dead link
	 */
	protected $goodFtpCodes = [
		100, 110, 120, 125, 150,
		200, 202, 211, 212, 213, 214, 215, 220, 221, 225,
		226, 227, 228, 229, 230, 231, 232, 234, 250, 257,
		300, 331, 332, 350, 600, 631, 633,
	];

	/**
	 * HTTP error codes that say nothing about whether the page exists.
	 * 406 (Not Acceptable) is what more and more sites send to turn away automated clients,
	 * and 429 (Too Many Requests) means the site is rate limiting us.
	 * Links answering with these come back uncertain (null) instead of dead.
	 *
	 * @var int[]
	 */
	protected $inconclusiveHttpCodes = [
		406, 429,
	];

	/**
	 * Curl error codes that are problematic and the link should be considered
	 * dead
	 */
	protected $curlErrorCodes = [
		3, 5, 6, 7, 8, 10, 11, 12, 13, 19, 28, 31, 47,
		51, 52, 60, 61, 64, 68, 74, 83, 85, 86, 87,
	];

	/**
	 * Collection of errors encountered that resulted in the URL coming back
	 * dead, indexed by URL
	 */
	protected $errors = [];

	/**
	 * Contains query details of URLs being tested
	 */
	protected $details = [];

	/**
	 * Contains query details of URLs being tested
	 */
	protected $snapshots = [];

	/**
	 * Whether or not to turn queuing on or off
	 */
	protected $queuedTesting = true;

	/**
	 * Whether or not to generate verbose output
	 */
	protected $verbose = false;

	/**
	 * The host to connect to when attempting a TOR connection
	 */
	protected static $socks5Host = "127.0.0.1";

	/**
	 * The port to connect to when attempting a TOR connection
	 */
	protected static $socks5Port = 9050;

	/**
	 * This is a flag that indicates whether the OS environment is configured to use TOR
	 */
	protected static $torEnabled = null;

	/**
	 * Set up the class instance
	 *
	 * @param int $curlTimeoutNoBody Curl timeout for header-only page requests, in seconds
	 * @param int $curlTimeoutFull Curl timeout for full page requests, in seconds
	 * @param string $userAgent A custom user agent to pass in web requests
	 * @param bool $sequentialTests Delay queries on URLs sharing the same domain to avoid blacklisting
	 * @param bool $verbose Generate verbose output
	 * @param string $socks5Host Tor proxy hostname
	 * @param int|false $socks5Port Tor proxy port or false for the platform default
	 * @param int $batchTimeout Total budget in seconds, minimum one second
	 */
	public function __construct(
		$curlTimeoutNoBody = 30,
		$curlTimeoutFull = 60,
		$userAgent = false,
		$sequentialTests = true,
		$verbose = false,
		$socks5Host = '127.0.0.1',
		$socks5Port = false,
		$batchTimeout = 300
	) {
		$this->curlTimeoutNoBody = (int)$curlTimeoutNoBody;
		$this->curlTimeoutFull = (int)$curlTimeoutFull;
		$this->customUserAgent = $userAgent;
		$this->queuedTesting = (bool)$sequentialTests;
		$this->verbose = (bool)$verbose;
		$this->batchTimeout = max( 1, (int)$batchTimeout );

		self::$socks5Host = $socks5Host;
		if ( $socks5Port === false ) {
			// If we are using TOR defaults, check OS to determine which defaults to use.
			if ( substr( php_uname(), 0, 7 ) == "Windows" ) {
				self::$socks5Port = 9150;
			} else {
				self::$socks5Port = 9050;
			}
		} else {
			self::$socks5Port = $socks5Port;
		}
	}

	/**
	 * Check if a single URL is dead by performing a curl request
	 *
	 * @param string $url URL to check
	 * @return bool|null Returns null if curl is unable to initialize.
	 *     Otherwise returns true (dead), false (alive), or null (inconclusive).
	 */
	public function isLinkDead( $url ) {
		$deadVal = $this->areLinksDead( [ $url ] );
		$deadVal = $deadVal[$url];

		return $deadVal;
	}

	/**
	 * Check an array of links
	 *
	 * @param array $urls Array of URLs we are checking
	 * @return array|null Returns null if curl is unable to initialize.
	 *     Otherwise returns an array in which each key is a URL and each value is
	 *     true (dead), false (alive), or null (inconclusive).
	 */
	public function areLinksDead( $urls ) {
		$this->batchDeadline = $this->monotonicSeconds() + $this->batchTimeout;
		try {
			return $this->checkLinks( $urls );
		} finally {
			$this->batchDeadline = null;
		}
	}

	private function checkLinks( $urls ) {
		$this->errors = $this->details = $this->snapshots = [];
		if ( !$urls || $this->remainingBatchMilliseconds() === 0 ) {
			return array_fill_keys( $urls, null );
		}
		// Run TOR check if not yet initialized
		if ( is_null( self::$torEnabled ) ) {
			// Check to see if we have an environment that supports TOR
			if ( $this->verbose ) {
				echo "Testing for TOR readiness...";
			}
			$testURL = "https://check.torproject.org";
			// Prepare test
			$ch = curl_init();
			// Get appropriate curl options
			$options = $this->getCurlOptions(
				$this->sanitizeURL( $testURL ),
				true,
				true
			);
			// Force Tor settings onto the options
			$options[CURLOPT_PROXY] = self::$socks5Host . ":" . self::$socks5Port;
			$options[CURLOPT_PROXYTYPE] = CURLPROXY_SOCKS5_HOSTNAME;
			$options[CURLOPT_HTTPPROXYTUNNEL] = true;
			$limited = $this->applyBatchTimeout( $options );
			curl_setopt_array(
				$ch,
				$options
			);
			$data = curl_exec( $ch );
			if ( $data === false && ( $this->remainingBatchMilliseconds() === 0 ||
				( $limited && curl_errno( $ch ) === CURLE_OPERATION_TIMEDOUT )
			) ) {
				curl_close( $ch );
				// A later batch must be able to retry the readiness probe.
				return array_fill_keys( $urls, null );
			}
			if ( strpos( $data, "This browser is configured to use Tor." ) !== false ) {
				self::$torEnabled = true;
			} else {
				self::$torEnabled = false;
			}
			curl_close( $ch );
			if ( $this->verbose ) {
				if ( self::$torEnabled ) {
					echo "Ready\n";
					echo "TOR requests can be made in this environment\n";
				} else {
					echo "Not ready\n";
					echo "TOR requests will be ignored\n";
				}
			}
		}

		// Create multiple curl handle
		$this->errors = [];
		$this->details = [];
		$multicurl_resource = curl_multi_init();
		if ( $multicurl_resource === false ) {
			return null;
		}
		$deadLinks = array_fill_keys( $urls, null );
		$this->queueRequests( $urls );
		if ( $this->verbose === true ) {
			if ( count( $this->curlQueue ) > 1 ) {
				echo "Delaying one or more links!\n";
			}
		}
		foreach ( $this->curlQueue as $batchIndex => $urls ) {
			if ( $this->remainingBatchMilliseconds() === 0 ) break;
			$curl_instances = [];
			// Array of URLs we want to send in for a full check
			$fullCheckURLs = [];
			$limited = [];
			// Set HTTP version for full check URLs
			$httpVersions = [];
			foreach ( $urls as $id => $url ) {
				if ( $this->remainingBatchMilliseconds() === 0 ) break;
				$requestType = $this->getRequestType( $this->sanitizeURL( $url ) );
				if ( !in_array( $requestType, [ "UNSUPPORTED", "BAD URL" ] ) ) {
					$curl_instances[$id] = curl_init();
					if ( $curl_instances[$id] === false ) {
						return null;
					}
					// Get appropriate curl options
					$options = $this->getCurlOptions( $this->sanitizeURL( $url ), false, $this->isOnion( $url ) );
					$limited[$id] = $this->applyBatchTimeout( $options );
					curl_setopt_array( $curl_instances[$id], $options );
					// Add the instance handle
					curl_multi_add_handle( $multicurl_resource, $curl_instances[$id] );
				} elseif ( $this->verbose === true ) {
					if ( $requestType == "UNSUPPORTED" ) echo "$url is not supported!\n";
					else echo "$url is malformed!\n";
				}
				if ( $requestType == "BAD URL" ) {
					$deadLinks[$url] = true;
					$this->errors[$url] = "MALFORMED URL";
					$this->details[$url] = null;
				}
			}
			$completed = $this->runMultiRequests( $multicurl_resource );
			// Let's process our curl results and extract the useful information
			foreach ( $urls as $id => $url ) {
				if ( isset( $curl_instances[$id] ) &&
				     $this->requestCompleted( $completed, $curl_instances[$id], $limited[$id] ) ) {
					$this->details[$url] = $headers = curl_getinfo( $curl_instances[$id] );
					$error = curl_errno( $curl_instances[$id] );
					$errormsg = curl_error( $curl_instances[$id] );
					$curlInfo = [
						'http_code' => $headers['http_code'],
						'effective_url' => $headers['url'],
						'curl_error' => $error,
						'curl_error_msg' => $errormsg,
						'url' => $this->sanitizeURL( $url ),
						'rawurl' => $url,
						'http_version' => curl_getinfo( $curl_instances[$id], CURLINFO_HTTP_VERSION )
					];
					if ( isset( $headers['total_time_us'] ) ) {
						$curlInfo['exec_time'] = $headers['total_time_us'];
					} elseif ( isset( $headers['total_time'] ) ) {
						$curlInfo['exec_time'] = $headers['total_time'] * 1000000;
					} else {
						$curlInfo['exec_time'] = 1000000;
					}
					// Remove each of the individual handles
					curl_multi_remove_handle( $multicurl_resource, $curl_instances[$id] );
					$curl_instances[$id] = null;
					// Deduce whether the site is dead or alive
					$deadLinks[$url] = $this->processCurlResults( $curlInfo );
					if ( $this->verbose === true ) {
						if ( $deadLinks[$url] === true ) {
							echo "$url is DEAD!\n";
						}
						if ( $deadLinks[$url] === false ) {
							echo "$url is ALIVE!\n";
						}
					}
					// If we got back a null, we should do a full page request
					if ( is_null( $deadLinks[$url] ) ) {
						// Keep the original key. performFullRequest sanitizes the wire URL.
						$fullCheckURLs[] = $url;
						$httpVersions[] = $curlInfo['http_version'];
					}
				} else {
					if ( isset( $curl_instances[$id] ) ) {
						curl_multi_remove_handle( $multicurl_resource, $curl_instances[$id] );
						$this->errors[$url] = 'Link check did not complete within the batch';
					}
					if ( $this->verbose === true ) {
						echo "Something went wrong with $url!\n";
					}
				}
			}
			// Do full page requests for URLs that returned null
			if ( $fullCheckURLs && $this->remainingBatchMilliseconds() > 0 ) {
				if ( $this->verbose === true ) {
					echo "Running a full check on:\n";
					foreach ( $fullCheckURLs as $url ) {
						echo "\t$url\n";
					}
				}
				$results = $this->performFullRequest( $fullCheckURLs, $httpVersions );
				if ( $results === false ) break;
				if ( $this->verbose === true ) {
					foreach ( $results as $url => $result ) {
						if ( $result === true ) {
							echo "$url is DEAD!\n";
						}
						if ( $result === false ) {
							echo "$url is ALIVE!\n";
						}
					}
				}
				// Merge back results from full requests into our deadlinks array
				$deadLinks = array_replace( $deadLinks, $results );
			}
			if ( isset( $this->curlQueue[$batchIndex + 1] ) ) {
				if ( $this->remainingBatchMilliseconds() <= 1000 ) break;
				sleep( 1 );
			}
		}
		// Close resource
		curl_multi_close( $multicurl_resource );

		return $deadLinks;
	}

	/**
	 * Perform a complete text request, not just for headers
	 *
	 * @param array $urls URLs we are checking
	 * @return array with params 'error':curl error number and
	 *   'result':true(dead)/false(alive) for each element
	 */
	protected function performFullRequest( $urls, $httpVersions ) {
		// Create multiple curl handle
		$multicurl_resource = curl_multi_init();
		if ( $multicurl_resource === false ) {
			return false;
		}
		$limited = [];
		$curl_instances = [];
		$deadlinks = [];
		foreach ( $urls as $id => $url ) {
			if ( $this->remainingBatchMilliseconds() === 0 ) {
				$deadlinks[$url] = null;
				$this->errors[$url] = 'Link check did not complete within the batch';
				unset( $urls[$id] );
				continue;
			}
			$curl_instances[$id] = curl_init();
			if ( $curl_instances[$id] === false ) {
				return false;
			}
			// Get appropriate curl options
			$options = $this->getCurlOptions(
				$this->sanitizeURL( $url, false, true ),
				true,
				$this->isOnion( $url ), $httpVersions[$id]
			);
			$limited[$id] = $this->applyBatchTimeout( $options );
			curl_setopt_array(
				$curl_instances[$id],
				$options
			);
			// Add the instance handle
			curl_multi_add_handle( $multicurl_resource, $curl_instances[$id] );
		}
		$completed = $this->runMultiRequests( $multicurl_resource );
		foreach ( $urls as $id => $url ) {
			if ( !$this->requestCompleted( $completed, $curl_instances[$id], $limited[$id] ) ) {
				curl_multi_remove_handle( $multicurl_resource, $curl_instances[$id] );
				unset( $urls[$id] );
				$deadlinks[$url] = null;
				$this->errors[$url] = 'Link check did not complete within the batch';
			}
		}
		// Let's process our curl results and extract the useful information
		foreach ( $urls as $id => $url ) {
			$this->details[$url] = $headers = curl_getinfo( $curl_instances[$id] );
			$this->snapshots[$url] = curl_multi_getcontent( $curl_instances[$id] );
			$error = curl_errno( $curl_instances[$id] );
			$errormsg = curl_error( $curl_instances[$id] );
			$curlInfo = [
				'http_code' => $headers['http_code'],
				'effective_url' => $headers['url'],
				'curl_error' => $error,
				'curl_error_msg' => $errormsg,
				'url' => $this->sanitizeURL( $url ),
				'rawurl' => $url,
				'http_version' => curl_getinfo( $curl_instances[$id], CURLINFO_HTTP_VERSION )
			];
			if ( isset( $headers['total_time_us'] ) ) {
				$curlInfo['exec_time'] = $headers['total_time_us'];
			} elseif ( isset( $headers['total_time'] ) ) {
				$curlInfo['exec_time'] = $headers['total_time'] * 1000000;
			} else {
				$curlInfo['exec_time'] = 1000000;
			}
			// Remove each of the individual handles
			curl_multi_remove_handle( $multicurl_resource, $curl_instances[$id] );
			$deadlinks[$url] = $this->processCurlResults( $curlInfo, true, $httpVersions[$id] );
		}
		// Close resource
		curl_multi_close( $multicurl_resource );

		return $deadlinks;
	}

	/**
	 * Queue up the URLs creating time-delays between URLs with the same domain.
	 *
	 * @param array $urls All the URLs being tested
	 */
	protected function queueRequests( $urls ) {
		$this->curlQueue = [];
		if ( $this->queuedTesting === false ) {
			$this->curlQueue[] = $urls;

			return;
		}
		foreach ( $urls as $url ) {
			if ( $this->remainingBatchMilliseconds() === 0 ) break;
			$parsedParts = $this->parseURL( $url );
			if ( $parsedParts === false ) {
				$parsedParts = [];
				$parsedParts['host'] = "empty";
			}
			$domain = $parsedParts['host'];
			$queuedUrl = false;
			$queueIndex = -1;
			foreach ( $this->curlQueue as $queueIndex => $urlList ) {
				if ( $queuedUrl === false && !isset( $urlList[$domain] ) ) {
					$this->curlQueue[$queueIndex][$domain] = $url;
					$queuedUrl = true;
				}
			}
			if ( $queuedUrl === false ) {
				$this->curlQueue[++$queueIndex][$domain] = $url;
			}
		}
	}

	/**
	 * Get CURL options
	 *
	 * @param $url String URL we are testing against
	 * @param bool $full Is this a request for the full page?
	 * @param bool $tor Is this request being routed through TOR?
	 * @return array Options for curl
	 */
	protected function getCurlOptions( $url, $full = false, $tor = false, $httpVersion = CURL_HTTP_VERSION_NONE ) {
		$requestType = $this->getRequestType( $url );
		if ( $requestType == "MMS" ) {
			$url = str_ireplace( "mms://", "rtsp://", $url );
		}
		$options = [
			CURLOPT_URL => $url,
			CURLOPT_HEADER => 1,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_AUTOREFERER => true,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_TIMEOUT => $this->curlTimeoutNoBody,
			CURLOPT_SSL_VERIFYPEER => false,
			CURLOPT_COOKIEJAR => sys_get_temp_dir() . "checkifdead.cookies.dat",
			CURLOPT_HTTP_VERSION => $httpVersion,
			CURLINFO_HEADER_OUT => 1
		];
		if ( $requestType == "RTSP" || $requestType == "MMS" ) {
			$header = [];
			$options[CURLOPT_USERAGENT] = $this->mediaAgent;
		} elseif ( $requestType != "FTP" ) {
			// Properly handle HTTP version
			// Emulate a web browser request but make it accept more than a web browser
			if ( in_array( $httpVersion, [ CURL_HTTP_VERSION_1_0, CURL_HTTP_VERSION_1_1, CURL_HTTP_VERSION_NONE ] ) ) {
				$header = [
					// @codingStandardsIgnoreStart Line exceeds 100 characters
					'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.9',
					// @codingStandardsIgnoreEnd
					'Upgrade-Insecure-Requests: 1',
					'Cache-Control: max-age=0',
					'Connection: keep-alive',
					'Keep-Alive: 300',
					'Accept-Charset: ISO-8859-1,utf-8;q=0.7,*;q=0.7',
					'Accept-Language: en-US,en;q=0.9,de;q=0.8',
					'Pragma: '
				];
			} elseif ( in_array( $httpVersion, [ CURL_HTTP_VERSION_2, CURL_HTTP_VERSION_2_0, CURL_HTTP_VERSION_2_PRIOR_KNOWLEDGE, CURL_HTTP_VERSION_2TLS ] ) ) {
				$header = [
					// @codingStandardsIgnoreStart Line exceeds 100 characters
					'accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.9',
					// @codingStandardsIgnoreEnd
					'upgrade-insecure-requests: 1',
					'cache-control: max-age=0',
					'connection: keep-alive',
					'keep-alive: 300',
					'accept-charset: ISO-8859-1,utf-8;q=0.7,*;q=0.7',
					'accept-language: en-US,en;q=0.9,de;q=0.8',
					'dnt: 1'
				];
				if ( $requestType == "HTTPS" ) {
					$header[] = 'sec-ch-ua: "Google Chrome";v="105", "Not)A;Brand";v="8", "Chromium";v="105"';
					$header[] = 'sec-ch-ua-mobile: ?0';
					$header[] = 'sec-ch-ua-platform: "' . $this->getRequestPlatform() . '"';
					$header[] = 'sec-fetch-dest: document';
					$header[] = 'sec-fetch-mode: navigate';
					$header[] = 'sec-fetch-site: none';
					$header[] = 'sec-fetch-user: ?1';
				}
			}
			if ( $this->customUserAgent === false ) {
				$options[CURLOPT_USERAGENT] = $this->userAgent;
			} else {
				$options[CURLOPT_USERAGENT] = $this->customUserAgent;
			}
		}
		if ( $requestType == 'FTP' ) {
			$options[CURLOPT_FTP_USE_EPRT] = 1;
			$options[CURLOPT_FTP_USE_EPSV] = 1;
			$options[CURLOPT_FTPSSLAUTH] = CURLFTPAUTH_DEFAULT;
			$options[CURLOPT_FTP_FILEMETHOD] = CURLFTPMETHOD_SINGLECWD;
			if ( $full ) {
				// Set CURLOPT_USERPWD for anonymous FTP login
				$options[CURLOPT_USERPWD] = "anonymous:anonymous@domain.com";
			}
		} elseif ( $full ) {
			// Extend timeout since we are requesting the full body
			$options[CURLOPT_TIMEOUT] = $this->curlTimeoutFull;
			$options[CURLOPT_HTTPHEADER] = $header;
			if ( $requestType != "MMS" && $requestType != "RTSP" ) {
				$options[CURLOPT_ENCODING] = 'gzip, deflate, br';
			}
			$options[CURLOPT_USERAGENT] = $this->userAgent;
		} else {
			$options[CURLOPT_NOBODY] = 1;
		}
		if ( $tor && self::$torEnabled ) {
			$options[CURLOPT_PROXY] = self::$socks5Host . ":" . self::$socks5Port;
			$options[CURLOPT_PROXYTYPE] = CURLPROXY_SOCKS5_HOSTNAME;
			$options[CURLOPT_HTTPPROXYTUNNEL] = true;
		} else {
			$options[CURLOPT_PROXYTYPE] = CURLPROXY_HTTP;
		}

		return $options;
	}

	/** Return whether the shared deadline sets this handle's timeout. */
	protected function applyBatchTimeout( &$options ) {
		if ( $this->batchDeadline === null ) {
			return false;
		}
		$remaining = max( 1, $this->remainingBatchMilliseconds() );
		$timeout = $options[CURLOPT_TIMEOUT_MS] ?? ( 1000 * ( $options[CURLOPT_TIMEOUT] ?? 0 ) );
		// A zero cURL timeout means unlimited.
		$limited = $timeout === 0 || $timeout >= $remaining;
		unset( $options[CURLOPT_TIMEOUT] );
		$options[CURLOPT_TIMEOUT_MS] = $limited ? $remaining : $timeout;
		return $limited;
	}

	/** Monotonic time in seconds. */
	protected function monotonicSeconds() {
		return hrtime( true ) / 1e9;
	}

	private function remainingBatchMilliseconds() {
		if ( $this->batchDeadline === null ) return PHP_INT_MAX;
		return max( 0, (int)floor( 1000 * ( $this->batchDeadline - $this->monotonicSeconds() ) ) );
	}

	private function runMultiRequests( $multiHandle ) {
		while ( ( $remaining = $this->remainingBatchMilliseconds() ) > 0 ) {
			$status = curl_multi_exec( $multiHandle, $active );
			if ( $status === CURLM_CALL_MULTI_PERFORM ) continue;
			if ( $status !== CURLM_OK || !$active ) break;
			$remaining = $this->remainingBatchMilliseconds();
			if ( !$remaining ) break;
			if ( curl_multi_select( $multiHandle, min( 1, $remaining / 1000 ) ) === -1 ) usleep( 1000 );
		}

		$completed = [];
		while ( $message = curl_multi_info_read( $multiHandle ) ) {
			if ( $message['msg'] === CURLMSG_DONE ) {
				$completed[$this->handleID( $message['handle'] )] = $message['result'];
			}
		}
		return $completed;
	}

	private function handleID( $handle ) {
		return is_object( $handle ) ? spl_object_id( $handle ) : (int)$handle;
	}

	protected function requestCompleted( $completed, $handle, $limited ) {
		$result = $completed[$this->handleID( $handle )] ?? null;
		return $result !== null &&
		       ( $result !== CURLE_OPERATION_TIMEDOUT || !$limited );
	}

	/**
	 * Get platform
	 *
	 * @return string "Android", "Chrome OS", "Chromium OS", "iOS", "Linux", "macOS", "Windows", or "Unknown"
	 */
	protected function getRequestPlatform() {
		switch ( PHP_OS ) {
			case "WINNT":
			case "Windows_NT":
			case "CYGWIN_NT-5.1":
			case "CYGWIN_NT-6.1":
			case "CYGWIN_NT-6.1-WOW64":
			case "CYGWIN_NT-10.0":
			case "MINGW32_NT-6.1":
			case "MINGW64_NT-6.1":
			case "MSYS_NT-6.1":
			case "MSYS_NT-6.1":
			case "MS-DOS":
			case "WindowsNT":
			case "UWIN-W7":
				return "Windows";
			case "GNU":
			case "GNU/kFreeBSD":
			case "DragonFly":
			case "Linux":
			case "FreeBSD":
			case "HP-UX":
			case "AIX":
			case "Interix":
			case "IRIX":
			case "IRIX64":
			case "MidnightBSD":
			case "Minix":
			case "NetBSD":
			case "OpenBSD":
			case "QNX":
			case "ReliantUNIX-Y":
			case "SINIX-Y":
			case "SunOS":
			case "OSF1":
			case "ULTRIX":
			case "SCO_SV":
			case "TrueNAS":
			case "FreeNAS":
			case "UnixWare":
				return "Linux";
			case "Darwin":
				return "macOS";
			default:
				return "Unknown";
		}
	}

	/**
	 * Get request type
	 *
	 * @param $url String URL we are checking against
	 * @return string "FTP", "MMS", "RTSP", "HTTP", or "UNSUPPORTED"
	 */
	protected function getRequestType( $url ) {
		if ( $this->isOnion( $url ) && !self::$torEnabled ) {
			return "UNSUPPORTED";
		}

		if ( $url === false ) {
			return "BAD URL";
		}

		switch ( strtolower( parse_url( $url, PHP_URL_SCHEME ) ) ) {
			case "ftp":
				return "FTP";
			case "mms":
				return "MMS";
			case "rtsp":
				return "RTSP";
			case "http":
				return "HTTP";
			case "https":
				return "HTTPS";
			case "":
				return "BAD URL";
			default:
				return "UNSUPPORTED";
		}
	}

	/**
	 * Check if TOR is needed to access url
	 *
	 * @param $url String URL we are checking against
	 * @return bool True if it's an Onion URL
	 */
	protected function isOnion( $url ) {
		if ( $url === false ) {
			return false;
		}

		$domain = strtolower( parse_url( $url, PHP_URL_HOST ) );
		if ( substr( $domain, -6 ) == ".onion" ) {
			return true;
		} else {
			return false;
		}
	}

	/**
	 * Process the returned headers
	 *
	 * @param array $curlInfo Array with values: returned headers, error number, URL checked for
	 * @param bool $full Was this a request for the full page?
	 * @return bool|null Returns true if dead, false if alive, null if uncertain
	 */
	protected function processCurlResults( $curlInfo, $full = false, $httpVersion = CURL_HTTP_VERSION_NONE ) {
		// Determine if we are using FTP or HTTP
		$requestType = $this->getRequestType( $curlInfo['url'] );
		// Get HTTP code returned
		$httpCode = $curlInfo['http_code'];
		// Get final URL
		$effectiveUrl = $curlInfo['effective_url'];
		// Clean final url, removing scheme, 'www', and trailing slash
		$effectiveUrlClean = $this->cleanURL( $effectiveUrl );
		// Get an array of possible root urls
		$possibleRoots = $this->getDomainRoots( $curlInfo['url'] );
		// Let's check and see if we are HTTP version mismatched
		$httpVersionMismatch = $httpVersion != $curlInfo['http_version'];
		if ( $httpCode >= 400 && $httpCode < 600 ) {
			if ( $full ) {
				$this->errors[$curlInfo['rawurl']] = "RESPONSE CODE: $httpCode";
				// The server turned our client away, so we can't tell whether the page is there.
				if ( in_array( $httpCode, $this->inconclusiveHttpCodes ) ) {
					return null;
				}

				return true;
			} else {
				// Some servers don't support NOBODY requests, so if an HTTP error code
				// is returned, we'll check the URL again with a full page request.
				return null;
			}
		}
		// Check for error messages in redirected URL string
		if ( strpos( $effectiveUrlClean, '/404.htm' ) !== false ||
			strpos( $effectiveUrlClean, '/404/' ) !== false ||
			stripos( $effectiveUrlClean, 'notfound' ) !== false
		) {
			if ( $full ) {
				$this->errors[$curlInfo['rawurl']] = "REDIRECT TO 404";

				return true;
			} else {
				// Some servers don't support NOBODY requests, so if redirect to a 404 page
				// is returned, we'll check the URL again with a full page request.
				return null;
			}
		}
		// Check if there was a redirect by comparing final URL with original URL
		if ( $effectiveUrlClean != $this->cleanURL( $curlInfo['url'] ) ) {
			// Check against possible roots
			foreach ( $possibleRoots as $root ) {
				// We found a match with final url and a possible root url
				if ( $root == $effectiveUrlClean ) {
					$this->errors[$curlInfo['rawurl']] = "REDIRECT TO ROOT";
					if ( !$httpVersionMismatch && $full ) return true;
					else return null;
				}
			}
		}
		// If there was an error during the CURL process, check if the code
		// returned is a server side problem
		if ( in_array( $curlInfo['curl_error'], $this->curlErrorCodes ) ) {
			$this->errors[$curlInfo['rawurl']] =
				"Curl Error {$curlInfo['curl_error']}: {$curlInfo['curl_error_msg']}";

			return true;
		}
		if ( $httpCode === 0 ) {
			if ( $full ) {
				$this->errors[$curlInfo['rawurl']] = "NO RESPONSE FROM SERVER";
				$this->errors[$curlInfo['rawurl']] .= " - Curl Error {$curlInfo['curl_error']}: {$curlInfo['curl_error_msg']}";
				$this->errors[$curlInfo['rawurl']] .= " - Failed after {$curlInfo['exec_time']} us";
				if ( $curlInfo['exec_time'] >= 1000 ) {
					return true;
				} else {
					$this->errors[$curlInfo['rawurl']] = "NO RESPONSE FROM SERVER - POTENTIAL FALSE POSITIVE";

					return null;
				}
			} else {
				// Some servers don't support NOBODY requests, so if redirect to a 404 page
				// is returned, we'll check the URL again with a full page request.
				return null;
			}
		}
		// Check for valid non-error codes for HTTP or FTP
		if ( $requestType != "FTP" && !in_array( $httpCode, $this->goodHttpCodes ) ) {
			$this->errors[$curlInfo['rawurl']] = "HTTP RESPONSE CODE: $httpCode";
			if ( !$httpVersionMismatch && $full ) return true;
			else return null;
			// Check for valid non-error codes for FTP
		} elseif ( $requestType == "FTP" && !in_array( $httpCode, $this->goodFtpCodes ) ) {
			$this->errors[$curlInfo['rawurl']] = "FTP RESPONSE CODE: $httpCode";
			if ( !$httpVersionMismatch && $full ) return true;
			else return null;
		}

		// Yay, the checks passed, and the site is alive.
		return false;
	}

	/**
	 * Compile an array of "possible" root URLs. With subdomain, without subdomain etc.
	 *
	 * @param string $url Initial url
	 * @return array Possible root domains (strings)
	 */
	protected function getDomainRoots( $url ) {
		$roots = [];
		$pieces = parse_url( $url );
		if ( !isset( $pieces['host'], $pieces['host'] ) ) {
			return [];
		}
		$roots[] = $pieces['host'];
		$roots[] = $pieces['host'] . '/';
		$domain = isset( $pieces['host'] ) ? $pieces['host'] : '';
		if ( preg_match( '/(?P<domain>[a-z0-9][a-z0-9\-]{1,63}\.[a-z.]{2,6})$/i', $domain, $regs ) ) {
			$roots[] = $regs['domain'];
			$roots[] = $regs['domain'] . '/';
		}
		$parts = explode( '.', $pieces['host'] );
		if ( count( $parts ) >= 3 ) {
			$roots[] = implode( '.', array_slice( $parts, -2 ) );
			$roots[] = implode( '.', array_slice( $parts, -2 ) ) . '/';
		}

		return $roots;
	}

	/**
	 * Properly encode the URL to ensure the receiving webservice understands the request.
	 *
	 * @param string $url URL to sanitize
	 * @param bool $stripFragment Remove the fragment from the URL.
	 * @param bool $preserveQueryEncoding Preserve the whitespace encoding of query strings.
	 * @return string sanitized URL
	 */
	public function sanitizeURL( $url, $stripFragment = false, $preserveQueryEncoding = false ) {
		// The domain is easily decoded by the DNS handler,
		// but the path is what's seen by the respective webservice.
		// We need to encode it as some
		// can't handle decoded characters.
		// Break up the URL first
		$parts = $this->parseURL( $url );
		// Some rare URLs don't like it when %20 is passed in the query and require the +.
		// %20 is the most common usage to represent a whitespace in the query.
		// So convert them to unique values that will survive the encoding/decoding process.
		if ( $parts === false ) return false;
		if ( $preserveQueryEncoding === true && isset( $parts['query'] ) ) {
			$parts['query'] = str_replace( "%20", "CHECKIFDEADHEXSPACE", $parts['query'] );
		}
		// In case the protocol is missing, assume it goes to HTTPS
		if ( !isset( $parts['scheme'] ) ) {
			$url = "https";
		} else {
			$url = strtolower( $parts['scheme'] );
		}
		// Move on to the domain
		$url .= "://";
		// Add username and password if present
		if ( isset( $parts['user'] ) ) {
			$url .= $parts['user'];
			if ( isset( $parts['pass'] ) ) {
				$url .= ":" . $parts['pass'];
			}
			$url .= "@";
		}
		// Add host
		if ( isset( $parts['host'] ) ) {
			// Properly encode the host.  It can't be UTF-8.
			// See https://en.wikipedia.org/wiki/Internationalized_domain_name.
			if ( function_exists( 'idn_to_ascii' ) ) {
				$url .= strtolower( idn_to_ascii( $parts['host'], IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 ) );
			} else {
				$url .= strtolower( $parts['host'] );
			}
			if ( isset( $parts['port'] ) ) {
				// Ports are only needed if not using the defaults for the scheme.
				// Remove port numbers if they are the default.
				switch ( $parts['port'] ) {
					case 80:
						if ( isset( $parts['scheme'] ) &&
							strtolower( $parts['scheme'] ) == "http"
						) {
							break;
						}
					case 443:
						if ( !isset( $parts['scheme'] ) ||
							strtolower( $parts['scheme'] ) == "https"
						) {
							break;
						}
					case 21:
						if ( isset( $parts['scheme'] ) &&
							strtolower( $parts['scheme'] ) == "ftp"
						) {
							break;
						}
					case 554:
						if ( isset( $parts['scheme'] ) &&
							strtolower( $parts['scheme'] ) == "rtsp"
						) {
							break;
						}
					default:
						$url .= ":" . $parts['port'];
				}
			}
		}
		// Make sure path, query, and fragment are properly encoded, and not over-encoded.
		// This avoids possible 400 Bad Response errors.
		$url .= "/";
		if ( isset( $parts['path'] ) && strlen( $parts['path'] ) > 1 ) {
			// There are legal characters that do not need encoding in the path
			// and some webservers cannot handle these being encoded
			// If we only have legal characters, we can skip sanitizing the path
			$legalRegex = '/[^0-9a-zA-Z$\-\_\.\+\!\*\(\)\,\~\:\/\[\]\@\;\=\%]/';
			if ( preg_match( $legalRegex, $parts['path'] ) ) {
				// Pluses in the path are legal characters that do not need to be encoded.
				// Some URLs don't like the plus encoded.
				$parts['path'] = str_replace( "+", "CHECKIFDEADPLUSSPACE", $parts['path'] );
				// Split before decoding so %2F stays inside its path segment.
				$segments = explode( '/', substr( $parts['path'], 1 ) );
				$url .= implode( '/', array_map( "rawurlencode", array_map( "rawurldecode", $segments ) ) );
			} else {
				$url .= substr( $parts['path'], 1 );
			}
		}
		if ( isset( $parts['query'] ) ) {
			$url .= "?";
			// There are legal characters that do not need encoding in the query
			// and some webservers cannot handle these being encoded
			// If we only have legal characters, we can skip sanitizing the query
			$legalRegex = '/[^0-9a-zA-Z$\-\_\.\+\!\*\(\)\,\~\:\[\]\@\;\&\=\%\/]/';
			if ( preg_match( $legalRegex, $parts['query'] ) ) {
				// Encoding the + means a literal plus in the query.
				// A plus means a space otherwise.
				$parts['query'] = str_replace( "+", "CHECKIFDEADPLUSSPACE", $parts['query'] );
				// We have a query string, all queries start with a ?
				// Break apart the query string.  Separate them into all of the arguments passed.
				$parts['query'] = preg_split( '/([&;])/', $parts['query'], -1, PREG_SPLIT_DELIM_CAPTURE );
				// Odd indexes contain the original separators.
				foreach ( $parts['query'] as $index => $argument ) {
					if ( $index % 2 === 1 ) {
						continue;
					}
					// Make sure we don't inadvertently encode the first instance of "="
					// Otherwise we break the query.
					$parts['query'][$index] = implode( '=',
						array_map( "rawurlencode",
							array_map( "urldecode",
								explode( '=', $parts['query'][$index], 2 )
							)
						)
					);
				}
				// Put the query string back together.
				$parts['query'] = implode( '', $parts['query'] );
				$url .= $parts['query'];
			} else {
				$url .= $parts['query'];
			}
		}
		if ( $stripFragment === false && isset( $parts['fragment'] ) ) {
			// We don't need to encode the fragment, that's handled client side anyways.
			$url .= "#" . $parts['fragment'];
		}
		$url = str_replace( "CHECKIFDEADPLUSSPACE", "+", $url );
		// Convert our identifiers back into URL elements.
		if ( $preserveQueryEncoding === true ) {
			$url = str_replace( "CHECKIFDEADHEXSPACE", "%20", $url );
		}

		return $url;
	}

	/**
	 * Custom parse_url function to support UTF-8 URLs
	 *
	 * @param string $url The URL to parse
	 * @return mixed False on failure, array on success. For example:
	 *     array( 'scheme' => 'https', 'host' => 'hello.com', 'path' => '/en/' ) )
	 */
	public function parseURL( $url ) {
		// Feeding fully encoded URLs will not work.  So let's detect and decode if needed first.
		// This is just idiot proofing.
		// See if the URL is fully encoded by checking if the :// is encoded.
		// This prevents URLs where double encoded values aren't mistakenly decoded breaking the URL.
		if ( preg_match( '/^([a-z0-9+\-.]*)(?:%3A%2F%2F|%3A\/\/|:%2F%2F)/i', $url ) ) {
			// First let's break the fragment out to prevent accidentally mistaking a decoded %23 as a #
			$fragment = parse_url( $url, PHP_URL_FRAGMENT );
			if ( !is_null( $fragment ) ) {
				$url = strstr( $url, "#", true );
			}
			// Decode URL
			$url = rawurldecode( $url );
			// Re-encode the remaining #'s
			$url = str_replace( "#", "%23", $url );
			// Reattach the fragment
			if ( !is_null( $fragment ) ) {
				$url .= "#$fragment";
			}
		}
		// Sometimes the scheme is followed by a single slash instead of a double.
		// Web browsers and archives support this, so we should too.
		if ( preg_match( '/^([a-z0-9+\-.]*:)?\/([^\/].+)/i', $url, $match ) ) {
			$url = $match[1] . "//" . $match[2];
		}
		// Sometimes protocol relative URLs are not formatted correctly
		// This checks to see if the URL starts with :/ or ://
		// We will assume http in these cases
		if ( preg_match( '/^:\/\/?([^\/].+)/i', $url, $match ) ) {
			$url = "http://" . $match[1];
		}
		// If we're missing the scheme and double slashes entirely, assume http.
		// The parse_url function fails without this
		if ( !preg_match( '/(?:[a-z0-9+\-.]*:)?\/\//i', $url ) ) {
			$url = "http://" . $url;
		}
		$encodedUrl = preg_replace_callback(
			'%[^:/@?&=#;]+%sD',
			function ( $matches ) {
				return urlencode( $matches[0] );
			},
			$url
		);
		$parts = parse_url( $encodedUrl );
		// Check if the URL was actually parsed.
		if ( $parts !== false ) {
			foreach ( $parts as $name => $value ) {
				$parts[$name] = urldecode( $value );
			}
		}

		return $parts;
	}

	/**
	 * Remove scheme, 'www', URL fragment, leading forward slashes and trailing slash
	 *
	 * @param string $input
	 * @return string Cleaned url string
	 */
	public function cleanURL( $input ) {
		// scheme and www
		$url = preg_replace( '/^((https?:|ftp:)?(\/\/))?(www\.)?/', '', $input );
		// fragment
		$url = preg_replace( '/#.*/', '', $url );
		// trailing slash
		$url = preg_replace( '{/$}', '', $url );

		return $url;
	}

	/**
	 * Returns the errors encountered on URLs that resulted in a dead response
	 *
	 * @return array All the errors indexed by URL.
	 */
	public function getErrors() {
		return $this->errors;
	}

	/**
	 * Returns all of the data collected during the curl request.
	 *
	 * @return array All curl statistics gathered during the request.
	 */
	public function getRequestDetails() {
		return $this->details;
	}

	/**
	 * Returns all of the snapshots collected during the curl request.
	 *
	 * @return array All page snapshots gathered during the request.
	 */
	public function getRequestSnapshots() {
		return $this->snapshots;
	}

	/**
	 * Returns the status of TOR readiness
	 *
	 * @return bool False if the environment doesn't support TOR
	 */
	public static function isTorEnabled() {
		return self::$torEnabled;
	}
}
