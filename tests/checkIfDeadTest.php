<?php
require_once __DIR__ . '/../vendor/autoload.php';

use PHPUnit\Framework\Attributes\DataProvider;
use Wikimedia\DeadlinkChecker\CheckIfDead;

class checkIfDeadTest extends \PHPUnit\Framework\TestCase {

	/**
	 * Test the URL cleaning function
	 *
	 * @param string $url URL
	 * @param expect $expect Expected cleaned URL
	 */
	#[DataProvider( 'provideCleanURL' )]
	public function testCleanURL( $url, $expect ) {
		$obj = new CheckIfDead( 30, 60, false, true, false );
		$this->assertEquals( $expect, $obj->cleanURL( $url ) );
	}

	public static function provideCleanURL() {
		return [
			[ 'http://google.com?q=blah', 'google.com?q=blah' ],
			[ 'https://www.google.com/', 'google.com' ],
			[ 'ftp://google.com/#param=1', 'google.com' ],
			[ '//google.com', 'google.com' ],
			[ 'www.google.www.com', 'google.www.com' ],
		];
	}

	/**
	 * @param string $input
	 * @param string $expected
	 * @param string|null $preserved Expected output when preserving query encoding, if different.
	 */
	#[DataProvider( 'providePercentEncoding' )]
	public function testPercentEncoding( $input, $expected, $preserved = null ) {
		$checker = new CheckIfDead();
		$base = 'https://example.org';
		$fragment = '#section%2Fone+two';
		$url = $base . $input . $fragment;
		foreach ( [ false, true ] as $preserve ) {
			foreach ( [ false, true ] as $strip ) {
				$want = $base . ( $preserve && $preserved !== null ? $preserved : $expected ) . ( $strip ? '' : $fragment );
				$actual = $checker->sanitizeURL( $url, $strip, $preserve );
				$this->assertSame( $want, $actual );
				$this->assertSame( $want, $checker->sanitizeURL( $actual, $strip, $preserve ) );
			}
		}
	}

	public static function providePercentEncoding() {
		$cases = [
			[ '/café/menu%2Ftoday', '/caf%C3%A9/menu%2Ftoday' ],
			[ '/catalog?q=café;item=A%2520B', '/catalog?q=caf%C3%A9;item=A%2520B' ],
			[ '/100%', '/100%' ],
			[ '/?q=first+last&label=first%20last', '/?q=first+last&label=first%20last' ],
			[ '/café%2ftest', '/caf%C3%A9%2Ftest' ],
			[ '/100%complete', '/100%complete' ],
			[ '/test%2', '/test%2' ],
			[ '/test%GG', '/test%GG' ],
			[ '/?q=a%26b%3Dc', '/?q=a%26b%3Dc' ],
			[ '/?q=hello world+test', '/?q=hello%20world+test' ],
			[ '/CHECKIFDEADPLUSSPACE', '/+' ],
			[ '/?q=CHECKIFDEADHEXSPACE', '/?q=CHECKIFDEADHEXSPACE', '/?q=%20' ],
			[ '/a%252Fb', '/a%252Fb' ],
			[ '/?q=%zz%2%', '/?q=%zz%2%' ],
			[ '/?q=é%26%3D%2B+%20', '/?q=%C3%A9%26%3D%2B+%20' ],
			[ '/%%2F', '/%%2F' ],
			'encoded boundaries' => [ '/a%3Fb%23c?q=%23%3F%26%3D', '/a%3Fb%23c?q=%23%3F%26%3D' ],
			'encoded traversal dots' => [ '/%2e%2E/%2E/file', '/%2e%2E/%2E/file' ],
			'nested escapes' => [ '/%25252f?q=%252526%253D', '/%25252f?q=%252526%253D' ],
			'escaped null and high bytes' => [ '/%00%80%ff?q=%00%FE', '/%00%80%ff?q=%00%FE' ],
			'literal plus and encoded plus' => [ '/a+b%2Bc?q=+%2b%20+', '/a+b%2Bc?q=+%2b%20+' ],
			'query array syntax' => [ '/?a[]=1&a[]=%26&a[2]=+', '/?a[]=1&a[]=%26&a[2]=+' ],
			'repeated keys' => [ '/?q=one two&q=%20&q=+', '/?q=one%20two&q=%20&q=+' ],
			'empty values and flags' => [ '/?flag&&x=&=a b;&', '/?flag&&x=&=a%20b;&' ],
			'semicolon parameters' => [ '/x;y=1?q=a b;c=%3B;d=+', '/x;y=1?q=a%20b;c=%3B;d=+' ],
			'equals in value' => [ '/?token=a+b/c==&name=a b', '/?token=a+b%2Fc%3D%3D&name=a%20b' ],
			'encoded key' => [ '/?a%26b%3Dc=x y', '/?a%26b%3Dc=x%20y' ],
			'nested URL' => [ '/?next=https://a.example/p?q=a%26b', '/?next=https%3A%2F%2Fa.example%2Fp%3Fq%3Da%26b' ],
			'path ampersand' => [ '/a&b?q=a&b', '/a%26b?q=a&b' ],
			'repeated slashes' => [ '/a//b %2F//', '/a//b%20%2F//' ],
			'matrix parameters' => [ '/a;b=c d/e%3Bf', '/a%3Bb%3Dc%20d/e%3Bf' ],
			'path punctuation' => [ '/!$()*+,-.:;=@[]_~ %2f', '/%21%24%28%29%2A+%2C-.%3A%3B%3D%40%5B%5D_~%20%2F' ],
			'query punctuation' => [ '/?q=!$()*+,-./:;=@[]_~ %2f', '/?q=%21%24%28%29%2A+%2C-.%2F%3A;=%40%5B%5D_~%20%2F' ],
			'quotes and brackets' => [ '/<"x">?q={"a":1}', '/%3C%22x%22%3E?q=%7B%22a%22%3A1%7D' ],
			'adjacent spaces' => [ '/  %20 ?q= +  ', '/%20%20%20%20?q=%20+%20%20' ],
			'combining accent' => [ "/e\u{301}?q=%65\u{301}", '/e%CC%81?q=e%CC%81' ],
			'four byte UTF8' => [ '/🌍%2F?q=🌍+%20', '/%F0%9F%8C%8D%2F?q=%F0%9F%8C%8D+%20' ],
			'mixed scripts' => [ '/東京?q=π%2Bß', '/%E6%9D%B1%E4%BA%AC?q=%CF%80%2B%C3%9F' ],
			'nonbreaking space' => [ "/a\u{A0}b?q=\u{A0}+", '/a%C2%A0b?q=%C2%A0+' ],
			'literal old markers' => [ '/CHECKIFDEADHEXSPACE?q=CHECKIFDEADPLUSSPACE', '/CHECKIFDEADHEXSPACE?q=+', '/%20?q=+' ],
			'partial before slash' => [ '/a%F/b%0/c', '/a%F/b%0/c' ],
			'partial before query' => [ '/a%a?b=%b', '/a%a?b=%b' ],
			'partial before separators' => [ '/?q=%A&x=%0;y=%', '/?q=%A&x=%0;y=%' ],
			'nonhex first' => [ '/%g0?q=%Z9', '/%g0?q=%Z9' ],
			'nonhex second' => [ '/%0g?q=%9Z', '/%0g?q=%9Z' ],
			'overlapping escapes' => [ '/%a%2F?q=%F%20', '/%a%2F?q=%F%20' ],
			'runs of percent signs' => [ '/%%%?q=%%%41%', '/%%%?q=%%%41%' ],
			'percent before unicode' => [ '/%é?q=%π', '/%25%C3%A9?q=%25%CF%80' ],
			'percent before space' => [ '/% 20?q=% 2B', '/%25%2020?q=%25%202B' ],
			'extra hex digits' => [ '/%1234?q=%abcde', '/%1234?q=%abcde' ],
			'escaped percent then partial' => [ '/%25%2?q=%25%', '/%25%2?q=%25%' ],
			'Wikipedia title' => [ '/日本_(国)', '/%E6%97%A5%E6%9C%AC_%28%E5%9B%BD%29' ],
			'unchanged punctuation' => [ '/[a,b]:c%?q=[a,b]:c%', '/[a,b]:c%?q=[a,b]:c%' ],
			'rewritten punctuation' => [ '/[a,b]:c %?q=[a,b]:c %', '/%5Ba%2Cb%5D%3Ac%20%25?q=%5Ba%2Cb%5D%3Ac%20%25' ],
			'mixed delimiters' => [ '/?;a=é;;b=%3B&c=x y;', '/?;a=%C3%A9;;b=%3B&c=x%20y;' ],
			'nested slash' => [ '/a%252Fb%2F c', '/a%252Fb%2F%20c' ],
		];

		// Force encoding next to every escaped byte, including non-UTF-8 octets.
		// Rewriting normalizes escapes and decodes unreserved bytes.
		for ( $byte = 0; $byte <= 255; $byte++ ) {
			$upper = sprintf( '%%%02X', $byte );
			$lower = strtolower( $upper );
			$encoded = rawurlencode( chr( $byte ) );
			$cases["escaped byte $upper"] = [
				"/a$upper b?q=$lower +",
				"/a$encoded%20b?q=$encoded%20+",
			];
		}

		return $cases;
	}

	/**
	 * Test the URL sanitizing function
	 *
	 * @param string $url URL
	 * @param expect $expect Expected sanitized URL
	 */
	#[DataProvider( 'provideSanitizeURL' )]
	public function testSanitizeURL( $url, $expect ) {
		$obj = new CheckIfDead( 30, 60, false, true, false );
		$this->assertEquals( $expect, $obj->sanitizeURL( $url, true ) );
	}

	public static function provideSanitizeURL() {
		// @codingStandardsIgnoreStart Line exceeds 100 characters
		$tests = [
			[ 'http://google.com?q=blah', 'http://google.com/?q=blah' ],
			[ '//google.com?q=blah', 'https://google.com/?q=blah' ],
			[
				'https://en.wikipedia.org/w/index.php?title=Bill_Gates&action=edit',
				'https://en.wikipedia.org/w/index.php?title=Bill_Gates&action=edit'
			],
			[ 'ftp://google.com/#param=1', 'ftp://google.com/' ],
			[ 'https://zh.wikipedia.org/wiki/猫', 'https://zh.wikipedia.org/wiki/%E7%8C%AB' ],
			[
				'http://www.discogs.com/Various-Kad-Jeknu-Dragačevske-Trube-2',
				'http://www.discogs.com/Various-Kad-Jeknu-Draga%C4%8Devske-Trube-2'
			],
			[ 'https:/zh.wikipedia.org/wiki/猫', 'https://zh.wikipedia.org/wiki/%E7%8C%AB' ],
			[ 'zh.wikipedia.org/wiki/猫', 'http://zh.wikipedia.org/wiki/%E7%8C%AB' ],
			[ 'http://www.cabelas.com/story-123/boddington_short_mag/10201/The+Short+Mag+Revolution.shtml',
				'http://www.cabelas.com/story-123/boddington_short_mag/10201/The+Short+Mag+Revolution.shtml'
			],
			[ 'http%3A%2F%2Fwww.sports-reference.com%2Folympics%2Fwinter%2F1994%2FNCO%2Fmens-team.html',
				'http://www.sports-reference.com/olympics/winter/1994/NCO/mens-team.html' ],
			[ 'http%3A//www%2Eatimes%2Ecom/atimes/Middle_East/FH13Ak05%2Ehtml',
				'http://www.atimes.com/atimes/Middle_East/FH13Ak05.html' ],
			[ 'http://www.eurostar.se/html/bokning.php?ort=Falk%F6ping',
				'http://www.eurostar.se/html/bokning.php?ort=Falk%F6ping' ],
			[ 'http://www.silvercityvault.org.uk/index.php?a=ViewItem&key=SHsiRCI6IlN1YmplY3QgPSBcIkJyaWRnZXNcIiIsIk4iOjUyLCJQIjp7InN1YmplY3RfaWQiOiIyMCIsImpvaW5fb3AiOjJ9fQ%3D%3D&pg=8&WINID=1384795972907#YqFdqg6Pj8MAAAFCbEWeJA/67',
				'http://www.silvercityvault.org.uk/index.php?a=ViewItem&key=SHsiRCI6IlN1YmplY3QgPSBcIkJyaWRnZXNcIiIsIk4iOjUyLCJQIjp7InN1YmplY3RfaWQiOiIyMCIsImpvaW5fb3AiOjJ9fQ%3D%3D&pg=8&WINID=1384795972907' ],
			[ 'http://example.com/blue+light%20blue?blue%2Blight+blue%23foobar#foobar',
				'http://example.com/blue+light%20blue?blue%2Blight+blue%23foobar' ],
			[ 'http://www.musicvf.com/Buck+Owens+%2526+Ringo+Starr.art',
				'http://www.musicvf.com/Buck+Owens+%2526+Ringo+Starr.art' ],
			[ '://www.musicvf.com/',
				'http://www.musicvf.com/' ],
			[ 'http://babel.hathitrust.org/cgi/pt?id=pst.000003356951;view=1up;seq=1', 'http://babel.hathitrust.org/cgi/pt?id=pst.000003356951;view=1up;seq=1' ],
			// PHP 8 reports empty queries and fragments, PHP 7 didn't
			[ 'http://example.com/page?', 'http://example.com/page' ],
			[ 'http://example.com?#', 'http://example.com/' ],
			[ 'http://example.com/page?0', 'http://example.com/page?0' ]
		];
		// @codingStandardsIgnoreEnd
		if ( function_exists( 'idn_to_ascii' ) ) {
			$tests[] = [ 'http://кц.рф/ru/', 'http://xn--j1ay.xn--p1ai/ru/' ];
		}

		return $tests;
	}

	/**
	 * Test the URL parsing function
	 *
	 * @param string $url URL
	 * @param expect $expect Expected parsed URL
	 */
	#[DataProvider( 'provideParseURL' )]
	public function testParseURL( $url, $expect ) {
		$obj = new CheckIfDead( 30, 60, false, true, false );
		$this->assertEquals( $expect, $obj->parseURL( $url ) );
	}

	public static function provideParseURL() {
		return [
			[
				'http://кц.рф/ru/', [
				'scheme' => 'http',
				'host' => 'кц.рф',
				'path' => '/ru/',
			]
			],
			[
				'http://www.discogs.com/Various-Kad-Jeknu-Dragačevske-Trube-2', [
				'scheme' => 'http',
				'host' => 'www.discogs.com',
				'path' => '/Various-Kad-Jeknu-Dragačevske-Trube-2',
			]
			],
			[ 'http://example.com/page?#', [ 'scheme' => 'http', 'host' => 'example.com', 'path' => '/page' ] ],
		];
	}
}
