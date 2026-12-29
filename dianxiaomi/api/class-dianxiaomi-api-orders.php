<?php
/**
 * Dianxiaomi API Orders Class.
 *
 * Handles requests to the /orders endpoint
 *
 * @author      Dianxiaomi
 *
 * @category    API
 * @package     Dianxiaomi/API
 *
 * @since       1.10
 * @version     1.30
 */

/**
 * Alex 02/03/2024
 * 1. Déclarations de type : Ajout de déclarations de type strictes pour les paramètres et les valeurs de retour dans toutes les méthodes.
 * 2. Gestion des erreurs : Utilisation de l'objet WP_Error pour gérer les erreurs de manière cohérente à travers les méthodes.
 * Cela permet de retourner des messages d'erreur explicites et de gérer les cas d'erreur de manière uniforme.
 * 3. Compatibilité avec WooCommerce : Ajout d'une méthode pour récupérer la version de WooCommerce installée .
 * 4. Améliorations de la logique : Simplification et clarification de la logique dans les méthodes, notamment en utilisant l'opérateur de coalescence nulle (??) pour gérer les valeurs non définies et en optimisant les structures conditionnelles.
 * 5. Documentation : Mise à jour des commentaires et de la documentation inline pour refléter les changements.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
} // Exit if accessed directly
/**
 * @since 1.10
 */
final class Dianxiaomi_API_Orders extends Dianxiaomi_API_Resource {
	/** @var string the route base */
	protected string $base = '/orders';

	// Compteur de requêtes
	private static int $request_count = 0;

	/**
	 * Register the routes for this class.
	 *
	 * GET /orders
	 * GET /orders/count
	 * GET|PUT /orders/<id>
	 * GET /orders/<id>/notes
	 *
	 * @since 2.1
	 *
	 * @param array<string, array<int, array<int, mixed>>> $routes Existing routes.
	 *
	 * @return array<string, array<int, array<int, mixed>>> Modified routes.
	 */
	public function register_routes( array $routes ): array {
		$routes[ $this->base ] = array(
			array( array( $this, 'get_orders' ), Dianxiaomi_API_Server::READABLE ),
		);

		$routes[ $this->base . '/count' ] = array(
			array( array( $this, 'get_orders_count' ), Dianxiaomi_API_Server::READABLE ),
		);

		$routes[ $this->base . '/(?P<id>\d+)' ] = array(
			array( array( $this, 'get_order' ), Dianxiaomi_API_Server::READABLE ),
			array( array( $this, 'edit_order' ), Dianxiaomi_API_Server::EDITABLE | Dianxiaomi_API_Server::ACCEPT_DATA ),
		);

		$routes[ $this->base . '/(?P<id>\d+)/ship' ] = array(
			array( array( $this, 'ship_order' ), Dianxiaomi_API_Server::EDITABLE | Dianxiaomi_API_Server::ACCEPT_DATA ),
		);

		$routes[ $this->base . '/(?P<id>\d+)/notes' ] = array(
			array( array( $this, 'get_order_notes' ), Dianxiaomi_API_Server::READABLE ),
		);

		$routes[ $this->base . '/ping' ] = array(
			array( array( $this, 'ping' ), Dianxiaomi_API_Server::READABLE ),
		);

		return $routes;
	}

	/**
	 * Get all orders.
	 *
	 * @since 2.1
	 *
	 * @param array<int, string>|string|null    $fields         Fields to include. A list selects those fields.
	 * @param array<string, mixed>|string       $filter         Query filters. A string is rejected.
	 * @param array<int, string>|string|null    $status         Order status filter. A list selects those statuses.
	 * @param array<int, string|int>|string|int $page           Page number. One repeated value selects that page. A number below 1 is rejected.
	 * @param array<int, string>|string         $updated_at_min Minimum update date. One repeated value is that bound.
	 *
	 * @return array<string, mixed>|WP_Error Orders data or error.
	 */
	public function get_orders( string|array|null $fields = null, array|string $filter = array(), string|array|null $status = null, string|int|array $page = 1, string|array $updated_at_min = '' ): array|WP_Error {
		if ( ! is_array( $filter ) ) {
			return new WP_Error( 'dianxiaomi_api_invalid_filter', __( 'Invalid filter', 'dianxiaomi' ), array( 'status' => 400 ) );
		}

		if ( ! current_user_can( 'read_private_shop_orders' ) ) {
			return $this->forbidden( __( 'You do not have permission to read the orders', 'dianxiaomi' ) );
		}

		if ( ! empty( $status ) ) {
			$filter['status'] = $status;
		}

		if ( is_array( $updated_at_min ) ) {
			// A repeated updated_at_min query parameter is a one-value list.
			$bounds = array_values( $updated_at_min );
			$only   = $bounds[0] ?? null;
			if ( 1 !== count( $bounds ) || ! is_string( $only ) || '' === $only ) {
				return new WP_Error( 'dianxiaomi_api_invalid_date', __( 'Invalid date', 'dianxiaomi' ), array( 'status' => 400 ) );
			}
			$updated_at_min = $only;
		}

		if ( ! empty( $updated_at_min ) ) {
			$filter['updated_at_min'] = $updated_at_min;
		}

		if ( is_array( $page ) ) {
			// A repeated page query parameter is a one-value list.
			$page_values = array_values( $page );
			$only        = $page_values[0] ?? null;
			$one_value   = 1 === count( $page_values ) && ( is_int( $only ) || is_string( $only ) ) && is_numeric( $only );
			if ( ! $one_value ) {
				return new WP_Error( 'dianxiaomi_api_invalid_page', __( 'Invalid page', 'dianxiaomi' ), array( 'status' => 400 ) );
			}
			$page = $only;
		}

		// page=0 becomes LIMIT -1 on HPOS. A missing page stays at the default of 1.
		$page_number = is_int( $page ) || is_float( $page ) || ( is_string( $page ) && is_numeric( $page ) ) ? (int) $page : 0;
		if ( $page_number < 1 ) {
			return new WP_Error( 'dianxiaomi_api_invalid_page', __( 'Invalid page', 'dianxiaomi' ), array( 'status' => 400 ) );
		}
		$filter['page'] = $page_number;

		$query = $this->query_orders( $filter );

		$orders = array();

		// A repeated fields query parameter is a list. The detail route already accepts that list.
		$fields_array = is_string( $fields ) ? explode( ',', $fields ) : $fields;
		foreach ( $query->posts as $order_id ) {
			$order_id = $order_id instanceof WP_Post ? $order_id->ID : (int) $order_id;
			$order_result = $this->get_order( $order_id, $fields_array );
			if ( ! is_wp_error( $order_result ) ) {
				$orders[] = current( $order_result );
			}
		}

		$this->server->add_pagination_headers( $query );

		return array( 'orders' => $orders );
	}

	/**
	 * Get the order for the given ID.
	 *
	 * @since 2.1
	 *
	 * @param string|int                     $id     The order ID.
	 * @param string|array<int, string>|null $fields Fields to include as a comma-separated string or array.
	 *
	 * @return array<string, mixed>|WP_Error Order data or error.
	 */
	public function get_order( string|int $id, string|array|null $fields = null ): array|WP_Error {
		$id = $this->validate_request( (int) $id, 'shop_order', 'read' );

		if ( is_wp_error( $id ) ) {
			return $id;
		}

		$fields = is_string( $fields ) ? explode( ',', $fields ) : $fields;
		$order  = wc_get_order( (int) $id );

		if ( ! $order instanceof WC_Order ) {
			return $this->not_found( __( 'Order', 'dianxiaomi' ) );
		}

		$date_created   = $order->get_date_created();
		$date_modified  = $order->get_date_modified();
		$date_completed = $order->get_date_completed();
		$date_paid      = $order->get_date_paid();

		// Some currencies need three decimals.
		$decimals = max( 2, wc_get_price_decimals() );

		$order_data = array(
			'id'                        => $order->get_id(),
			'order_number'              => $order->get_order_number(),
			'created_at'                => $date_created ? $this->server->format_datetime( $date_created->getTimestamp() ) : '',
			'updated_at'                => $date_modified ? $this->server->format_datetime( $date_modified->getTimestamp() ) : '',
			'completed_at'              => $date_completed ? $this->server->format_datetime( $date_completed->getTimestamp() ) : '',
			'status'                    => $order->get_status(),
			'currency'                  => $order->get_currency(),
			'total'                     => wc_format_decimal( $order->get_total(), $decimals ),
			'subtotal'                  => wc_format_decimal( $this->get_order_subtotal( $order ), $decimals ),
			'total_line_items_quantity' => $order->get_item_count(),
			'total_tax'                 => wc_format_decimal( $order->get_total_tax(), $decimals ),
			'total_shipping'            => wc_format_decimal( $order->get_shipping_total(), $decimals ),
			'shipping_tax'              => wc_format_decimal( $order->get_shipping_tax(), $decimals ),
			'total_discount'            => wc_format_decimal( $order->get_total_discount(), $decimals ),
			'shipping_methods'          => $order->get_shipping_method(),
			'payment_details'           => array(
				'method_id'    => $order->get_payment_method(),
				'method_title' => $order->get_payment_method_title(),
				'paid'         => $date_paid ? $this->server->format_datetime( $date_paid->getTimestamp() ) : null,
			),
			'billing_address'           => array(
				'first_name' => $order->get_billing_first_name(),
				'last_name'  => $order->get_billing_last_name(),
				'company'    => $order->get_billing_company(),
				'address_1'  => $order->get_billing_address_1(),
				'address_2'  => $order->get_billing_address_2(),
				'city'       => $order->get_billing_city(),
				'state'      => $order->get_billing_state(),
				'postcode'   => $order->get_billing_postcode(),
				'country'    => $order->get_billing_country(),
				'email'      => $order->get_billing_email(),
				'phone'      => $order->get_billing_phone(),
			),
			'shipping_address'          => array(
				'first_name' => $order->get_shipping_first_name(),
				'last_name'  => $order->get_shipping_last_name(),
				'company'    => $order->get_shipping_company(),
				'address_1'  => $order->get_shipping_address_1(),
				'address_2'  => $order->get_shipping_address_2(),
				'city'       => $order->get_shipping_city(),
				'state'      => $order->get_shipping_state(),
				'postcode'   => $order->get_shipping_postcode(),
				'country'    => $order->get_shipping_country(),
			),
			'note'                      => $order->get_customer_note(),
			'customer_ip'               => $order->get_customer_ip_address(),
			'customer_id'               => $order->get_customer_id(),
			'view_order_url'            => $order->get_view_order_url(),
			'line_items'                => array(),
		);

		// Load excluded product IDs from settings.
		$dianxiaomi_options = get_option( 'dianxiaomi_option_name' );
		/** @var int[] $excluded_product_ids */
		$excluded_product_ids = is_array( $dianxiaomi_options ) && isset( $dianxiaomi_options['excluded_products'] ) && is_array( $dianxiaomi_options['excluded_products'] )
			? array_map( static fn( mixed $id ): int => is_numeric( $id ) ? (int) $id : 0, $dianxiaomi_options['excluded_products'] )
			: array();

		// Ajout des articles de la commande
		$filtered_quantity = 0;
		foreach ( $order->get_items() as $item_id => $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			if ( $this->is_excluded_item( $item, $excluded_product_ids ) ) {
				continue;
			}
			$product      = $item->get_product();
			$has_product  = $product instanceof WC_Product;
			$order_data['line_items'][] = array(
				'id'               => $item_id,
				'subtotal'         => wc_format_decimal( $order->get_line_subtotal( $item, false ), $decimals ),
				'total'            => wc_format_decimal( $order->get_line_total( $item, false ), $decimals ),
				'total_tax'        => wc_format_decimal( $item->get_total_tax(), $decimals ),
				'price'            => wc_format_decimal( $order->get_item_total( $item, false, false ), $decimals ),
				'quantity'         => $item->get_quantity(),
				'tax_class'        => $item->get_tax_class(),
				'name'             => $item->get_name(),
				'variation_id'     => $item->get_variation_id(),
				'product_id'       => $item->get_product_id(),
				'sku'              => $has_product ? $product->get_sku() : null,
				'images'           => $has_product ? $product->get_image() : null,
				'view_product_url' => $has_product ? get_permalink( $product->get_id() ) : null,
			);
			$filtered_quantity += $item->get_quantity();
		}

		// Recalculate quantity after exclusion.
		$order_data['total_line_items_quantity'] = $filtered_quantity;

		// Gestion des métadonnées de suivi
		$provider_meta = $order->get_meta( '_dianxiaomi_tracking_provider' );
		$number_meta   = $order->get_meta( '_dianxiaomi_tracking_number' );
		$ship_meta     = $order->get_meta( '_dianxiaomi_tracking_shipdate' );
		$postal_meta   = $order->get_meta( '_dianxiaomi_tracking_postal' );
		$account_meta  = $order->get_meta( '_dianxiaomi_tracking_account' );
		$key_meta      = $order->get_meta( '_dianxiaomi_tracking_key' );
		$country_meta  = $order->get_meta( '_dianxiaomi_tracking_destination_country' );

		$tracking_data = array(
			'tracking_provider'            => is_string( $provider_meta ) ? $provider_meta : '',
			'tracking_number'              => is_string( $number_meta ) ? $number_meta : '',
			'tracking_ship_date'           => is_string( $ship_meta ) ? $ship_meta : '',
			'tracking_postal_code'         => is_string( $postal_meta ) ? $postal_meta : '',
			'tracking_account_number'      => is_string( $account_meta ) ? $account_meta : '',
			'tracking_key'                 => is_string( $key_meta ) ? $key_meta : '',
			'tracking_destination_country' => is_string( $country_meta ) ? $country_meta : '',
		);
		/** @var array<int, array<string, string>> $trackings */
		$trackings                 = array( $tracking_data );
		$order_data['trackings']   = $trackings;

		return array( 'order' => apply_filters( 'dianxiaomi_api_order_response', $order_data, $order, $fields, $this->server ) );
	}

	/**
	 * Edit an order.
	 *
	 * API v1 only allows updating the status of an order
	 *
	 * @since 2.1
	 *
	 * @param string|int           $id   The order ID.
	 * @param array<string, mixed> $data Order data to update.
	 *
	 * @return array<string, mixed>|WP_Error Updated order data or error.
	 */
	public function edit_order( string|int $id, array $data ): array|WP_Error {
		$this->lock_order( (int) $id );
		$id = $this->validate_request( (int) $id, 'shop_order', 'edit' );
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		$order = wc_get_order( $id );

		if ( ! $order instanceof WC_Order ) {
			return $this->not_found( __( 'Order', 'dianxiaomi' ) );
		}

		if ( isset( $data['status'] ) && is_string( $data['status'] ) && $data['status'] !== '' ) {
			$status = $this->order_status_for_update( $data['status'] );
			if ( is_wp_error( $status ) ) {
				return $status;
			}
			$data = $this->sanitize_tracking( $data );
			// A status change must not erase tracking that the request did not mention.
			if ( array_key_exists( 'tracking_provider', $data ) && is_string( $data['tracking_provider'] ) ) {
				$order->update_meta_data( '_dianxiaomi_tracking_provider', $data['tracking_provider'] );
				$order->update_meta_data( '_dianxiaomi_tracking_provider_name', dianxiaomi_courier_name( $data['tracking_provider'] ) );
				$order->update_meta_data( '_dianxiaomi_tracking_required_fields', dianxiaomi_courier_required_fields( $data['tracking_provider'] ) );
			}
			if ( isset( $data['tracking_number'] ) && is_int( $data['tracking_number'] ) ) {
				// Same JSON integer the ship route stores.
				$data['tracking_number'] = (string) $data['tracking_number'];
			}
			if ( array_key_exists( 'tracking_number', $data ) && is_string( $data['tracking_number'] ) ) {
				$order->update_meta_data( '_dianxiaomi_tracking_number', $data['tracking_number'] );
			}
			// update_status() saves the order and sends the customer email, so the tracking has to be staged first.
			$note = isset( $data['note'] ) && is_string( $data['note'] ) ? $data['note'] : '';
			$order->update_status( $status, $note );

			// Incrémenter le compteur
			++self::$request_count;

			if ( self::$request_count >= 1500 ) {
				// Pause de 1 seconde
				sleep( 1 );
				// Réinitialiser le compteu
				self::$request_count = 0;
			}
		}

		return $this->get_order( $id );
	}
	/**
	 * Get the total number of orders.
	 *
	 * @since 2.1
	 *
	 * @param array<int, string>|string|null $status Optional status to filter the count. A list selects those statuses.
	 * @param array<string, mixed>|string    $filter Additional filters for the query. A string is rejected.
	 *
	 * @return array<string, int>|WP_Error Returns the count of orders or a WP_Error object if permissions are insufficient.
	 */
	public function get_orders_count( string|array|null $status = null, array|string $filter = array() ): array|WP_Error {
		if ( ! is_array( $filter ) ) {
			return new WP_Error( 'dianxiaomi_api_invalid_filter', __( 'Invalid filter', 'dianxiaomi' ), array( 'status' => 400 ) );
		}

		if ( ! empty( $status ) ) {
			$filter['status'] = $status;
		}
		$query = $this->query_orders( $filter );
		if ( ! current_user_can( 'read_private_shop_orders' ) ) {
			return $this->forbidden( __( 'You do not have permission to read the orders count', 'dianxiaomi' ) );
		}
		return array( 'count' => (int) $query->found_posts );
	}
	/**
	 * Ship an order.
	 *
	 * @since 2.1
	 *
	 * @param string|int           $id   The order ID.
	 * @param array<string, mixed> $data Data containing shipping and order status information.
	 *
	 * @return array<string, mixed>|WP_Error Returns the updated order data or a WP_Error object if an error occurs.
	 */
	public function ship_order( string|int $id, array $data ): array|WP_Error {
		$this->lock_order( (int) $id );
		$validated_id = $this->validate_request( (int) $id, 'shop_order', 'edit' );

		if ( is_wp_error( $validated_id ) ) {
			return $validated_id;
		}

		// Obtenir l'objet de commande
		$order = wc_get_order( $validated_id );

		if ( ! $order instanceof WC_Order ) {
			return $this->not_found( __( 'Order', 'dianxiaomi' ) );
		}

		// An empty ship must not bump date_modified. HPOS rewrites it on every save().
		$dirty = false;

		$data = $this->sanitize_tracking( $data );

		// Mettre à jour les métadonnées si elles sont fournies
		if ( isset( $data['tracking_number'] ) && is_int( $data['tracking_number'] ) ) {
			// json_decode() turns a numeric tracking number into an integer. Keep every digit.
			$data['tracking_number'] = (string) $data['tracking_number'];
		}
		if ( ! empty( $data['tracking_number'] ) && is_string( $data['tracking_number'] ) ) {
			$order->update_meta_data( '_dianxiaomi_tracking_number', $data['tracking_number'] );
			$dirty = true;
		}
		$detail_meta = array(
			'tracking_ship_date'           => '_dianxiaomi_tracking_shipdate',
			'tracking_postal_code'         => '_dianxiaomi_tracking_postal',
			'tracking_account_number'      => '_dianxiaomi_tracking_account',
			'tracking_key'                 => '_dianxiaomi_tracking_key',
			'tracking_destination_country' => '_dianxiaomi_tracking_destination_country',
		);
		foreach ( $detail_meta as $key => $meta_key ) {
			if ( ! array_key_exists( $key, $data ) ) {
				continue;
			}
			if ( is_int( $data[ $key ] ) ) {
				// JSON numbers are postal codes, account numbers, or unix ship dates.
				$data[ $key ] = (string) $data[ $key ];
			}
			if ( ! is_string( $data[ $key ] ) ) {
				continue;
			}
			$value = $data[ $key ];
			// Eight digits are a YYYYMMDD day, not a unix time from 1970.
			$is_day = ! is_numeric( $value ) || 1 === preg_match( '/^\d{8}$/', $value );
			if ( 'tracking_ship_date' === $key && '' !== $value && $is_day ) {
				// Same midnight-in-site-timezone timestamp the meta box stores.
				$parsed = date_create_immutable( $value, wp_timezone() );
				$value  = $parsed instanceof \DateTimeImmutable ? (string) $parsed->getTimestamp() : '';
			}
			$order->update_meta_data( $meta_key, $value );
			$dirty = true;
		}
		if ( ! empty( $data['tracking_provider'] ) && is_string( $data['tracking_provider'] ) ) {
			$order->update_meta_data( '_dianxiaomi_tracking_provider', $data['tracking_provider'] );
			$order->update_meta_data( '_dianxiaomi_tracking_provider_name', dianxiaomi_courier_name( $data['tracking_provider'] ) );
			$order->update_meta_data( '_dianxiaomi_tracking_required_fields', dianxiaomi_courier_required_fields( $data['tracking_provider'] ) );
			$dirty = true;
		}

		// Vérifier si le statut de la commande doit être ignoré
		$ignore_status = get_option( 'dianxiaomi_ignore_order_status', 'no' );

		// Mettre à jour le statut de la commande si nécessaire
		if ( ! empty( $data['status'] ) && is_string( $data['status'] ) && $ignore_status !== 'yes' ) {
			$status = $this->order_status_for_update( $data['status'] );
			if ( is_wp_error( $status ) ) {
				// Refuse before save(), so a bad status cannot persist the tracking staged above.
				return $status;
			}
			$note = isset( $data['note'] ) && is_string( $data['note'] ) ? $data['note'] : '';
			$order->set_status( $status, $note );
			$dirty = true;
		}

		// Sauvegarder les modifications
		if ( $dirty ) {
			$order->save();
		}

		// Retourner les données de la commande mise à jour
		return $this->get_order( $validated_id );
	}
	/**
	 * Delete an order.
	 *
	 * @TODO enable along with POST in 2.2
	 *
	 * @param string|int $id    The order ID.
	 * @param bool       $force True to permanently delete order, false to move to trash.
	 *
	 * @return array<string, string>|WP_Error Returns the result of the deletion or a WP_Error object if an error occurs.
	 */
	public function delete_order( string|int $id, bool $force = false ): array|WP_Error {
		$validated_id = $this->validate_request( (int) $id, 'shop_order', 'delete' );

		if ( is_wp_error( $validated_id ) ) {
			return $validated_id;
		}

		$result = $this->delete( $validated_id, 'order', $force );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		/** @var array<string, string> $result */
		return $result;
	}

	/**
	 * Get order notes.
	 *
	 * @since 2.1
	 *
	 * @param string|int $id The order ID.
	 *
	 * @return array<string, array<int, array<string, mixed>>>|WP_Error Order notes data or error.
	 */
	public function get_order_notes( string|int $id ): array|WP_Error {
		$id = $this->validate_request( (int) $id, 'shop_order', 'read' );
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		$args = array(
			'order_id' => $id,
			'orderby'  => 'date_created_gmt',
		);

		$notes       = wc_get_order_notes( $args );
		$order_notes = array();

		foreach ( $notes as $note ) {
			$date_created = $note->date_created;
			$order_notes[] = array(
				'id'            => $note->id,
				'created_at'    => $date_created instanceof WC_DateTime ? $this->server->format_datetime( $date_created->getTimestamp() ) : '',
				'note'          => $note->content,
				'customer_note' => $note->customer_note,
			);
		}

		/** @var array<int, array<string, mixed>> $filtered_notes */
		$filtered_notes = apply_filters( 'dianxiaomi_api_order_notes_response', $order_notes, $id, $this->server );
		return array( 'order_notes' => $filtered_notes );
	}

	/**
	 * Helper method to get order IDs using HPOS-compatible wc_get_orders().
	 *
	 * @since 2.1
	 *
	 * @param array<string, mixed> $args Request arguments for filtering query.
	 *
	 * @return WP_Query
	 */
	private function query_orders( array $args ): WP_Query {
		// Refunds share the default view-orders type. A newer refund would empty the page and inflate the count.
		$query_args = array(
			'return'  => 'ids',
			'limit'   => $this->orders_per_page( $args ),
			'page'    => isset( $args['page'] ) && is_numeric( $args['page'] ) ? (int) $args['page'] : 1,
			'orderby' => 'date',
			'order'   => 'DESC',
			'type'    => 'shop_order',
		);

		if ( isset( $args['order'] ) && is_string( $args['order'] ) && in_array( strtoupper( $args['order'] ), array( 'ASC', 'DESC' ), true ) ) {
			$query_args['order'] = strtoupper( $args['order'] );
		}
		$allowed_orderby = array(
			'id'       => 'ID',
			'date'     => 'date',
			'modified' => 'modified',
		);
		if ( isset( $args['orderby'] ) && is_string( $args['orderby'] ) && isset( $allowed_orderby[ strtolower( $args['orderby'] ) ] ) ) {
			$query_args['orderby'] = $allowed_orderby[ strtolower( $args['orderby'] ) ];
		}
		if ( 'ID' !== $query_args['orderby'] ) {
			// Orders of the same second have no fixed sequence. Two pages could repeat one order and skip another.
			$query_args['orderby'] = array(
				$query_args['orderby'] => $query_args['order'],
				'ID'                   => $query_args['order'],
			);
		}
		$offset = filter_var( $args['offset'] ?? null, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
		if ( false !== $offset ) {
			$query_args['offset'] = $offset;
			if ( -1 === $query_args['limit'] ) {
				// Classic storage ignores an offset without a row count.
				$query_args['limit'] = PHP_INT_MAX;
			}
		}

		$query_args['status'] = $this->query_statuses( $args['status'] ?? null );

		$created = $this->date_comparison(
			$this->single_query_string( $args['created_at_min'] ?? null ),
			$this->single_query_string( $args['created_at_max'] ?? null )
		);
		if ( null !== $created ) {
			$query_args['date_created'] = $created;
		}

		$modified = $this->date_comparison(
			$this->single_query_string( $args['updated_at_min'] ?? null ),
			$this->single_query_string( $args['updated_at_max'] ?? null )
		);
		if ( null !== $modified ) {
			$query_args['date_modified'] = $modified;
		}

		// Page 1 of an unlimited list already holds every order.
		$order_ids = -1 === $query_args['limit'] && $query_args['page'] > 1 ? array() : wc_get_orders( $query_args );

		// Build a fake WP_Query object for pagination header compatibility.
		// The database counts the orders. Loading every ID exhausts the memory of a large store.
		$count_args             = $query_args;
		$count_args['return']   = 'ids';
		$count_args['limit']    = 1;
		$count_args['page']     = 1;
		$count_args['paginate'] = true;
		unset( $count_args['offset'] );
		$count = wc_get_orders( $count_args );

		$query = new WP_Query();
		$query->set( 'paged', $query_args['page'] );
		/** @var array<int|WP_Post> $order_ids_array */
		$order_ids_array    = is_array( $order_ids ) ? $order_ids : array();
		$query->posts       = $order_ids_array;
		$query->found_posts = is_object( $count ) && isset( $count->total ) && is_numeric( $count->total ) ? (int) $count->total : 0;
		$query->max_num_pages = $query_args['limit'] > 0 ? (int) ceil( $query->found_posts / $query_args['limit'] ) : 1;

		return $query;
	}

	/**
	 * Statuses for wc_get_orders().
	 *
	 * A string may list several statuses separated by commas. A repeated query
	 * parameter arrives as a list and selects those statuses, not every order.
	 * Without a status, unfinished checkouts are left out.
	 *
	 * @param mixed $status Requested status or statuses.
	 * @return array<int, string>
	 */
	private function query_statuses( mixed $status ): array {
		$parts = array();
		if ( is_string( $status ) ) {
			$parts = explode( ',', $status );
		} elseif ( is_array( $status ) ) {
			foreach ( $status as $item ) {
				if ( ! is_string( $item ) ) {
					continue;
				}
				foreach ( explode( ',', $item ) as $part ) {
					$parts[] = $part;
				}
			}
		}

		$statuses = array();
		foreach ( $parts as $part ) {
			$part = trim( $part );
			if ( str_starts_with( $part, 'wc-' ) ) {
				$part = substr( $part, 3 );
			}
			if ( '' !== $part ) {
				$statuses[] = 'wc-' . $part;
			}
		}

		if ( array() === $statuses ) {
			// The block checkout stores a draft before the customer places the order.
			return array_values( array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft' ) ) );
		}
		return $statuses;
	}

	/**
	 * Page size from the legacy WooCommerce filter names.
	 *
	 * `posts_per_page` stays first so existing callers keep their explicit size.
	 * `limit` is the name documented by the WooCommerce API filter object.
	 * A repeated parameter arrives as a one-value list and uses that size.
	 *
	 * @param array<string, mixed> $args Request filters.
	 */
	private function orders_per_page( array $args ): int {
		foreach ( array( 'posts_per_page', 'limit' ) as $key ) {
			if ( ! isset( $args[ $key ] ) ) {
				continue;
			}
			$size = $args[ $key ];
			if ( is_array( $size ) && 1 === count( $size ) ) {
				$only = array_values( $size )[0] ?? null;
				$size = is_int( $only ) || is_string( $only ) ? $only : null;
			}
			if ( ! is_int( $size ) && ! is_float( $size ) && ! ( is_string( $size ) && is_numeric( $size ) ) ) {
				continue;
			}
			$parsed = (int) $size;
			if ( $parsed > 0 || -1 === $parsed ) {
				return $parsed;
			}
		}
		return 10;
	}

	/**
	 * One query string, including a repeated parameter that arrived as a one-value list.
	 *
	 * @param mixed $value Request value.
	 */
	private function single_query_string( mixed $value ): ?string {
		if ( is_array( $value ) && 1 === count( $value ) ) {
			$value = array_values( $value )[0] ?? null;
		}
		return is_string( $value ) && '' !== $value ? $value : null;
	}

	/**
	 * Build an inclusive WooCommerce date comparison.
	 *
	 * Timestamps keep second precision. A single bound uses >= or <=.
	 * Both bounds use the inclusive range operator WooCommerce already parses.
	 */
	private function date_comparison( ?string $min, ?string $max ): ?string {
		$after  = is_string( $min ) && $min !== '' ? $this->date_bound( $min ) : null;
		$before = is_string( $max ) && $max !== '' ? $this->date_bound( $max ) : null;
		if ( null !== $after && null !== $before ) {
			// WooCommerce takes a leading 0 for a missing bound and drops the whole range.
			$after = 0 === $after ? 1 : $after;
			return $after . '...' . $before;
		}
		if ( null !== $after ) {
			return '>=' . $after;
		}
		if ( null !== $before ) {
			return '<=' . $before;
		}
		return null;
	}

	/**
	 * Accept a real WooCommerce status, with or without the wc- prefix.
	 *
	 * An unknown value must not reach WC_Order::set_status(), which replaces it with pending.
	 *
	 * @return string|WP_Error Status without the wc- prefix, or an error.
	 */
	private function order_status_for_update( string $status ): string|WP_Error {
		$normalized = str_starts_with( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
		if ( '' === $normalized || ! array_key_exists( 'wc-' . $normalized, wc_get_order_statuses() ) ) {
			return new WP_Error( 'dianxiaomi_api_invalid_order_status', __( 'Invalid order status', 'dianxiaomi' ), array( 'status' => 400 ) );
		}
		return $normalized;
	}

	/**
	 * Wait for another update of the same order to finish, before this request reads it.
	 *
	 * A repeated request would otherwise read the old status and send the customer the same email again.
	 * The database frees the lock when the request ends. After 15 seconds, the update continues without it.
	 */
	private function lock_order( int $id ): void {
		global $wpdb;
		if ( ! $wpdb instanceof wpdb ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WordPress has no lock API, and a cached lock would not lock.
		$wpdb->query( (string) $wpdb->prepare( 'SELECT GET_LOCK( %s, 15 )', $wpdb->prefix . 'dianxiaomi_order_' . $id ) );
	}

	/**
	 * Clean the tracking strings of a request like the order meta box does.
	 *
	 * @param array<string, mixed> $data Request data.
	 *
	 * @return array<string, mixed> Request data with clean tracking strings.
	 */
	private function sanitize_tracking( array $data ): array {
		foreach ( $data as $key => $value ) {
			if ( is_string( $value ) && str_starts_with( (string) $key, 'tracking_' ) ) {
				$data[ $key ] = sanitize_text_field( $value );
			}
		}
		return $data;
	}

	/**
	 * Convert an API date bound to a UTC unix timestamp.
	 */
	private function date_bound( string $value ): int {
		if ( is_numeric( $value ) ) {
			return (int) $value;
		}
		return ( new DateTime( $this->server->parse_datetime( $value ), new DateTimeZone( 'UTC' ) ) )->getTimestamp();
	}

	/**
	 * Whether the settings exclude the product of an order line.
	 *
	 * @param WC_Order_Item_Product $item                 Order line.
	 * @param int[]                 $excluded_product_ids Excluded product IDs.
	 */
	private function is_excluded_item( WC_Order_Item_Product $item, array $excluded_product_ids ): bool {
		if ( array() === $excluded_product_ids ) {
			return false;
		}
		$product_id = $item->get_product_id();
		if ( 0 === $product_id ) {
			// WooCommerce reports 0 for a deleted product. The stored line still has its ID.
			$stored_id  = wc_get_order_item_meta( $item->get_id(), '_product_id' );
			$product_id = is_numeric( $stored_id ) ? (int) $stored_id : 0;
		}
		return in_array( $product_id, $excluded_product_ids, true );
	}

	/**
	 * Helper method to get the order subtotal.
	 *
	 * @since 2.1
	 *
	 * @param WC_Order $order
	 *
	 * @return float
	 */
	private function get_order_subtotal( WC_Order $order ): float {
		$dianxiaomi_options = get_option( 'dianxiaomi_option_name' );
		/** @var int[] $excluded_product_ids */
		$excluded_product_ids = is_array( $dianxiaomi_options ) && isset( $dianxiaomi_options['excluded_products'] ) && is_array( $dianxiaomi_options['excluded_products'] )
			? array_map( static fn( mixed $id ): int => is_numeric( $id ) ? (int) $id : 0, $dianxiaomi_options['excluded_products'] )
			: array();

		$subtotal = 0.0;
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof WC_Order_Item_Product ) {
				if ( $this->is_excluded_item( $item, $excluded_product_ids ) ) {
					continue;
				}
				$subtotal += (float) $item->get_subtotal();
			}
		}
		return $subtotal;
	}

	/**
	 * Ping method to check API status.
	 *
	 * @return array<string, string> Status response.
	 */
	public function ping(): array {
		return array(
			'status' => 'success',
			'message' => 'pong',
		);
	}
}
