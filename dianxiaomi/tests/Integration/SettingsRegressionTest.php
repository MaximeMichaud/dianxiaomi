<?php
/**
 * Regression coverage for saving, loading and applying the plugin settings.
 *
 * @package Dianxiaomi\Tests\Integration
 */

declare(strict_types=1);

namespace Dianxiaomi\Tests\Integration;

class SettingsRegressionTest extends TestCase {
	private const OPTION = 'dianxiaomi_option_name';

	private mixed $saved_option;

	/** @var array<string, array{0: bool, 1: mixed}> */
	private array $saved_globals = array();

	private \Dianxiaomi_Settings $settings;

	private ?\Dianxiaomi $loaded_plugin = null;

	protected function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/template.php';
		require_once ABSPATH . 'wp-admin/includes/screen.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		$this->saved_option = get_option( self::OPTION );
		foreach ( array( 'wp_settings_sections', 'wp_settings_fields', 'wp_registered_settings', 'new_allowed_options', 'current_screen', 'wp_styles', 'wp_scripts' ) as $name ) {
			$this->saved_globals[ $name ] = array( array_key_exists( $name, $GLOBALS ), $GLOBALS[ $name ] ?? null );
		}
		delete_option( self::OPTION );
		$this->settings = new \Dianxiaomi_Settings();
	}

	protected function tear_down(): void {
		$this->remove_hooks( $this->settings );
		if ( null !== $this->loaded_plugin ) {
			$this->remove_hooks( $this->loaded_plugin );
			$this->loaded_plugin = null;
		}
		unregister_setting( 'dianxiaomi_option_group', self::OPTION );
		foreach ( $this->saved_globals as $name => [ $existed, $value ] ) {
			if ( $existed ) {
				$GLOBALS[ $name ] = $value;
			} else {
				unset( $GLOBALS[ $name ] );
			}
		}
		delete_option( self::OPTION );
		if ( false !== $this->saved_option ) {
			update_option( self::OPTION, $this->saved_option );
		}
		wp_set_current_user( 0 );
		// PHPUnit keeps every test instance, and WordPress keeps every cached order, until the run ends.
		$this->saved_globals = array();
		wp_cache_flush();
		parent::tear_down();
	}

	/**
	 * A fresh setup or a plain save must round-trip every field without a change.
	 */
	public function test_saving_an_untouched_form_keeps_every_setting(): void {
		$product = $this->create_product();
		$options = array(
			'couriers'          => 'ups,fedex',
			'custom_domain'     => 'https://track.example.com/?q=a%2Fb&num=',
			'plugin'            => 'dianxiaomi',
			'track_message_1'   => "Expédié « l'été » \"par\" C:\\envoi 通过 ",
			'track_message_2'   => '',
			'excluded_products' => array( $product->get_id() ),
			'use_track_button'  => true,
		);
		$this->store_before_admin( $options );
		$this->submit_form();
		$this->assertSame( $options, get_option( self::OPTION ) );
		$this->submit_form();
		$this->assertSame( $options, get_option( self::OPTION ) );
	}

	/**
	 * The page has no field for exclude_from_wc_rest_api. A save must not switch it off.
	 */
	public function test_saving_the_form_keeps_the_wc_rest_exclusion(): void {
		wp_set_current_user( 1 );
		$hidden = $this->create_product( array( 'name' => 'Hidden gift' ) );
		$shown  = $this->create_product( array( 'name' => 'Shown item' ) );
		$order  = $this->create_order();
		$order->add_product( $hidden );
		$order->add_product( $shown );
		$order->save();
		$this->store_before_admin(
			array(
				'plugin'                   => 'dianxiaomi',
				'excluded_products'        => array( $hidden->get_id() ),
				'exclude_from_wc_rest_api' => true,
			)
		);
		$this->assertSame( array( 'Shown item' ), $this->rest_item_names( 'v3', $order ) );

		$this->submit_form( array( 'track_message_1' => 'Sent with ' ) );
		$this->assertSame( array( 'Shown item' ), $this->rest_item_names( 'v3', $order ) );
		$this->assertSame( array( 'Shown item' ), $this->rest_item_names( 'v2', $order ) );

		$this->submit_form( array( 'exclude_from_wc_rest_api' => false ) );
		$this->assertSame( array( 'Hidden gift', 'Shown item' ), $this->rest_item_names( 'v3', $order ) );
	}

	/**
	 * WooCommerce registers no "select2" style in the admin. The rules are in its admin stylesheet.
	 */
	public function test_settings_page_loads_the_select_styles(): void {
		require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';
		require_once WC_ABSPATH . 'includes/admin/marketplace-suggestions/class-wc-marketplace-suggestions.php';
		require_once WC_ABSPATH . 'includes/admin/class-wc-admin-assets.php';
		set_current_screen( 'settings_page_dianxiaomi-setting-admin' );
		$GLOBALS['wp_styles'] = new \WP_Styles();
		( new \ReflectionClass( \WC_Admin_Assets::class ) )->newInstanceWithoutConstructor()->admin_styles();
		$this->settings->admin_styles();

		$with_select_rules = array();
		foreach ( wp_styles()->queue as $handle ) {
			$style = wp_styles()->registered[ $handle ] ?? null;
			$path  = null !== $style && is_string( $style->src ) ? str_replace( WC()->plugin_url(), WC()->plugin_path(), $style->src ) : '';
			if ( is_file( $path ) && str_contains( (string) file_get_contents( $path ), '.select2-dropdown' ) ) {
				$with_select_rules[] = $handle;
			}
		}
		$this->assertNotSame( array(), $with_select_rules, 'The courier and product selectors need the select2 rules.' );
	}

	/**
	 * A fixed version keeps the old courier list in the browser cache after an update.
	 */
	public function test_settings_assets_follow_the_plugin_version(): void {
		set_current_screen( 'settings_page_dianxiaomi-setting-admin' );
		$GLOBALS['wp_styles']  = new \WP_Styles();
		$GLOBALS['wp_scripts'] = new \WP_Scripts();
		$this->settings->admin_styles();
		$this->settings->library_scripts();

		$versions = array( 'styles' => wp_styles()->registered['dianxiaomi_settings_styles']->ver );
		foreach ( array( 'util', 'couriers', 'script' ) as $name ) {
			$versions[ $name ] = wp_scripts()->registered[ 'dianxiaomi_settings_' . $name ]->ver;
		}
		$this->assertSame( array_fill_keys( array_keys( $versions ), DIANXIAOMI_VERSION ), $versions );
	}

	/**
	 * sanitize_text_field() deletes "%" followed by two hexadecimal characters.
	 */
	public function test_tracking_messages_keep_percent_signs(): void {
		$this->store_before_admin( array( 'plugin' => 'dianxiaomi' ) );
		$this->submit_form(
			array(
				'track_message_1' => 'Get 10%back on your next order. Sent via ',
				'track_message_2' => "<b>Code</b>  SAVE%20\n<script>x()</script>I <3 you ",
			)
		);
		$options = get_option( self::OPTION );
		$this->assertSame( 'Get 10%back on your next order. Sent via ', $options['track_message_1'] );
		$this->assertSame( 'Code SAVE%20 I &lt;3 you ', $options['track_message_2'] );
		$this->submit_form();
		$this->assertSame( $options, get_option( self::OPTION ) );
	}

	/**
	 * The field asks for a domain. Without a path, the number was glued to the host name.
	 *
	 * @dataProvider tracking_domains
	 */
	public function test_bare_tracking_domain_is_separated_from_the_number( string $domain, string $expected ): void {
		$this->store_before_admin( array( 'plugin' => 'dianxiaomi' ) );
		$this->submit_form( array( 'custom_domain' => $domain ) );
		$order = $this->create_order();
		$this->set_tracking_info( $order, 'ups', 'NUM123', 'UPS' );
		$plugin = $this->load_plugin();
		ob_start();
		$plugin->display_tracking_info( $order->get_id() );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'href="' . $expected . '"', $html );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function tracking_domains(): array {
		return array(
			'host with scheme'    => array( 'https://shop.aftership.com', 'https://shop.aftership.com/NUM123' ),
			'host without scheme' => array( 'shop.aftership.com', '//shop.aftership.com/NUM123' ),
			'host with port'      => array( ' https://track.example.com:8443 ', 'https://track.example.com:8443/NUM123' ),
			'trailing slash'      => array( 'https://shop.aftership.com/', 'https://shop.aftership.com/NUM123' ),
			'path prefix'         => array( 'https://track.example.com/parcel-', 'https://track.example.com/parcel-NUM123' ),
			'query prefix'        => array( 'track.example.com?num=', '//track.example.com?num=NUM123' ),
			'fragment prefix'     => array( 'https://t.17track.net/en#nums=', 'https://t.17track.net/en#nums=NUM123' ),
			'cleared field'       => array( '', 'https://t.17track.net/en#nums=NUM123' ),
		);
	}

	/**
	 * WooCommerce reports product 0 once the product is gone, but past orders still hold the item.
	 */
	public function test_deleted_product_stays_excluded(): void {
		wp_set_current_user( 1 );
		$deleted    = $this->create_product( array( 'name' => 'Deleted gift' ) );
		$other      = $this->create_product( array( 'name' => 'Deleted item' ) );
		$deleted_id = $deleted->get_id();
		$order      = $this->create_order();
		$order->add_product( $deleted );
		$order->add_product( $other );
		$order->save();
		$this->store_before_admin(
			array(
				'plugin'                   => 'dianxiaomi',
				'excluded_products'        => array( $deleted_id ),
				'exclude_from_wc_rest_api' => true,
			)
		);
		$deleted->delete( true );
		$other->delete( true );
		wp_cache_flush();

		$this->assertSame( array( 'Deleted item' ), $this->rest_item_names( 'v3', $order ) );
		$this->submit_form();
		$this->assertSame( array( $deleted_id ), get_option( self::OPTION )['excluded_products'] );
		$this->assertSame( array( 'Deleted item' ), $this->rest_item_names( 'v3', $order ) );
	}

	/**
	 * Version 1 of the WooCommerce API prepares orders through its own filter.
	 */
	public function test_wc_rest_exclusion_covers_version_one(): void {
		// Version 1 only reads orders from the posts table.
		$storage = get_option( 'woocommerce_custom_orders_table_enabled' );
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		update_option( 'woocommerce_custom_orders_table_enabled', 'no' );
		try {
			wp_set_current_user( 1 );
			$hidden = $this->create_product( array( 'name' => 'Hidden gift' ) );
			$shown  = $this->create_product( array( 'name' => 'Shown item' ) );
			$order  = $this->create_order();
			$order->add_product( $hidden );
			$order->add_product( $shown );
			$order->save();
			$this->store_before_admin(
				array(
					'excluded_products'        => array( $hidden->get_id() ),
					'exclude_from_wc_rest_api' => true,
				)
			);
			foreach ( array( 'v1', 'v2', 'v3' ) as $version ) {
				$this->assertSame( array( 'Shown item' ), $this->rest_item_names( $version, $order ), $version );
			}
			$order->delete( true );
		} finally {
			update_option( 'woocommerce_custom_orders_table_enabled', $storage );
			remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		}
	}

	/**
	 * An import running in the admin passes through sanitize() with an explicit value.
	 */
	public function test_disabled_track_button_stays_disabled_on_update(): void {
		$this->store_before_admin( array( 'plugin' => 'dianxiaomi' ) );
		foreach ( array( false, '', '0', 0 ) as $disabled ) {
			update_option(
				self::OPTION,
				array(
					'plugin'           => 'dianxiaomi',
					'use_track_button' => $disabled,
				)
			);
			$this->assertFalse( $this->load_plugin()->use_track_button, var_export( $disabled, true ) );
			$this->remove_hooks( $this->loaded_plugin );
		}
		$this->submit_form( array( 'use_track_button' => 'on' ) );
		$this->assertTrue( $this->load_plugin()->use_track_button );
	}

	/**
	 * The plugin reads couriers as an array too. sanitize() must not erase that format.
	 */
	public function test_courier_list_array_survives_an_admin_update(): void {
		$this->store_before_admin( array( 'couriers' => array( 'ups', 'fedex' ) ) );
		$options                    = get_option( self::OPTION );
		$options['track_message_1'] = 'Sent with ';
		update_option( self::OPTION, $options );
		$this->assertSame( array( 'ups', 'fedex' ), $this->load_plugin()->couriers );
	}

	/**
	 * Removing one entry from a stored array leaves a hole. admin.js needs a JSON list.
	 */
	public function test_courier_array_with_a_hole_stays_a_json_list(): void {
		$couriers = array( 'ups', 'fedex', 'dhl' );
		unset( $couriers[1] );
		$this->store_before_admin( array( 'couriers' => $couriers ) );
		$this->assertSame( '["ups","dhl"]', wp_json_encode( $this->load_plugin()->couriers ) );
	}

	/**
	 * The order screen trims "ups, fedex". The settings page has to select the same couriers.
	 */
	public function test_couriers_separated_by_spaces_stay_selected(): void {
		$this->store_before_admin( array( 'couriers' => 'ups, fedex , ' ) );
		$this->assertSame( array( 'ups', 'fedex' ), $this->load_plugin()->couriers );
		$field = $this->render_page()->query( '//input[@id="couriers"]' )->item( 0 );
		$this->assertSame( 'ups,fedex', $field->getAttribute( 'value' ) );
	}

	/**
	 * options.php passes null when the request has no settings, and an import can pass an empty string.
	 */
	public function test_update_without_settings_data_keeps_the_stored_settings(): void {
		$options = array(
			'custom_domain' => 'https://track.example.com/',
			'plugin'        => 'dianxiaomi',
		);
		$this->store_before_admin( $options );
		update_option( self::OPTION, null );
		$this->assertSame( $options, get_option( self::OPTION ) );
		update_option( self::OPTION, '' );
		$this->assertSame( $options, get_option( self::OPTION ) );
	}

	private function remove_hooks( \Dianxiaomi\Interfaces\Subscriber_Interface $subscriber ): void {
		foreach ( $subscriber::get_subscribed_events() as $hook => $params ) {
			$method = is_array( $params ) ? $params[0] : $params;
			remove_filter( $hook, array( $subscriber, $method ), is_array( $params ) ? ( $params[1] ?? 10 ) : 10 );
		}
	}

	/**
	 * Store options as WP-CLI does, before the admin registers the sanitize callback.
	 */
	private function store_before_admin( mixed $options ): void {
		update_option( self::OPTION, $options );
		$this->settings->page_init();
	}

	/**
	 * Load the stored options as a new request does.
	 */
	private function load_plugin(): \Dianxiaomi {
		$this->loaded_plugin = new \Dianxiaomi();
		return $this->loaded_plugin;
	}

	/**
	 * Read an order through one controller. The full REST server would keep 14 MB until the run ends.
	 *
	 * @return array<int, string>
	 */
	private function rest_item_names( string $version, \WC_Order $order ): array {
		$controllers = array(
			'v1' => \WC_REST_Orders_V1_Controller::class,
			'v2' => \WC_REST_Orders_V2_Controller::class,
			'v3' => \WC_REST_Orders_Controller::class,
		);
		$request     = new \WP_REST_Request( 'GET', '/wc/' . $version . '/orders/' . $order->get_id() );
		$request->set_param( 'id', $order->get_id() );
		$response = ( new $controllers[ $version ]() )->get_item( $request );
		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		return array_column( $response->get_data()['line_items'], 'name' );
	}

	private function render_page(): \DOMXPath {
		ob_start();
		try {
			$this->settings->create_admin_page();
		} finally {
			$html = (string) ob_get_clean();
		}
		$document = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="utf-8"?>' . $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		return new \DOMXPath( $document );
	}

	/**
	 * Save the rendered form through the same update_option() call as options.php.
	 *
	 * @param array<string, mixed> $changes Fields edited by the administrator.
	 */
	private function submit_form( array $changes = array() ): void {
		$xpath = $this->render_page();
		$pairs = array();
		foreach ( $xpath->query( '//form//input[@name] | //form//select[@name]' ) as $field ) {
			$name = $field->getAttribute( 'name' );
			if ( 'select' === $field->nodeName ) {
				$options = $xpath->query( './/option[@selected]', $field );
				if ( 0 === $options->length && ! $field->hasAttribute( 'multiple' ) ) {
					$options = $xpath->query( './/option[1]', $field );
				}
				foreach ( $options as $option ) {
					$pairs[] = rawurlencode( $name ) . '=' . rawurlencode( $option->getAttribute( 'value' ) );
				}
			} elseif ( 'checkbox' !== $field->getAttribute( 'type' ) || $field->hasAttribute( 'checked' ) ) {
				$value   = 'checkbox' === $field->getAttribute( 'type' ) ? 'on' : $field->getAttribute( 'value' );
				$pairs[] = rawurlencode( $name ) . '=' . rawurlencode( $value );
			}
		}
		parse_str( implode( '&', $pairs ), $post );
		update_option( self::OPTION, array_merge( $post[ self::OPTION ], $changes ) );
	}
}
