<?php
/**
 * Regression tests for tracking entry on the order edit screen.
 *
 * @package Dianxiaomi\Tests\Integration
 */

declare(strict_types=1);

namespace Dianxiaomi\Tests\Integration;

/**
 * Render the meta box, submit it as a browser would, and read the stored tracking.
 */
class MetaBoxRegressionTest extends TestCase {
	private array $original_options = array();
	private array $original_hooks = array();
	private array $original_post = array();
	private array $orders = array();
	private array $users = array();
	private int $original_user = 0;
	private bool $had_screen = false;
	private mixed $original_screen = null;

	protected function set_up(): void {
		parent::set_up();
		$this->original_hooks  = array_map( static fn( $hook ) => clone $hook, $GLOBALS['wp_filter'] );
		$this->original_post   = $_POST;
		$this->original_user   = get_current_user_id();
		$this->had_screen      = array_key_exists( 'current_screen', $GLOBALS );
		$this->original_screen = $GLOBALS['current_screen'] ?? null;
		foreach ( array( 'woocommerce_custom_orders_table_enabled', 'woocommerce_custom_orders_table_data_sync_enabled', 'timezone_string' ) as $name ) {
			$this->original_options[ $name ] = get_option( $name );
		}

		require_once ABSPATH . 'wp-admin/includes/template.php';
		require_once ABSPATH . 'wp-admin/includes/screen.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		require_once ABSPATH . 'wp-admin/includes/user.php';
		require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';
		require_once WC_ABSPATH . 'includes/admin/class-wc-admin-menus.php';

		$plugin_dir = dirname( __DIR__, 2 );
		require_once $plugin_dir . '/api/interface-dianxiaomi-api-handler.php';
		require_once $plugin_dir . '/api/class-dianxiaomi-api-json-handler.php';
		require_once $plugin_dir . '/api/class-dianxiaomi-api-server.php';
		require_once $plugin_dir . '/api/class-dianxiaomi-api-resource.php';
		require_once $plugin_dir . '/api/class-dianxiaomi-api-orders.php';

		add_filter( 'pre_http_request', static fn() => new \WP_Error( 'test_http_blocked', 'External requests are disabled.' ) );
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		if ( false === has_action( 'woocommerce_process_shop_order_meta', array( $this->get_plugin(), 'save_meta_box' ) ) ) {
			add_action( 'woocommerce_process_shop_order_meta', array( $this->get_plugin(), 'save_meta_box' ), 0, 2 );
		}
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		$_POST = array();
		wp_set_current_user( $this->create_user( 'shop_manager' ) );
	}

	protected function tear_down(): void {
		foreach ( $this->orders as $order ) {
			$order->delete( true );
		}
		wp_set_current_user( $this->original_user );
		foreach ( $this->users as $user_id ) {
			wp_delete_user( $user_id );
		}
		foreach ( $this->original_options as $name => $value ) {
			if ( false === $value ) {
				delete_option( $name );
			} else {
				update_option( $name, $value );
			}
		}
		if ( $this->had_screen ) {
			$GLOBALS['current_screen'] = $this->original_screen;
		} else {
			unset( $GLOBALS['current_screen'] );
		}
		$GLOBALS['wp_filter'] = $this->original_hooks;
		$_POST                = $this->original_post;
		parent::tear_down();
	}

	public static function storage_modes(): array {
		return array(
			'HPOS'          => array( true ),
			'classic posts' => array( false ),
		);
	}

	private function create_user( string $role ): int {
		$user_id = wp_insert_user(
			array(
				'user_login' => 'meta-box-' . wp_generate_password( 10, false ),
				'user_pass'  => wp_generate_password(),
				'role'       => $role,
			)
		);
		$this->assertIsInt( $user_id );
		$this->users[] = $user_id;
		return $user_id;
	}

	private function create_tracked_order( bool $hpos, array $tracking = array() ): int {
		update_option( 'woocommerce_custom_orders_table_enabled', $hpos ? 'yes' : 'no' );
		$order          = $this->create_order();
		$this->orders[] = $order;
		foreach ( $tracking as $key => $value ) {
			$order->update_meta_data( '_dianxiaomi_tracking_' . $key, $value );
		}
		$order->save();
		return $order->get_id();
	}

	private function editor_object( int $order_id, bool $hpos ): object {
		return $hpos ? new \WC_Order( $order_id ) : get_post( $order_id );
	}

	/**
	 * Open the box and return what the browser would submit when nothing is touched.
	 */
	private function open_box( int $order_id, bool $hpos ): array {
		ob_start();
		try {
			$this->get_plugin()->meta_box( $this->editor_object( $order_id, $hpos ) );
			$html = (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}

		$document = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="UTF-8"><form>' . $html . '</form>' );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		$pairs    = array();
		$provider = '';
		foreach ( $document->getElementsByTagName( 'input' ) as $input ) {
			$value = $input->getAttribute( 'value' );
			if ( 'text' === $input->getAttribute( 'type' ) ) {
				// A browser drops line breaks from a single-line field.
				$value = str_replace( array( "\r", "\n" ), '', $value );
			}
			if ( 'dianxiaomi_tracking_provider_hidden' === $input->getAttribute( 'id' ) ) {
				$provider = $value;
			}
			if ( '' !== $input->getAttribute( 'name' ) ) {
				$pairs[] = rawurlencode( $input->getAttribute( 'name' ) ) . '=' . rawurlencode( $value );
			}
		}
		parse_str( implode( '&', $pairs ), $form );
		return $this->choose_carrier( $form, $provider );
	}

	/**
	 * Fill the select and the two hidden fields the way admin.js does.
	 */
	private function choose_carrier( array $form, string $slug ): array {
		$form['dianxiaomi_tracking_provider']        = $slug;
		$form['dianxiaomi_tracking_provider_name']   = dianxiaomi_courier_name( $slug );
		$form['dianxiaomi_tracking_required_fields'] = dianxiaomi_courier_required_fields( $slug );
		return $form;
	}

	private function submit( int $order_id, bool $hpos, array $form ): void {
		$_POST = wp_slash( $form );
		do_action( 'woocommerce_process_shop_order_meta', $order_id, $this->editor_object( $order_id, $hpos ) );
	}

	private function ship( int $order_id, array $data ): void {
		$api = new \Dianxiaomi_API_Orders( new \Dianxiaomi_API_Server( '/orders' ) );
		$this->assertIsArray( $api->ship_order( $order_id, $data ) );
	}

	private function tracking( int $order_id ): array {
		$order  = new \WC_Order( $order_id );
		$values = array();
		foreach ( $order->get_meta_data() as $meta ) {
			if ( str_starts_with( $meta->key, '_dianxiaomi_tracking_' ) ) {
				$values[ substr( $meta->key, 21 ) ] = $meta->value;
			}
		}
		ksort( $values );
		return $values;
	}

	/**
	 * Without an empty choice the browser selects the first carrier, and saving stores it.
	 */
	public function test_box_offers_no_carrier_as_the_default_choice(): void {
		$order_id = $this->create_tracked_order( true );
		ob_start();
		try {
			$this->get_plugin()->meta_box( new \WC_Order( $order_id ) );
			$html = (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
		$this->assertSame( 1, preg_match( '#<select id="dianxiaomi_tracking_provider"([^>]*)>(.*?)</select>#s', $html, $select ) );
		$this->assertSame( '<option value=""></option>', $select[2] );
		$this->assertStringContainsString( 'data-allow_clear="true"', $select[1] );
		$this->assertMatchesRegularExpression( '/data-placeholder="[^"]+"/', $select[1] );
	}

	/** @dataProvider storage_modes */
	public function test_saving_an_open_page_keeps_tracking_the_api_wrote_meanwhile( bool $hpos ): void {
		$order_id = $this->create_tracked_order( $hpos );
		$form     = $this->open_box( $order_id, $hpos );
		$this->ship(
			$order_id,
			array(
				'tracking_provider'    => 'postnl',
				'tracking_number'      => 'API-1',
				'tracking_postal_code' => '1012',
			)
		);
		$shipped = $this->tracking( $order_id );
		$this->assertSame( 'API-1', $shipped['number'] );

		$this->submit( $order_id, $hpos, $form );
		$this->assertSame( $shipped, $this->tracking( $order_id ) );
	}

	/** @dataProvider storage_modes */
	public function test_saving_a_note_field_keeps_the_carrier_a_colleague_changed( bool $hpos ): void {
		$order_id = $this->create_tracked_order( $hpos, array( 'provider' => 'ups', 'provider_name' => 'UPS', 'number' => '1Z' ) );
		$form     = $this->open_box( $order_id, $hpos );
		$this->submit( $order_id, $hpos, $this->choose_carrier( $this->open_box( $order_id, $hpos ), 'postnl' ) );

		$form['dianxiaomi_tracking_number'] = '3S-NEW';
		$this->submit( $order_id, $hpos, $form );

		$tracking = $this->tracking( $order_id );
		$this->assertSame( '3S-NEW', $tracking['number'] );
		$this->assertSame( 'postnl', $tracking['provider'] );
		$this->assertSame( 'PostNL Domestic', $tracking['provider_name'] );
		$this->assertSame( 'tracking_postal_code', $tracking['required_fields'] );
	}

	/** @dataProvider storage_modes */
	public function test_saving_an_untouched_box_rewrites_no_tracking_value( bool $hpos ): void {
		$stored = array(
			'destination_country' => '中国 & "HK"',
			'number'              => "A1\nA2 <b>%20",
			'provider'            => "J&T \"Express\" <i>'x'",
			'provider_name'       => "J&T \"Express\" <i>'x'",
			'required_fields'     => '',
			// Noon, as an external system may send it.
			'shipdate'            => '1717243200',
		);
		$order_id = $this->create_tracked_order( $hpos, $stored );
		$this->submit( $order_id, $hpos, $this->open_box( $order_id, $hpos ) );
		$this->assertSame( $stored, $this->tracking( $order_id ) );
	}

	/** @dataProvider storage_modes */
	public function test_changed_and_emptied_fields_are_saved( bool $hpos ): void {
		$order_id = $this->create_tracked_order( $hpos );
		$form     = $this->choose_carrier( $this->open_box( $order_id, $hpos ), 'deutsch-post' );
		$form['dianxiaomi_tracking_number']   = 'DP1';
		$form['dianxiaomi_tracking_shipdate'] = '2026-10-25';
		$this->submit( $order_id, $hpos, $form );

		$tracking = $this->tracking( $order_id );
		$this->assertSame( array( 'deutsch-post', 'DP1', 'tracking_ship_date' ), array( $tracking['provider'], $tracking['number'], $tracking['required_fields'] ) );
		$this->assertSame( '2026-10-25', wp_date( 'Y-m-d', (int) $tracking['shipdate'] ) );

		$form = $this->choose_carrier( $this->open_box( $order_id, $hpos ), '' );
		$form['dianxiaomi_tracking_number']   = '';
		$form['dianxiaomi_tracking_shipdate'] = '';
		$this->submit( $order_id, $hpos, $form );
		$this->assertSame( array(), array_filter( $this->tracking( $order_id ) ) );
	}

	/**
	 * WooCommerce serves its HPOS order page under admin_page_wc-orders when the role cannot edit other users' orders.
	 */
	public function test_carrier_scripts_load_for_a_role_without_the_woocommerce_menu(): void {
		update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
		$user = new \WP_User( $this->create_user( 'subscriber' ) );
		$user->add_cap( 'edit_shop_orders' );
		$user->add_cap( 'publish_shop_orders' );
		wp_set_current_user( $user->ID );
		$screen_id = wc_get_page_screen_id( 'shop-order' );
		$this->assertSame( 'admin_page_wc-orders', $screen_id );
		$GLOBALS['current_screen'] = \WP_Screen::get( $screen_id );
		wp_dequeue_script( 'dianxiaomi_script_admin' );
		wp_dequeue_script( 'dianxiaomi_script_footer' );

		$this->get_plugin()->library_scripts();
		$this->get_plugin()->include_footer_script();

		$this->assertTrue( wp_script_is( 'dianxiaomi_script_admin', 'enqueued' ) );
		$this->assertTrue( wp_script_is( 'dianxiaomi_script_footer', 'enqueued' ) );
	}
}
