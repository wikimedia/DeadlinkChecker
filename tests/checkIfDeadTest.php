<?php
require_once __DIR__ . '/../vendor/autoload.php';

use Wikimedia\DeadlinkChecker\CheckIfDead;

class checkIfDeadTest extends \PHPUnit\Framework\TestCase {

	/**
	 * Test the URL cleaning function
	 *
	 * @param string $url URL
	 * @param expect $expect Expected cleaned URL
	 * @dataProvider provideCleanURL
	 */
	public function testCleanURL( $url, $expect ) {
		$obj = new CheckIfDead( 30, 60, false, true, false );
		$this->assertEquals( $expect, $obj->cleanURL( $url ) );
	}

	public function provideCleanURL() {
		return [
			[ 'http://google.com?q=blah', 'google.com?q=blah' ],
			[ 'https://www.google.com/', 'google.com' ],
			[ 'ftp://google.com/#param=1', 'google.com' ],
			[ '//google.com', 'google.com' ],
			[ 'www.google.www.com', 'google.www.com' ],
		];
	}

	/**
	 * Test the URL sanitizing function
	 *
	 * @param string $url URL
	 * @param expect $expect Expected sanitized URL
	 * @dataProvider provideSanitizeURL
	 */
	public function testSanitizeURL( $url, $expect ) {
		$obj = new CheckIfDead( 30, 60, false, true, false );
		$this->assertEquals( $expect, $obj->sanitizeURL( $url, true ) );
	}

	public function provideSanitizeURL() {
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
			[ 'http://babel.hathitrust.org/cgi/pt?id=pst.000003356951;view=1up;seq=1', 'http://babel.hathitrust.org/cgi/pt?id=pst.000003356951;view=1up;seq=1' ]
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
	 * @dataProvider provideParseURL
	 */
	public function testParseURL( $url, $expect ) {
		$obj = new CheckIfDead( 30, 60, false, true, false );
		$this->assertEquals( $expect, $obj->parseURL( $url ) );
	}

	public function provideParseURL() {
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
		];
	}
}
