<?php
/**
 * Dianxiaomi Admin.
 *
 * Handles Dianxiaomi-Admin endpoint requests
 *
 * @author      Dianxiaomi
 *
 * @category    Admin
 * @package     Dianxiaomi
 *
 * @since       1.0
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
} // Exit if accessed directly

if ( ! class_exists( 'Dianxiaomi_Dependencies' ) ) {
	require_once 'class-dianxiaomi-dependencies.php';
}

use Dianxiaomi\Interfaces\Subscriber_Interface;

class Dianxiaomi_Settings implements Subscriber_Interface {
	/**
	 * Settings page slug.
	 */
	private const PAGE_SLUG = 'dianxiaomi-setting-admin';

	/** @var array<string, mixed> */
	private array $options;

	/** @var array<int, array<string, mixed>> */
	private array $plugins;

	public function __construct() {
		$this->plugins = array(
			array(
				'value' => 'dianxiaomi',
				'label' => 'Dianxiaomi',
				'path'  => plugin_basename( DIANXIAOMI_FILE ),
			),
			array(
				'value' => 'wc-shipment-tracking',
				'label' => 'WooCommerce Shipment Tracking',
				'path'  => array( 'woocommerce-shipment-tracking/shipment-tracking.php', 'woocommerce-shipment-tracking/woocommerce-shipment-tracking.php' ),
			),
		);

		$event_manager = new \Dianxiaomi\EventManagement\Event_Manager();
		$event_manager->add_subscriber( $this );
	}

	/**
	 * Get subscribed events for the Event Manager.
	 *
	 * @return array<string, string>
	 */
	public static function get_subscribed_events(): array {
		return array(
			'admin_menu'          => 'add_plugin_page',
			'admin_init'          => 'page_init',
			'admin_print_styles'  => 'admin_styles',
			'admin_print_scripts' => 'library_scripts',
		);
	}

	/**
	 * Check if current screen is the settings page.
	 *
	 * @return bool True if on settings page.
	 */
	private function is_settings_screen(): bool {
		$screen = get_current_screen();
		if ( null === $screen ) {
			return false;
		}
		return 'settings_page_' . self::PAGE_SLUG === $screen->id;
	}

	/**
	 * Enqueue admin styles for settings page only.
	 */
	public function admin_styles(): void {
		if ( ! $this->is_settings_screen() ) {
			return;
		}
		$version = DIANXIAOMI_VERSION;
		// WooCommerce bundles the SelectWoo rules in its admin stylesheet. No "select2" style exists in the admin.
		wp_enqueue_style( 'woocommerce_admin_styles' );
		wp_enqueue_style( 'dianxiaomi_settings_styles', plugins_url( basename( __DIR__ ) ) . '/assets/css/admin.css', array(), $version );
	}

	/**
	 * Enqueue scripts for settings page only.
	 */
	public function library_scripts(): void {
		if ( ! $this->is_settings_screen() ) {
			return;
		}
		$version = DIANXIAOMI_VERSION;
		// Use WooCommerce's enhanced select (handles wc-product-search automatically).
		wp_enqueue_script( 'wc-enhanced-select' );
		wp_enqueue_script( 'dianxiaomi_settings_util', plugins_url( basename( __DIR__ ) ) . '/assets/js/util.js', array(), $version, true );
		wp_enqueue_script( 'dianxiaomi_settings_couriers', plugins_url( basename( __DIR__ ) ) . '/assets/js/couriers.js', array(), $version, true );
		wp_enqueue_script( 'dianxiaomi_settings_script', plugins_url( basename( __DIR__ ) ) . '/assets/js/setting.js', array( 'wc-enhanced-select' ), $version, true );
	}

	public function add_plugin_page(): void {
		add_options_page(
			'Dianxiaomi Settings Admin',
			'Dianxiaomi',
			'manage_options',
			'dianxiaomi-setting-admin',
			array( $this, 'create_admin_page' )
		);
	}

	public function create_admin_page(): void {
		$options = get_option( 'dianxiaomi_option_name' );
		/** @var array<string, mixed> $options_array */
		$options_array = is_array( $options ) ? $options : array();
		$this->options = $options_array;
		?>
		<div class="wrap">
			<h2>Dianxiaomi Settings</h2>
			<form method="post" action="options.php">
				<?php
				settings_fields( 'dianxiaomi_option_group' );
				do_settings_sections( 'dianxiaomi-setting-admin' );
				submit_button();
				?>
			</form>
		</div>
		<?php
	}

	public function page_init(): void {
		register_setting(
			'dianxiaomi_option_group',
			'dianxiaomi_option_name',
			array( $this, 'sanitize' )
		);

		add_settings_section(
			'dianxiaomi_setting_section_id',
			'',
			array( $this, 'print_section_info' ),
			'dianxiaomi-setting-admin'
		);

		add_settings_field(
			'plugin',
			'Plugin',
			array( $this, 'plugin_callback' ),
			'dianxiaomi-setting-admin',
			'dianxiaomi_setting_section_id'
		);

		add_settings_field(
			'couriers',
			'Couriers',
			array( $this, 'couriers_callback' ),
			'dianxiaomi-setting-admin',
			'dianxiaomi_setting_section_id'
		);

		add_settings_field(
			'excluded_products',
			'Excluded Products',
			array( $this, 'excluded_products_callback' ),
			'dianxiaomi-setting-admin',
			'dianxiaomi_setting_section_id'
		);

		add_settings_field(
			'use_track_button',
			'Display Track Button at Order History Page',
			array( $this, 'track_button_callback' ),
			'dianxiaomi-setting-admin',
			'dianxiaomi_setting_section_id'
		);

		add_settings_field(
			'custom_domain',
			'Display Tracking Information at Custom Domain',
			array( $this, 'custom_domain_callback' ),
			'dianxiaomi-setting-admin',
			'dianxiaomi_setting_section_id'
		);

		add_settings_field(
			'track_message',
			'Content',
			array( $this, 'track_message_callback' ),
			'dianxiaomi-setting-admin',
			'dianxiaomi_setting_section_id'
		);
	}

	/**
	 * Sanitize settings input.
	 *
	 * @param mixed $input Raw input from settings form. WordPress passes null when the request has none.
	 * @return array<string, mixed> Sanitized input.
	 */
	public function sanitize( mixed $input ): array {
		if ( ! is_array( $input ) ) {
			$stored = get_option( 'dianxiaomi_option_name' );
			/** @var array<string, mixed> $unchanged */
			$unchanged = is_array( $stored ) ? $stored : array();
			return $unchanged;
		}
		$new_input = array();

		if ( isset( $input['couriers'] ) && is_array( $input['couriers'] ) ) {
			$input['couriers'] = implode( ',', array_filter( $input['couriers'], 'is_string' ) );
		}
		if ( isset( $input['couriers'] ) && is_string( $input['couriers'] ) ) {
			$new_input['couriers'] = sanitize_text_field( $input['couriers'] );
		}

		if ( isset( $input['custom_domain'] ) && is_string( $input['custom_domain'] ) ) {
			// sanitize_text_field() deletes %XX octets, which corrupts a tracking URL prefix.
			$domain = wp_check_invalid_utf8( $input['custom_domain'] );
			$domain = wp_strip_all_tags( $domain );
			$domain = str_replace( array( "\r", "\n", "\t" ), '', $domain );
			$new_input['custom_domain'] = trim( $domain );
		}

		if ( isset( $input['plugin'] ) && is_string( $input['plugin'] ) ) {
			$new_input['plugin'] = sanitize_text_field( $input['plugin'] );
		}

		if ( isset( $input['track_message_1'] ) && is_string( $input['track_message_1'] ) ) {
			$new_input['track_message_1'] = $this->sanitize_message( $input['track_message_1'] );
		}

		if ( isset( $input['track_message_2'] ) && is_string( $input['track_message_2'] ) ) {
			$new_input['track_message_2'] = $this->sanitize_message( $input['track_message_2'] );
		}

		if ( isset( $input['excluded_products'] ) && is_array( $input['excluded_products'] ) ) {
			$new_input['excluded_products'] = array_filter( array_map( static fn( mixed $id ): int => is_numeric( $id ) ? (int) $id : 0, $input['excluded_products'] ) );
		}

		if ( ! empty( $input['use_track_button'] ) ) {
			$new_input['use_track_button'] = true;
		}

		// The page has no field for this key, so a missing value means unchanged.
		$stored = get_option( 'dianxiaomi_option_name' );
		$source = array_key_exists( 'exclude_from_wc_rest_api', $input ) ? $input : $stored;
		if ( is_array( $source ) && ! empty( $source['exclude_from_wc_rest_api'] ) ) {
			$new_input['exclude_from_wc_rest_api'] = true;
		}

		return $new_input;
	}

	/**
	 * Clean a message like sanitize_text_field(), but keep %XX sequences and one trailing space.
	 *
	 * @param string $message Raw message.
	 * @return string Single-line message without tags.
	 */
	private function sanitize_message( string $message ): string {
		$postfix = substr( $message, -1 ) === ' ' ? ' ' : '';
		$message = wp_check_invalid_utf8( $message );
		if ( str_contains( $message, '<' ) ) {
			// Encode a lone "<" first, otherwise the tag removal drops the rest of the message.
			$message = wp_strip_all_tags( wp_pre_kses_less_than( $message ) );
		}
		return trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', $message ) ) . $postfix;
	}

	public function print_section_info(): void {
		echo '<p>' . esc_html__( 'Enter your settings below:', 'dianxiaomi' ) . '</p>';
	}

	public function couriers_callback(): void {
		$couriers_raw = $this->options['couriers'] ?? '';
		if ( is_array( $couriers_raw ) ) {
			$couriers = array_values( array_filter( $couriers_raw, 'is_string' ) );
		} elseif ( is_string( $couriers_raw ) && $couriers_raw !== '' ) {
			$couriers = array_filter( array_map( 'trim', explode( ',', $couriers_raw ) ) );
		} else {
			$couriers = array();
		}
		echo '<select data-placeholder="Please select couriers" id="couriers_select" class="wc-enhanced-select" multiple style="width:100%">';
		echo '</select>';
		echo '<input type="hidden" id="couriers" name="dianxiaomi_option_name[couriers]" value="' . esc_attr( implode( ',', $couriers ) ) . '"/>';
		echo '<br><a href="https://www.dianxiaomi.com/settings/courier" target="_blank">' . esc_html__( 'Update carrier list', 'dianxiaomi' ) . '</a>';
	}

	public function excluded_products_callback(): void {
		$excluded = isset( $this->options['excluded_products'] ) && is_array( $this->options['excluded_products'] ) ? $this->options['excluded_products'] : array();
		echo '<select class="wc-product-search" multiple="multiple"'
			. ' id="excluded_products"'
			. ' name="dianxiaomi_option_name[excluded_products][]"'
			. ' data-placeholder="' . esc_attr__( 'Search for a product...', 'dianxiaomi' ) . '"'
			. ' data-action="woocommerce_json_search_products"'
			. ' style="width:100%">';
		foreach ( $excluded as $excluded_id ) {
			$product_id = is_numeric( $excluded_id ) ? (int) $excluded_id : 0;
			$product    = wc_get_product( $product_id );
			if ( $product instanceof WC_Product ) {
				echo '<option value="' . esc_attr( (string) $product_id ) . '" selected="selected">'
					. esc_html( wp_strip_all_tags( $product->get_formatted_name() ) )
					. '</option>';
			} elseif ( $product_id > 0 ) {
				// Past orders can still hold a deleted product. Dropping it here would lose the exclusion on save.
				/* translators: %d: product ID. */
				$label = sprintf( __( 'Deleted product (#%d)', 'dianxiaomi' ), $product_id );
				echo '<option value="' . esc_attr( (string) $product_id ) . '" selected="selected">' . esc_html( $label ) . '</option>';
			}
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'These products will be excluded from the API response.', 'dianxiaomi' ) . '</p>';
	}

	public function plugin_callback(): void {
		$options       = '';
		$plugin_option = isset( $this->options['plugin'] ) && is_string( $this->options['plugin'] ) ? $this->options['plugin'] : '';
		foreach ( $this->plugins as $plugin ) {
			$raw_path = $plugin['path'] ?? '';
			$value    = isset( $plugin['value'] ) && is_string( $plugin['value'] ) ? $plugin['value'] : '';
			$label    = isset( $plugin['label'] ) && is_string( $plugin['label'] ) ? $plugin['label'] : '';
			$path     = null;
			if ( is_string( $raw_path ) && $raw_path !== '' ) {
				$path = $raw_path;
			} elseif ( is_array( $raw_path ) ) {
				$paths = array();
				foreach ( $raw_path as $candidate ) {
					if ( is_string( $candidate ) && $candidate !== '' ) {
						$paths[] = $candidate;
					}
				}
				$path = $paths !== array() ? $paths : null;
			}
			if ( null !== $path && Dianxiaomi_Dependencies::plugin_active_check( $path ) ) {
				$option = '<option value="' . esc_attr( $value ) . '"';
				if ( $plugin_option === $value ) {
					$option .= ' selected="selected"';
				}
				$option  .= '>' . esc_html( $label ) . '</option>';
				$options .= $option;
			}
		}
		echo '<select id="plugin" name="dianxiaomi_option_name[plugin]" class="dianxiaomi_dropdown">';
		echo wp_kses(
			$options,
			array(
				'option' => array(
					'value'    => true,
					'selected' => true,
				),
			)
		);
		echo '</select>';
	}

	public function custom_domain_callback(): void {
		$custom_domain = isset( $this->options['custom_domain'] ) && is_string( $this->options['custom_domain'] ) ? $this->options['custom_domain'] : 'https://t.17track.net/en#nums=';
		printf(
			'<input type="text" id="custom_domain" name="dianxiaomi_option_name[custom_domain]" value="%s" style="width:100%%">',
			esc_attr( $custom_domain )
		);
	}

	public function track_message_callback(): void {
		$track_message_1 = isset( $this->options['track_message_1'] ) && is_string( $this->options['track_message_1'] ) ? $this->options['track_message_1'] : 'Your order was shipped via ';
		$track_message_2 = isset( $this->options['track_message_2'] ) && is_string( $this->options['track_message_2'] ) ? $this->options['track_message_2'] : 'Tracking number is ';
		printf(
			'<input type="text" id="track_message_1" name="dianxiaomi_option_name[track_message_1]" value="%s" style="width:100%%">',
			esc_attr( $track_message_1 )
		);
		echo '<br/>';
		printf(
			'<input type="text" id="track_message_2" name="dianxiaomi_option_name[track_message_2]" value="%s" style="width:100%%">',
			esc_attr( $track_message_2 )
		);
		echo '<br/><br/><b>Demo:</b>';
		printf(
			'<div id="track_message_demo_1" style="width:100%%"></div>'
		);
	}

	public function track_button_callback(): void {
		printf(
			'<label><input type="checkbox" id="use_track_button" name="dianxiaomi_option_name[use_track_button]" %s>Use Track Button</label>',
			! empty( $this->options['use_track_button'] ) ? 'checked="checked"' : ''
		);
	}
}

if ( is_admin() ) {
	$dianxiaomi_settings = new Dianxiaomi_Settings();
}
