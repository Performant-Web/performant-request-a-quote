<?php
/**
 * Smoke test: the plugin bootstraps inside WordPress.
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Plugin;
use WP_UnitTestCase;

/**
 * Covers the bootstrap file.
 */
class PluginLoadsTest extends WP_UnitTestCase {

	public function test_constants_are_defined() {
		$this->assertTrue( defined( 'PERFQUOTE_VERSION' ) );
		$this->assertTrue( defined( 'PERFQUOTE_FILE' ) );
		$this->assertTrue( defined( 'PERFQUOTE_DIR' ) );
		$this->assertFileExists( PERFQUOTE_FILE );
	}

	public function test_version_constant_matches_the_header_and_the_readme() {
		$data = get_plugin_data( PERFQUOTE_FILE, false, false );
		$this->assertSame( $data['Version'], PERFQUOTE_VERSION );
		$this->assertStringContainsString( 'Stable tag: ' . PERFQUOTE_VERSION . "\n", (string) file_get_contents( PERFQUOTE_DIR . '/readme.txt' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
	}

	public function test_the_header_and_readme_agree_on_woocommerce_versions() {
		$header = get_file_data(
			PERFQUOTE_FILE,
			array(
				'Requires' => 'WC requires at least',
				'Tested'   => 'WC tested up to',
			)
		);
		$readme = (string) file_get_contents( PERFQUOTE_DIR . '/readme.txt' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.

		$this->assertNotEmpty( $header['Tested'] );
		$this->assertSame( $this->readme_field( $readme, 'WC tested up to' ), $header['Tested'] );
		$this->assertSame( $this->readme_field( $readme, 'WC requires at least' ), $header['Requires'] );
	}

	private function readme_field( $readme, $name ) {
		preg_match( '/^' . preg_quote( $name, '/' ) . ':\s*(\S+)/mi', $readme, $matches );
		return $matches[1] ?? '';
	}

	public function test_classes_autoload() {
		$this->assertTrue( class_exists( Plugin::class ) );
	}

	public function test_boot_runs_once() {
		Plugin::boot();
		$this->assertSame( 1, did_action( 'perfquote_loaded' ) );
	}
}
