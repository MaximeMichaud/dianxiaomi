<?php
/**
 * Regression tests for the plugin lifecycle and for sites running other plugins.
 *
 * @package Dianxiaomi\Tests\Integration
 */

declare(strict_types=1);

namespace Dianxiaomi\Tests\Integration;

/**
 * Each case boots WordPress in its own process, because the defects happen while plugins load.
 */
class LifecycleRegressionTest extends TestCase {

	/**
	 * Options changed by a test, with their original values.
	 *
	 * @var array<string, mixed>
	 */
	private array $saved_options = array();

	/**
	 * Restore the options changed by the test.
	 */
	protected function tear_down(): void {
		foreach ( $this->saved_options as $name => $value ) {
			if ( false === $value ) {
				delete_option( $name );
			} else {
				update_option( $name, $value );
			}
		}
		$this->saved_options = array();
		delete_transient( 'dianxiaomi_rewrite_rules_blocked' );
		parent::tear_down();
	}

	/**
	 * Activating the plugin does not rebuild the stored rewrite rules. The next API call must still be answered.
	 */
	public function test_api_answers_when_the_stored_rewrite_rules_predate_the_plugin(): void {
		$this->store_rules_without_the_api();

		$output = $this->boot( '$_SERVER["REQUEST_URI"] = "/dianxiaomi-api/v1/";', 'wp(); echo "not handled by the API";' );

		$this->assertStringContainsString( '"wc_version"', $output );
		$this->assertStringNotContainsString( 'not handled by the API', $output );
	}

	/**
	 * Rebuilding must keep the rules of the other plugins.
	 */
	public function test_restored_rewrite_rules_keep_the_rules_of_other_plugins(): void {
		$this->store_rules_without_the_api();

		$output = $this->boot(
			'',
			'$rules = get_option( "rewrite_rules" );
			foreach ( array( "^dianxiaomi-api\/v1/?$", "^wp-json/?$", "^wc-auth/v([1]{1})/(.*)?" ) as $rule ) { echo isset( $rules[ $rule ] ) ? "found " : "missing "; }'
		);

		$this->assertStringEndsWith( 'found found found', trim( $output ) );
	}

	/**
	 * A site that strips the rules must not rebuild them on every request.
	 */
	public function test_stripped_rewrite_rules_are_not_rebuilt_on_every_request(): void {
		$this->store_rules_without_the_api();
		$load = '$GLOBALS["wp_filter"]["rewrite_rules_array"][10][] = array(
			"function"      => static function ( $rules ) {
				echo "rebuilt ";
				return array_filter( $rules, static fn( $query ) => ! str_contains( $query, "dianxiaomi-api-route" ) );
			},
			"accepted_args" => 1,
		);';

		$this->assertSame( 'rebuilt done', $this->boot( $load, 'echo "done";' ) );
		$this->assertSame( 'done', $this->boot( $load, 'echo "done";' ) );
	}

	/**
	 * Many WooCommerce extensions ship the same is_woocommerce_active() helper. The plugin still needs its own functions.
	 */
	public function test_tracking_is_displayed_when_another_plugin_defines_the_woocommerce_helper(): void {
		$order = $this->create_order();
		$this->set_tracking_info( $order, 'dhl', 'LIFECYCLE-1' );
		$order->delete_meta_data( '_dianxiaomi_tracking_provider_name' );
		$order->save();
		$this->change_option( 'dianxiaomi_option_name', array( 'plugin' => 'dianxiaomi' ) );

		try {
			$output = $this->boot(
				'function is_woocommerce_active() { return true; }',
				'do_action( "woocommerce_view_order", ' . $order->get_id() . ' ); echo "done";'
			);
		} finally {
			$order->delete( true );
		}

		$this->assertStringContainsString( 'LIFECYCLE-1', $output );
		$this->assertStringEndsWith( 'done', $output );
	}

	/**
	 * That helper may test the WooCommerce class, which does not exist yet when this plugin loads.
	 */
	public function test_plugin_loads_when_the_foreign_woocommerce_helper_answers_too_early(): void {
		$output = $this->boot(
			'function is_woocommerce_active() { return class_exists( "WooCommerce", false ); }',
			'echo class_exists( "Dianxiaomi", false ) ? "loaded" : "not loaded";'
		);

		$this->assertSame( 'loaded', $output );
	}

	/**
	 * WooCommerce can stay listed as active while its folder is gone, after a failed update for example.
	 */
	public function test_editing_a_page_works_when_the_active_woocommerce_folder_is_gone(): void {
		$plugins = sys_get_temp_dir() . '/dianxiaomi-plugins-' . wp_generate_password( 8, false );
		mkdir( $plugins );
		symlink( dirname( __DIR__, 2 ), $plugins . '/dianxiaomi' );

		try {
			$output = $this->boot(
				'define( "WP_PLUGIN_DIR", ' . var_export( $plugins, true ) . ' );',
				'require_once ABSPATH . "wp-admin/includes/admin.php";
				do_action( "add_meta_boxes", "page", new WP_Post( (object) array( "ID" => 0 ) ) );
				echo class_exists( "WooCommerce", false ) ? "WooCommerce loaded" : "done";'
			);
		} finally {
			unlink( $plugins . '/dianxiaomi' );
			rmdir( $plugins );
		}

		$this->assertSame( 'done', $output );
	}

	/**
	 * A second copy of the plugin in another folder must leave the first one running.
	 */
	public function test_second_copy_in_another_folder_does_not_crash_the_site(): void {
		$copy = $this->copy_main_file();

		try {
			$output = $this->boot( '', 'require ' . var_export( $copy, true ) . '; echo get_class( $GLOBALS["dianxiaomi"] );' );
		} finally {
			$this->remove_main_file_copy( $copy );
		}

		$this->assertSame( 'Dianxiaomi', $output );
	}

	/**
	 * Activating a copy next to the original plugin must say what to do instead of failing on a fatal error.
	 */
	public function test_activating_next_to_the_original_plugin_explains_the_conflict(): void {
		$copy = $this->copy_main_file();

		try {
			// The original plugin declares the class but not get_dianxiaomi_instance().
			$output = $this->boot(
				'final class Dianxiaomi {}
				function is_woocommerce_active() { return true; }',
				'echo "booted ";
				require ' . var_export( $copy, true ) . ';
				do_action( "activate_" . plugin_basename( ' . var_export( $copy, true ) . ' ) );
				echo "activated";'
			);
		} finally {
			$this->remove_main_file_copy( $copy );
		}

		$this->assertStringStartsWith( 'booted ', $output );
		$this->assertStringContainsString( 'Another copy of the Dianxiaomi plugin is already active.', $output );
		$this->assertStringNotContainsString( 'activated', $output );
	}

	/**
	 * Store rules built while the plugin was inactive.
	 */
	private function store_rules_without_the_api(): void {
		$this->change_option( 'permalink_structure', '/%postname%/' );
		$this->change_option( 'rewrite_rules', '' );
		$this->boot( '', 'flush_rewrite_rules( false );' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'rewrite_rules', 'options' );

		$rules = array_filter( get_option( 'rewrite_rules' ), static fn( string $query ): bool => ! str_contains( $query, 'dianxiaomi-api' ) );
		$this->assertNotEmpty( $rules );
		update_option( 'rewrite_rules', $rules );
	}

	/**
	 * Change an option until the end of the test.
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value Temporary value.
	 */
	private function change_option( string $name, mixed $value ): void {
		$this->saved_options[ $name ] = get_option( $name );
		update_option( $name, $value );
	}

	/**
	 * Copy the main plugin file to another folder.
	 *
	 * @return string Path of the copy.
	 */
	private function copy_main_file(): string {
		$folder = sys_get_temp_dir() . '/dianxiaomi-copy-' . wp_generate_password( 8, false );
		mkdir( $folder );
		copy( dirname( __DIR__, 2 ) . '/dianxiaomi.php', $folder . '/dianxiaomi.php' );
		return $folder . '/dianxiaomi.php';
	}

	/**
	 * Remove a copy made by copy_main_file().
	 *
	 * @param string $file Path of the copy.
	 */
	private function remove_main_file_copy( string $file ): void {
		unlink( $file );
		rmdir( dirname( $file ) );
	}

	/**
	 * Boot WordPress with its active plugins in a new process.
	 *
	 * @param string $before Code run before WordPress loads.
	 * @param string $after  Code run once WordPress is loaded.
	 *
	 * @return string Everything the process printed.
	 */
	private function boot( string $before, string $after ): string {
		$code   = 'error_reporting( E_ALL ); ' . $before . ' require ' . var_export( ABSPATH . 'wp-load.php', true ) . '; ' . $after;
		$output = array();
		exec( escapeshellarg( PHP_BINARY ) . ' -d display_errors=1 -d log_errors=0 -r ' . escapeshellarg( $code ) . ' 2>&1', $output );
		return implode( "\n", $output );
	}
}
