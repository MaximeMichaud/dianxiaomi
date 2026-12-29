<?php
/**
 * Main Dianxiaomi class.
 *
 * @package Dianxiaomi
 */

declare(strict_types=1);

use Dianxiaomi\Interfaces\Subscriber_Interface;

final class Dianxiaomi implements Subscriber_Interface {
	protected static ?Dianxiaomi $_instance = null;

	/** @var Dianxiaomi_API API instance */
	public Dianxiaomi_API $api;

	/** @var array<string, mixed> Dianxiaomi fields configuration */
	public array $dianxiaomi_fields;

	/** @var string Plugin identifier */
	public string $plugin = '';

	/** @var bool Whether to use track button */
	public bool $use_track_button = false;

	/** @var string Custom domain for tracking */
	public string $custom_domain = '';

	/** @var array<int, string> Available couriers */
	public array $couriers = array();

	/**
	 * Singleton instance method.
	 */
	public static function instance(): Dianxiaomi {
		if ( is_null( self::$_instance ) ) {
			self::$_instance = new self();
		}
		return self::$_instance;
	}

	/**
	 * Constructor: Initialize the plugin.
	 */
	public function __construct() {
		$this->includes();
		$this->api = new Dianxiaomi_API();
		$this->initialize_options();
	}

	/**
	 * Include necessary files.
	 */
	private function includes(): void {
		include_once 'dianxiaomi-fields.php';
		// include_once skips the file on a later instance, so the local variable is gone.
		if ( isset( $dianxiaomi_fields ) && is_array( $dianxiaomi_fields ) ) {
			$GLOBALS['dianxiaomi_fields'] = $dianxiaomi_fields;
		}
		$stored_fields = $GLOBALS['dianxiaomi_fields'] ?? array();
		/** @var array<string, mixed> $fields_array */
		$fields_array            = is_array( $stored_fields ) ? $stored_fields : array();
		$this->dianxiaomi_fields = $fields_array;

		include_once 'class-dianxiaomi-api.php';
		include_once 'class-dianxiaomi-settings.php';
	}

	/**
	 * Load and set options.
	 */
	private function initialize_options(): void {
		$options = get_option( 'dianxiaomi_option_name' );
		if ( is_array( $options ) ) {
			$this->plugin           = isset( $options['plugin'] ) && is_string( $options['plugin'] ) ? $options['plugin'] : '';
			$this->use_track_button = ! empty( $options['use_track_button'] );
			$this->custom_domain    = isset( $options['custom_domain'] ) && is_string( $options['custom_domain'] ) ? $options['custom_domain'] : '';
			// The tracking number is appended to this prefix. A bare host needs a slash first.
			if ( preg_match( '#^(?:[a-z][a-z0-9+.-]*:)?(?://)?[^/?\#]+$#i', $this->custom_domain ) === 1 ) {
				$this->custom_domain .= '/';
			}

			// Handle couriers as string (comma-separated) or array.
			$couriers = $options['couriers'] ?? array();
			if ( is_string( $couriers ) ) {
				// array_filter() keeps the original keys. A hole makes wp_json_encode() emit an object, and admin.js then cannot read the list.
				$this->couriers = array_values( array_filter( array_map( 'trim', explode( ',', $couriers ) ) ) );
			} elseif ( is_array( $couriers ) ) {
				$this->couriers = array_values( array_filter( $couriers, 'is_string' ) );
			} else {
				$this->couriers = array();
			}
		}

		// Settings are optional on a fresh install. The meta box and tracking hooks still have to run.
		$this->register_hooks();
	}

	/**
	 * Get subscribed events for the Event Manager.
	 *
	 * @return array<string, string|array<int, int|string>>
	 */
	public static function get_subscribed_events(): array {
		return array(
			'admin_print_scripts'              => 'library_scripts',
			'in_admin_footer'                  => 'include_footer_script',
			'admin_print_styles'               => 'admin_styles',
			'add_meta_boxes'                   => 'add_meta_box',
			'woocommerce_process_shop_order_meta' => array( 'save_meta_box', 0, 2 ),
			'plugins_loaded'                   => 'load_plugin_textdomain',
			'wp_loaded'                        => array( 'restore_rewrite_rules', 20 ),
			'woocommerce_view_order'           => 'display_tracking_info',
			'woocommerce_email_before_order_table' => array( 'email_display', 10, 3 ),
			'show_user_profile'                    => 'add_api_key_field',
			'edit_user_profile'                    => 'add_api_key_field',
			'personal_options_update'              => 'generate_api_key',
			'edit_user_profile_update'             => 'generate_api_key',
			'woocommerce_rest_prepare_shop_order_object' => array( 'filter_rest_order_response', 10, 1 ),
			'woocommerce_rest_prepare_shop_order'        => array( 'filter_rest_order_response', 10, 1 ),
		);
	}

	/**
	 * Register hooks using Event Manager.
	 *
	 * @deprecated 1.41 Use Event_Manager::add_subscriber() instead.
	 */
	private function register_hooks(): void {
		$event_manager = new \Dianxiaomi\EventManagement\Event_Manager();
		$event_manager->add_subscriber( $this );
	}

	/**
	 * Load plugin textdomain for translations.
	 */
	public function load_plugin_textdomain(): void {
		load_plugin_textdomain( 'dianxiaomi', false, dirname( plugin_basename( __FILE__ ) ) . '/languages/' );
	}

	/**
	 * Rebuild the stored rewrite rules when they do not have the API routes yet.
	 *
	 * WordPress does not rebuild them on activation, on any site of a network, or after an update. The API would answer 404.
	 */
	public function restore_rewrite_rules(): void {
		global $wp_rewrite;

		// WP-CLI can skip the theme or other plugins, whose rules would then be lost.
		if ( ! $wp_rewrite instanceof WP_Rewrite || wp_installing() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}

		$routes = array_filter( $wp_rewrite->extra_rules_top, static fn( mixed $query ): bool => is_string( $query ) && str_contains( $query, 'dianxiaomi-api-route=' ) );
		$rules  = get_option( 'rewrite_rules' );
		// Without stored rules, permalinks are plain or WordPress is about to rebuild them.
		if ( ! is_array( $rules ) || array() === $rules || array() === array_diff_key( $routes, $rules ) || false !== get_transient( 'dianxiaomi_rewrite_rules_blocked' ) ) {
			return;
		}

		flush_rewrite_rules( false );

		// Another plugin can strip the routes. Do not rebuild everything on each request.
		$rebuilt = get_option( 'rewrite_rules' );
		if ( ! is_array( $rebuilt ) || array() !== array_diff_key( $routes, $rebuilt ) ) {
			set_transient( 'dianxiaomi_rewrite_rules_blocked', 1, DAY_IN_SECONDS );
		}
	}

	/**
	 * Check if current screen is a WooCommerce order page.
	 *
	 * @return bool True if on order edit screen.
	 */
	private function is_order_screen(): bool {
		$screen = get_current_screen();
		if ( null === $screen ) {
			return false;
		}
		// Legacy (shop_order) and HPOS screens. WooCommerce uses the admin_page_ prefix for roles that do not see its menu.
		return in_array( $screen->id, array( 'shop_order', 'woocommerce_page_wc-orders', 'admin_page_wc-orders' ), true );
	}

	/**
	 * Enqueue admin styles for order pages only.
	 */
	public function admin_styles(): void {
		if ( ! $this->is_order_screen() ) {
			return;
		}
		$version = DIANXIAOMI_VERSION;
		// Use WooCommerce's SelectWoo/Select2 styles (already bundled).
		wp_enqueue_style( 'select2' );
		wp_enqueue_style( 'dianxiaomi_styles', plugin_dir_url( __FILE__ ) . 'assets/css/admin.css', array(), $version );
	}

	/**
	 * Enqueue scripts for order pages only.
	 */
	public function library_scripts(): void {
		if ( ! $this->is_order_screen() ) {
			return;
		}
		$version = DIANXIAOMI_VERSION;
		// Use WooCommerce's SelectWoo (already bundled).
		wp_enqueue_script( 'selectWoo' );
		wp_enqueue_script( 'dianxiaomi_script_util', plugin_dir_url( __FILE__ ) . 'assets/js/util.js', array(), $version, true );
		wp_enqueue_script( 'dianxiaomi_script_couriers', plugin_dir_url( __FILE__ ) . 'assets/js/couriers.js', array(), $version, true );
		wp_enqueue_script( 'dianxiaomi_script_admin', plugin_dir_url( __FILE__ ) . 'assets/js/admin.js', array( 'selectWoo' ), $version, true );
	}

	/**
	 * Enqueue footer scripts for order pages only.
	 */
	public function include_footer_script(): void {
		if ( ! $this->is_order_screen() ) {
			return;
		}
		$version = DIANXIAOMI_VERSION;
		wp_enqueue_script( 'dianxiaomi_script_footer', plugin_dir_url( __FILE__ ) . 'assets/js/footer.js', array(), $version, true );
	}

	/**
	 * Add a meta box for shipment info on the order page.
	 */
	public function add_meta_box(): void {
		add_meta_box( 'woocommerce-dianxiaomi', __( 'Dianxiaomi', 'wc_dianxiaomi' ), array( $this, 'meta_box' ), wc_get_page_screen_id( 'shop-order' ), 'side', 'high' );
	}

	/**
	 * Display the meta box for shipment info on the order page.
	 *
	 * @param WP_Post|WC_Order|null $post_or_order Post (classic) or order (HPOS) supplied by the editor.
	 */
	public function meta_box( WP_Post|WC_Order|null $post_or_order = null ): void {
		global $post;
		// Keep the global post fallback for callers using the classic callback directly.
		$post_or_order = $post_or_order ?? $post;
		$order         = $post_or_order instanceof WC_Order ? $post_or_order : ( $post_or_order instanceof WP_Post ? wc_get_order( $post_or_order->ID ) : false );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$selected_provider = $order->get_meta( '_dianxiaomi_tracking_provider', true );

		// Security nonce for save_meta_box().
		wp_nonce_field( 'dianxiaomi_save_meta_box', 'dianxiaomi_nonce' );

		echo '<div id="dianxiaomi_wrapper">';
		// Carriers are added by admin.js. The empty option stops the browser from choosing the first one. Keep the settings link outside the select, once.
		echo '<p class="form-field"><label for="dianxiaomi_tracking_provider">' . esc_html__( 'Carrier:', 'wc_dianxiaomi' ) . '</label><br/><select id="dianxiaomi_tracking_provider" name="dianxiaomi_tracking_provider" class="wc-enhanced-select" style="width:100%" data-placeholder="' . esc_attr__( 'Select a carrier', 'wc_dianxiaomi' ) . '" data-allow_clear="true"><option value=""></option></select>';
		echo '<br><a href="options-general.php?page=dianxiaomi-setting-admin">' . esc_html__( 'Update carrier list', 'wc_dianxiaomi' ) . '</a>';
		$provider_value = is_string( $selected_provider ) ? $selected_provider : '';
		echo '<input type="hidden" id="dianxiaomi_tracking_provider_hidden" value="' . esc_attr( $provider_value ) . '" name="dianxiaomi_original[dianxiaomi_tracking_provider]"/>';
		$couriers_json = wp_json_encode( $this->couriers );
		echo '<input type="hidden" id="dianxiaomi_couriers_selected" value="' . esc_attr( $couriers_json !== false ? $couriers_json : '[]' ) . '"/>';

		foreach ( $this->dianxiaomi_fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$field_id          = isset( $field['id'] ) && is_string( $field['id'] ) ? $field['id'] : '';
			$field_type        = isset( $field['type'] ) && is_string( $field['type'] ) ? $field['type'] : '';
			$field_label       = isset( $field['label'] ) && is_string( $field['label'] ) ? $field['label'] : '';
			$field_placeholder = isset( $field['placeholder'] ) && is_string( $field['placeholder'] ) ? $field['placeholder'] : '';
			$field_description = isset( $field['description'] ) && is_string( $field['description'] ) ? $field['description'] : '';
			$field_class       = isset( $field['class'] ) && is_string( $field['class'] ) ? $field['class'] : '';

			$meta_value = $order->get_meta( '_' . $field_id, true );
			if ( $field_type === 'date' ) {
				$date_value = is_numeric( $meta_value ) ? (int) $meta_value : null;
				$value      = $date_value ? dianxiaomi_wpdate( 'Y-m-d', $date_value ) : '';
			} else {
				// The browser drops line breaks from a text input. Remove them here so both copies match on save.
				$value = is_string( $meta_value ) ? str_replace( array( "\r", "\n" ), '', $meta_value ) : '';
			}
			woocommerce_wp_text_input(
				array(
					'id'          => $field_id,
					'label'       => esc_html( $field_label ),
					'placeholder' => $field_placeholder,
					'description' => $field_description,
					'class'       => $field_class,
					'value'       => $value,
				)
			);
			echo '<input type="hidden" name="dianxiaomi_original[' . esc_attr( $field_id ) . ']" value="' . esc_attr( $value ) . '"/>';
		}
		echo '</div>'; // End of dianxiaomi_wrapper
	}

	/**
	 * Order Downloads Save.
	 *
	 * Function for processing and storing all order downloads.
	 *
	 * @param int              $post_id Order/Post ID.
	 * @param WP_Post|WC_Order $post    Post object (legacy) or Order object (HPOS).
	 */
	public function save_meta_box( int $post_id, object $post ): void {
		// Vérifier le nonce pour la sécurité
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified below, sanitized on next line.
		$nonce_raw        = isset( $_POST['dianxiaomi_nonce'] ) ? wp_unslash( $_POST['dianxiaomi_nonce'] ) : '';
		$dianxiaomi_nonce = is_string( $nonce_raw ) ? sanitize_text_field( $nonce_raw ) : '';
		if ( ! $dianxiaomi_nonce || ! wp_verify_nonce( $dianxiaomi_nonce, 'dianxiaomi_save_meta_box' ) ) {
			return;
		}

		// HPOS compatible: get order object (works for both WP_Post and WC_Order).
		$order = $post instanceof WC_Order ? $post : wc_get_order( $post_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		if ( isset( $_POST['dianxiaomi_tracking_number'] ) ) {
			// Values shown when the page was opened. A field left alone keeps what the API or a colleague stored since then.
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared, never stored.
			$original_raw = isset( $_POST['dianxiaomi_original'] ) ? wp_unslash( $_POST['dianxiaomi_original'] ) : array();
			$original     = is_array( $original_raw ) ? $original_raw : array();
			$changed      = false;

			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized on next line.
			$provider_raw      = isset( $_POST['dianxiaomi_tracking_provider'] ) ? wp_unslash( $_POST['dianxiaomi_tracking_provider'] ) : '';
			$tracking_provider = is_string( $provider_raw ) ? sanitize_text_field( $provider_raw ) : '';
			$original_provider = $original['dianxiaomi_tracking_provider'] ?? null;
			$provider_changed  = $original_provider !== $provider_raw;
			$provider_stale    = ! $provider_changed && $order->get_meta( '_dianxiaomi_tracking_provider' ) !== $original_provider;
			if ( $provider_changed ) {
				$order->update_meta_data( '_dianxiaomi_tracking_provider', $tracking_provider );
				$changed = true;
			}

			foreach ( $this->dianxiaomi_fields as $field ) {
				if ( ! is_array( $field ) ) {
					continue;
				}
				$field_id   = isset( $field['id'] ) && is_string( $field['id'] ) ? $field['id'] : '';
				$field_type = isset( $field['type'] ) && is_string( $field['type'] ) ? $field['type'] : '';
				if ( $field_id === '' ) {
					continue;
				}
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized below.
				$raw_value = isset( $_POST[ $field_id ] ) ? wp_unslash( $_POST[ $field_id ] ) : '';
				$untouched = ( $original[ $field_id ] ?? null ) === $raw_value;
				// The name and the required fields describe the submitted carrier, so they follow it.
				if ( in_array( $field_id, array( 'dianxiaomi_tracking_provider_name', 'dianxiaomi_tracking_required_fields' ), true ) ) {
					$untouched = ! $provider_changed && ( $provider_stale || $untouched );
				}
				if ( $untouched ) {
					continue;
				}
				$field_value = is_string( $raw_value ) ? sanitize_text_field( $raw_value ) : '';
				if ( $field_type === 'date' ) {
					// Midnight in the site timezone, so the admin date field round-trips.
					$parsed      = $field_value !== '' ? date_create_immutable( $field_value, wp_timezone() ) : false;
					$field_value = $parsed instanceof \DateTimeImmutable ? (string) $parsed->getTimestamp() : '';
				}
				$order->update_meta_data( '_' . $field_id, sanitize_text_field( $field_value ) );
				$changed = true;
			}

			if ( $changed ) {
				// HPOS: save all meta changes at once (more efficient).
				$order->save();
			}
		}
	}

	/**
	 * Display the API key info for a user.
	 *
	 * @param WP_User $user
	 */
	public function add_api_key_field( WP_User $user ): void {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_user', $user->ID ) ) {
			return;
		}

		echo '<h3>Dianxiaomi</h3>';
		echo '<table class="form-table">';
		echo '<tbody>';
		echo '<tr>';
		echo '<th><label>' . esc_html__( 'Dianxiaomi\'s WordPress API Keys', 'dianxiaomi' ) . '</label></th>';
		echo '<td>';
		$keys_raw = get_user_meta( $user->ID, 'dianxiaomi_wp_api_key', false );
		$keys_arr = is_array( $keys_raw ) ? $keys_raw : array();
		/** @var string[] $keys */
		$keys = array_filter( array_map( static fn( mixed $k ): string => is_string( $k ) ? $k : '', $keys_arr ) );
		if ( count( $keys ) > 0 ) {
			foreach ( $keys as $i => $key ) {
				echo '<code>' . esc_html( $key ) . '</code> ';
				echo '<label><input name="dianxiaomi_wp_revoke_keys[]" type="checkbox" value="' . esc_attr( $key ) . '" /> ';
				echo esc_html__( 'Revoke', 'dianxiaomi' ) . '</label><br />';
			}
		} else {
			echo '<p>' . esc_html__( 'No API keys.', 'dianxiaomi' ) . '</p>';
		}
		echo '<br /><label><input name="dianxiaomi_wp_generate_api_key" type="checkbox" value="1" /> ';
		echo esc_html__( 'Generate new API Key', 'dianxiaomi' ) . '</label>';
		wp_nonce_field( 'dianxiaomi_generate_api_key', 'dianxiaomi_nonce' );
		echo '</td>';
		echo '</tr>';
		echo '</tbody>';
		echo '</table>';
	}

	/**
	 * Generate and save (or delete) the API keys for a user.
	 *
	 * @param int $user_id
	 */
	public function generate_api_key( int $user_id ): void {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}
		// Vérifier le nonce pour la sécurité
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified below, sanitized on next line.
		$nonce_raw        = isset( $_POST['dianxiaomi_nonce'] ) ? wp_unslash( $_POST['dianxiaomi_nonce'] ) : '';
		$dianxiaomi_nonce = is_string( $nonce_raw ) ? sanitize_text_field( $nonce_raw ) : '';
		if ( ! $dianxiaomi_nonce || ! wp_verify_nonce( $dianxiaomi_nonce, 'dianxiaomi_generate_api_key' ) ) {
			return;
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified above.
		if ( isset( $_POST['dianxiaomi_wp_revoke_keys'] ) && is_array( $_POST['dianxiaomi_wp_revoke_keys'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each value sanitized in the loop below.
			$raw_keys = wp_unslash( $_POST['dianxiaomi_wp_revoke_keys'] );
			foreach ( (array) $raw_keys as $key_to_revoke ) {
				if ( is_string( $key_to_revoke ) ) {
					$sanitized_key = sanitize_text_field( $key_to_revoke );
					delete_user_meta( $user_id, 'dianxiaomi_wp_api_key', $sanitized_key );
					wp_cache_delete( 'dianxiaomi_user_' . md5( $sanitized_key ) );
				}
			}
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified above.
		if ( isset( $_POST['dianxiaomi_wp_generate_api_key'] ) ) {
			$api_key = 'ck_' . bin2hex( random_bytes( 20 ) );
			add_user_meta( $user_id, 'dianxiaomi_wp_api_key', $api_key );
		}
	}

	/**
	 * Filter excluded products from WooCommerce REST API order responses.
	 *
	 * @param WP_REST_Response $response The response object.
	 *
	 * @return WP_REST_Response Filtered response.
	 */
	public function filter_rest_order_response( WP_REST_Response $response ): WP_REST_Response {
		$options = get_option( 'dianxiaomi_option_name' );

		if ( ! is_array( $options ) || empty( $options['exclude_from_wc_rest_api'] ) ) {
			return $response;
		}

		$excluded = isset( $options['excluded_products'] ) && is_array( $options['excluded_products'] )
			? array_map( static fn( mixed $id ): int => is_numeric( $id ) ? (int) $id : 0, $options['excluded_products'] )
			: array();

		if ( count( $excluded ) === 0 ) {
			return $response;
		}

		/** @var array<string, mixed> $data */
		$data = $response->get_data();
		if ( ! isset( $data['line_items'] ) || ! is_array( $data['line_items'] ) ) {
			return $response;
		}

		$filtered_items = array();
		foreach ( $data['line_items'] as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$product_id = isset( $item['product_id'] ) && is_numeric( $item['product_id'] ) ? (int) $item['product_id'] : 0;
			if ( 0 === $product_id && isset( $item['id'] ) && is_numeric( $item['id'] ) ) {
				// WooCommerce reports 0 for a deleted product. The order item still stores its ID.
				$stored_id  = wc_get_order_item_meta( (int) $item['id'], '_product_id' );
				$product_id = is_numeric( $stored_id ) ? (int) $stored_id : 0;
			}
			if ( in_array( $product_id, $excluded, true ) ) {
				continue;
			}
			$filtered_items[] = $item;
		}

		$data['line_items'] = $filtered_items;
		$response->set_data( $data );

		return $response;
	}

	/**
	 * Display Shipment info in the frontend (order view/tracking page).
	 *
	 * @param int  $order_id
	 * @param bool $for_email
	 */
	public function display_tracking_info( int $order_id, bool $for_email = false, bool $plain_text = false ): void {
		if ( $this->plugin === 'dianxiaomi' ) {
			$this->display_order_dianxiaomi( $order_id, $for_email, $plain_text );
		} elseif ( $this->plugin === 'wc-shipment-tracking' ) {
			$this->display_order_wc_shipment_tracking( $order_id, $for_email );
		}
	}

	private function display_order_dianxiaomi( int $order_id, bool $for_email, bool $plain_text = false ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$date_format = __( 'l jS F Y', 'wc_shipment_tracking' );
		if ( 'l jS F Y' === $date_format && ! str_starts_with( determine_locale(), 'en' ) ) {
			// "S" always prints an English ordinal suffix.
			$date_format = wc_date_format();
		}

		$values        = array();
		$field_aliases = array();
		foreach ( $this->dianxiaomi_fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$field_id   = isset( $field['id'] ) && is_string( $field['id'] ) ? $field['id'] : '';
			$field_type = isset( $field['type'] ) && is_string( $field['type'] ) ? $field['type'] : '';
			$field_key  = isset( $field['key'] ) && is_string( $field['key'] ) ? $field['key'] : '';
			if ( $field_id === '' ) {
				continue;
			}
			$field_aliases[ $field_id ] = $field_id;
			if ( $field_key !== '' ) {
				$field_aliases[ $field_key ] = $field_id;
			}
			$meta_value = $order->get_meta( '_' . $field_id );
			$meta_str   = is_string( $meta_value ) ? $meta_value : ( is_numeric( $meta_value ) ? (string) $meta_value : '' );
			if ( $field_type === 'date' && $meta_str !== '' ) {
				// Numeric meta is a unix timestamp. date_i18n() would shift midnight east of UTC to the previous day.
				$timestamp            = is_numeric( $meta_str ) ? (int) $meta_str : strtotime( $meta_str );
				$values[ $field_id ] = is_int( $timestamp ) && $timestamp > 0 ? dianxiaomi_wpdate( $date_format, $timestamp ) : '';
			} else {
				$values[ $field_id ] = $meta_str;
			}
		}

		$tracking_provider_meta = $order->get_meta( '_dianxiaomi_tracking_provider' );
		$tracking_number_meta   = $order->get_meta( '_dianxiaomi_tracking_number' );
		$provider_name_meta     = $order->get_meta( '_dianxiaomi_tracking_provider_name' );

		$dianxiaomi_tracking_provider      = is_string( $tracking_provider_meta ) ? $tracking_provider_meta : '';
		$dianxiaomi_tracking_number        = is_string( $tracking_number_meta ) ? $tracking_number_meta : '';
		$dianxiaomi_tracking_provider_name = is_string( $provider_name_meta ) ? $provider_name_meta : '';
		if ( '' === $dianxiaomi_tracking_provider_name ) {
			$dianxiaomi_tracking_provider_name = dianxiaomi_courier_name( $dianxiaomi_tracking_provider );
		}

		if ( $dianxiaomi_tracking_provider === '' || $dianxiaomi_tracking_number === '' ) {
			return;
		}

		$options         = get_option( 'dianxiaomi_option_name' );
		$track_message_1 = is_array( $options ) && isset( $options['track_message_1'] ) && is_string( $options['track_message_1'] ) ? $options['track_message_1'] : 'Your order was shipped via ';
		$track_message_2 = is_array( $options ) && isset( $options['track_message_2'] ) && is_string( $options['track_message_2'] ) ? $options['track_message_2'] : 'Tracking number is ';

		$required_fields_values = array();
		$required_fields_meta   = $order->get_meta( '_dianxiaomi_tracking_required_fields' );
		$required_fields_str    = is_string( $required_fields_meta ) ? $required_fields_meta : '';
		if ( $required_fields_str !== '' ) {
			$provider_required_fields = explode( ',', $required_fields_str );

			foreach ( $provider_required_fields as $field ) {
				$field    = trim( $field );
				$value_id = $field_aliases[ $field ] ?? '';
				if ( $value_id !== '' && isset( $values[ $value_id ] ) && is_string( $values[ $value_id ] ) && $values[ $value_id ] !== '' ) {
					$required_fields_values[] = $values[ $value_id ];
				}
			}
		}

		$required_fields_msg = ! empty( $required_fields_values ) ? ' (' . join( ', ', $required_fields_values ) . ')' : '';
		// The Track button already appends these values. The number link is the only URL in emails and when the button is off.
		$linked_number = $dianxiaomi_tracking_number;
		if ( count( $required_fields_values ) > 0 ) {
			$linked_number .= ':' . join( ':', $required_fields_values );
		}

		if ( $plain_text ) {
			$text = $track_message_1 . $dianxiaomi_tracking_provider_name . "\n" . $track_message_2 . $dianxiaomi_tracking_number . $required_fields_msg . "\n";
			$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' );
			// WooCommerce strips tags from the whole body before it decodes entities. A bare "<" would take the following text with it.
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain-text email body; markup is stripped above.
			echo str_replace( '<', '&lt;', $text ) . "\n\n";
			return;
		}

		$custom_domain = $this->custom_domain !== '' ? $this->custom_domain : 'https://t.17track.net/en#nums=';
		if ( preg_match( '#^[a-z][a-z0-9+.-]*://#i', $custom_domain ) !== 1 ) {
			// An email has no page scheme to inherit.
			$custom_domain = ( $for_email ? 'https:' : '' ) . '//' . ltrim( $custom_domain, '/' );
		}
		$tracking_url = $custom_domain . $this->encode_tracking_value( $linked_number );

		echo esc_html( $track_message_1 ) . esc_html( $dianxiaomi_tracking_provider_name ) . '<br/>' . esc_html( $track_message_2 ) . '<a target="_blank" href="' . esc_url( $tracking_url ) . '">' . esc_html( $dianxiaomi_tracking_number ) . '</a>' . esc_html( $required_fields_msg );

		if ( ! $for_email && $this->use_track_button ) {
			$this->display_track_button( $dianxiaomi_tracking_provider, $dianxiaomi_tracking_number, $required_fields_values, $custom_domain );
		}
	}

	private function display_order_wc_shipment_tracking( int $order_id, bool $for_email ): void {
		if ( $for_email || ! $this->use_track_button ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		// Official Shipment Tracking stores a list. The legacy string is the fallback.
		if ( $this->display_wc_shipment_tracking_items( $order ) ) {
			return;
		}

		$tracking_meta   = $order->get_meta( '_tracking_number', true );
		$tracking        = is_string( $tracking_meta ) ? $tracking_meta : '';
		if ( $tracking === '' ) {
			return;
		}
		$sharp           = strpos( $tracking, '#' );
		$colon           = strpos( $tracking, ':' );
		$required_fields = array();
		if ( $sharp !== false && $colon !== false && $sharp >= $colon ) {
			return;
		} elseif ( $sharp === false && $colon !== false ) {
			return;
		} elseif ( $sharp !== false ) {
			$tracking_provider = substr( $tracking, 0, $sharp );
			if ( $colon !== false ) {
				$tracking_number = substr( $tracking, $sharp + 1, $colon - $sharp - 1 );
				$after           = substr( $tracking, $colon + 1 );
				$required_fields = $after === '' ? array() : explode( ':', $after );
			} else {
				$tracking_number = substr( $tracking, $sharp + 1 );
			}
		} else {
			$tracking_provider = '';
			$tracking_number   = $tracking;
		}
		if ( $tracking_number !== '' ) {
			$custom_domain = $this->custom_domain !== '' ? $this->custom_domain : 'https://t.17track.net/en#nums=';
			$this->display_track_button( $tracking_provider, $tracking_number, $required_fields, $custom_domain );
		}
	}

	/**
	 * Show one track button per official Shipment Tracking item.
	 *
	 * @param WC_Order $order Order that may store `_wc_shipment_tracking_items`.
	 * @return bool True when at least one number was shown.
	 */
	private function display_wc_shipment_tracking_items( WC_Order $order ): bool {
		$items = $order->get_meta( '_wc_shipment_tracking_items', true );
		if ( ! is_array( $items ) ) {
			return false;
		}

		$shown = false;
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$number_raw = $item['tracking_number'] ?? null;
			$number     = is_string( $number_raw ) ? trim( $number_raw ) : '';
			if ( $number === '' ) {
				continue;
			}
			$provider_raw  = $item['tracking_provider'] ?? null;
			$custom_raw    = $item['custom_tracking_provider'] ?? null;
			$provider      = is_string( $provider_raw ) && $provider_raw !== '' ? $provider_raw : '';
			if ( $provider === '' && is_string( $custom_raw ) ) {
				$provider = $custom_raw;
			}
			$custom_domain = $this->custom_domain !== '' ? $this->custom_domain : 'https://t.17track.net/en#nums=';
			$this->display_track_button( $provider, $number, array(), $custom_domain );
			$shown = true;
		}

		return $shown;
	}

	/**
	 * Display shipment info in customer emails.
	 *
	 * @access public
	 */
	public function email_display( WC_Order $order, bool $sent_to_admin = false, bool $plain_text = false ): void {
		// WooCommerce 10.7 gives its sample order the ID 12345, which can belong to a real order.
		if ( (bool) apply_filters( 'woocommerce_is_email_preview', false ) ) {
			return;
		}
		$this->display_tracking_info( $order->get_id(), true, $plain_text );
	}

	/**
	 * Display tracking button with provider info.
	 *
	 * @param string             $tracking_provider      Tracking provider slug.
	 * @param string             $tracking_number        Tracking number.
	 * @param array<int, string> $required_fields_values Additional required field values.
	 * @param string             $custom_domain          Tracking URL prefix.
	 */
	private function display_track_button( string $tracking_provider, string $tracking_number, array $required_fields_values, string $custom_domain ): void {
		$js = '(function(e,t,n){})(document,"script","trackdog-jssdk")';

		$handle = 'dianxiaomi-trackdog';
		wp_register_script( $handle, '', array(), DIANXIAOMI_VERSION, true );
		wp_enqueue_script( $handle );
		wp_add_inline_script( $handle, $js );

		if ( count( $required_fields_values ) ) {
			$tracking_number = $tracking_number . ':' . join( ':', $required_fields_values );
		}

		$this->display_track_button_html( $custom_domain, $tracking_number, $tracking_provider );

		echo '<br><br>';
	}


	/**
	 * Encode a tracking number and its courier fields for the tracking URL.
	 *
	 * Colons separate courier fields and commas separate numbers, so both stay readable by the tracker.
	 *
	 * @param string $value Tracking number, with its courier fields if any.
	 */
	private function encode_tracking_value( string $value ): string {
		return str_replace( array( '%2C', '%2F', '%3A' ), array( ',', '/', ':' ), rawurlencode( $value ) );
	}

	private function display_track_button_html( string $custom_domain, string $tracking_number, string $tracking_provider ): void {
		$css = '<style>.tracking-widget .btn{position:relative; border-radius: 4px;text-decoration: none !important; border:2px solid #1e88e5;text-align:left;background-color:#1e88e5;color:#fff !important;font-family: "Helvetica Neue",Helvetica,Arial,sans-serif;} .tracking-widget .btn:hover{border-color: #1c95ff;background-color: #1c95ff;} .tracking-widget .btn span{font-size: 16px;vertical-align: middle;}.tracking-widget .btn.a:focus,.tracking-widget .btn.a:hover{border-color:#1c95ff;background-color:#1c95ff;}.tracking-widget .btn.a{padding:10px 6px 12px;border-radius:4px;outline:0} .tracking-widget .btn.a{background-color:transparent}.tracking-widget .btn.a:active,.tracking-widget .btn.a:hover{outline:0}.tracking-widget,.tracking-widget *,.tracking-widget :after,.tracking-widget :before{box-sizing:border-box}.tracking-widget .fluid-input-wrapper{display:block;overflow:hidden}.-has-tracking-number .fluid-input-wrapper{float:left}.tracking-widget input{padding:2px 6px 3px;width:100%}.tracking-widget .btn{float:right;padding:4px 10px 3px 36px;margin-left:7px}.tracking-widget .-has-tracking-number .btn,.tracking-widget .-hidden-tracking-number .btn{float:none}.tracking-widget .text-large{font-size:17.5px;padding:10px 6px 12px}.tracking-widget .btn-large{font-size:17.5px;padding:10px 20px 12px 58px}.tracking-widget .text-small{padding:2px 6px 3px;font-size:12px}.tracking-widget .btn-small{padding:2px 10px 3px 32px;font-size:12px}.icon-trackdog{left:9px;top:7px;width:17px;height:19px}.tracking-widget .btn-small .icon-trackdog{left:9px;top:7px;height:19px;width:16px}.icon-trackdog,.icon-trackdog.-large{height:28px;width:24px}.tracking-widget .btn-large .icon-trackdog{left:20px;top:7px;height:28px;width:24px}.ie9 .tracking-widget .btn-small .icon-trackdog{top:0}.-hidden-tracking-number .btn{margin-left:0}.tracking-widget+.tracking-widget{margin-top:20px}.icon-trackdog{position:absolute;display:inline-block;background-repeat:no-repeat;background-position:0 0}.tracking-widget .icon-trackdog{height:21px}.tracking-copyright{font-size:12px;padding:3px 3px 0;text-align:left}.tracking-preset{line-height:28px}.tracking-preset.large{line-height:47px}.tracking-preset.small{font-size:14px;line-height:24px} .tracking-widget .btn{padding: 1px 20px;}</style>';

		// The stylesheet is static. wp_kses_post() drops style tags and prints the CSS as text.
		echo wp_kses(
			$css,
			array(
				'style' => array(),
			)
		);

		// The text link and the button use the same prefix plus the tracking number.
		$go_url = $custom_domain . $this->encode_tracking_value( $tracking_number );
		if ( str_contains( $custom_domain, '17track' ) ) {
			$go_url .= '&pf=wc_d&pf_c=' . rawurlencode( $tracking_provider );
		}

		if ( preg_match( '#^(?:[a-z][a-z0-9+.-]*:)?//#i', $go_url ) !== 1 ) {
			$go_url = '//' . ltrim( $go_url, '/' );
		}

		// Show track button. wp_kses_post() would read the host before a colon as a URL scheme and drop it.
		echo '<div class="tracking-widget"><div class="tracking-widget -has-tracking-number"><a class="btn" href="' . esc_url( $go_url ) . '" target="_blank"><span class="btn_text">' . esc_html__( 'Track', 'wc_dianxiaomi' ) . '</span></a></div></div>';
	}
}
