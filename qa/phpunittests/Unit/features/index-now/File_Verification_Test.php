<?php
/**
 * File verification validation tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Tests\Unit\Features\IndexNow;

use PHPUnit\Framework\TestCase;
use PressWOW\SEO\Features\IndexNow\File_Verification;

final class File_Verification_Test extends TestCase {

	private File_Verification $verification;

	protected function setUp(): void {
		parent::setUp();

		$this->verification = new File_Verification();
	}

	public function test_accepts_google_file_with_supported_trailing_line_endings(): void {
		foreach ( array( '', "\n", "\r", "\r\n", "\n\n" ) as $ending ) {
			$this->assertSame(
				'',
				$this->verification->validate_google(
					'google123abc.html',
					'google-site-verification: google123abc.html' . $ending
				)
			);
		}
	}

	/**
	 * @dataProvider invalid_google_file_provider
	 */
	public function test_rejects_invalid_google_files( string $filename, string $content ): void {
		$this->assertNotSame( '', $this->verification->validate_google( $filename, $content ) );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function invalid_google_file_provider(): array {
		return array(
			'path traversal'       => array( '../google123.html', 'google-site-verification: ../google123.html' ),
			'forward slash'        => array( 'folder/google123.html', 'google-site-verification: folder/google123.html' ),
			'backslash'            => array( 'folder\\google123.html', 'google-site-verification: folder\\google123.html' ),
			'wrong extension'      => array( 'google123.htm', 'google-site-verification: google123.htm' ),
			'leading whitespace'   => array( ' google123.html', 'google-site-verification:  google123.html' ),
			'body mismatch'        => array( 'google123.html', 'google-site-verification: google456.html' ),
			'body leading space'   => array( 'google123.html', ' google-site-verification: google123.html' ),
			'body markup'          => array( 'google123.html', '<script>alert(1)</script>' ),
			'extra nonempty line'  => array( 'google123.html', "google-site-verification: google123.html\nextra" ),
			'byte order mark'      => array( 'google123.html', "\xEF\xBB\xBFgoogle-site-verification: google123.html" ),
			'filename too long'    => array( str_repeat( 'a', 196 ) . '.html', 'google-site-verification: too-long.html' ),
		);
	}

	public function test_enforces_google_file_byte_limit(): void {
		$prefix = 'google-site-verification: google-limit.html';
		$valid  = $prefix . str_repeat( "\n", File_Verification::MAX_FILE_BYTES - strlen( $prefix ) );

		$this->assertSame( '', $this->verification->validate_google( 'google-limit.html', $valid ) );
		$this->assertNotSame( '', $this->verification->validate_google( 'google-limit.html', $valid . "\n" ) );
	}

	public function test_accepts_standard_bing_xml_with_or_without_utf8_declaration(): void {
		$this->assertSame(
			'',
			$this->verification->validate_bing( '<users><user>ABC_123-def</user></users>' )
		);
		$this->assertSame(
			'',
			$this->verification->validate_bing(
				"<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<users>\n\t<user>ABC_123-def</user>\n</users>"
			)
		);
	}

	/**
	 * @dataProvider invalid_bing_file_provider
	 */
	public function test_rejects_invalid_bing_files( string $content ): void {
		$this->assertNotSame( '', $this->verification->validate_bing( $content ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function invalid_bing_file_provider(): array {
		return array(
			'empty'                  => array( '' ),
			'malformed'              => array( '<users><user>abc</users>' ),
			'doctype'                => array( '<!DOCTYPE users><users><user>abc</user></users>' ),
			'external entity'        => array( '<!DOCTYPE users [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><users><user>&xxe;</user></users>' ),
			'wrong root'             => array( '<root><user>abc</user></root>' ),
			'root namespace'         => array( '<users xmlns="https://example.org"><user>abc</user></users>' ),
			'root attribute'         => array( '<users version="1"><user>abc</user></users>' ),
			'multiple users'         => array( '<users><user>abc</user><user>def</user></users>' ),
			'missing user'           => array( '<users></users>' ),
			'user attribute'         => array( '<users><user id="1">abc</user></users>' ),
			'user namespace'         => array( '<users><x:user xmlns:x="https://example.org">abc</x:user></users>' ),
			'invalid token'          => array( '<users><user>abc def</user></users>' ),
			'empty token'            => array( '<users><user></user></users>' ),
			'cdata'                  => array( '<users><user><![CDATA[abc]]></user></users>' ),
			'root comment'           => array( '<users><!-- no --><user>abc</user></users>' ),
			'document comment'       => array( '<!-- no --><users><user>abc</user></users>' ),
			'processing instruction' => array( '<?test no?><users><user>abc</user></users>' ),
			'extra element'          => array( '<users><user>abc</user><script>bad</script></users>' ),
			'non utf8 declaration'   => array( '<?xml version="1.0" encoding="ISO-8859-1"?><users><user>abc</user></users>' ),
			'xml 1.1'                => array( '<?xml version="1.1"?><users><user>abc</user></users>' ),
		);
	}

	public function test_enforces_bing_file_byte_limit(): void {
		$prefix = '<users><user>';
		$suffix = '</user></users>';
		$body   = $prefix . str_repeat( 'a', 256 ) . $suffix;

		$this->assertSame( '', $this->verification->validate_bing( $body ) );
		$this->assertNotSame( '', $this->verification->validate_bing( str_pad( $body, File_Verification::MAX_FILE_BYTES + 1, "\n" ) ) );
	}
}
