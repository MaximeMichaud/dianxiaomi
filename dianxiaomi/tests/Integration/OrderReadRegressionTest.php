<?php
/**
 * Regression coverage for order reads: paging, date bounds, fields and amounts.
 *
 * @package Dianxiaomi\Tests\Integration
 */

declare(strict_types=1);

namespace Dianxiaomi\Tests\Integration;

use Automattic\WooCommerce\Utilities\OrderUtil;

require_once dirname( __DIR__, 2 ) . '/inc/traits/trait-api-response.php';
require_once dirname( __DIR__, 2 ) . '/inc/traits/trait-woocommerce-helper.php';
require_once dirname( __DIR__, 2 ) . '/api/interface-dianxiaomi-api-handler.php';
require_once dirname( __DIR__, 2 ) . '/api/class-dianxiaomi-api-json-handler.php';
require_once dirname( __DIR__, 2 ) . '/api/class-dianxiaomi-api-server.php';
require_once dirname( __DIR__, 2 ) . '/api/class-dianxiaomi-api-resource.php';
require_once dirname( __DIR__, 2 ) . '/api/class-dianxiaomi-api-orders.php';

class OrderReadRegressionTest extends TestCase {
	private \Dianxiaomi_API_Server $server;
	private \Dianxiaomi_API_Orders $api;
	private array $cleanup = array();
	private array $options = array();
	private array $request_globals;
	private int $user_id;

	protected function set_up(): void {
		parent::set_up();
		$this->request_globals = array( $_GET, $_POST, $_REQUEST, $_SERVER );
		$this->user_id         = get_current_user_id();
		$admins                = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
		$this->assertNotEmpty( $admins );
		wp_set_current_user( $admins[0]->ID );
		foreach ( array( 'woocommerce_custom_orders_table_enabled', 'woocommerce_custom_orders_table_data_sync_enabled', 'woocommerce_price_num_decimals', 'dianxiaomi_option_name' ) as $name ) {
			$this->options[ $name ] = get_option( $name );
		}
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		add_filter( 'pre_http_request', array( $this, 'block_http' ) );
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		$_SERVER['REQUEST_URI'] = '/dianxiaomi-api/v1/orders';
		$this->server           = new class( '/orders' ) extends \Dianxiaomi_API_Server {
			public array $sent_headers = array();

			public function header( string $key, string $value, bool $replace = true ): void {
				$this->sent_headers[ $key ] = $value;
			}
		};
		$this->api              = new \Dianxiaomi_API_Orders( $this->server );
	}

	protected function tear_down(): void {
		try {
			foreach ( array_reverse( $this->cleanup ) as $object ) {
				$object->delete( true );
			}
			$this->cleanup = array();
			remove_filter( 'dianxiaomi_api_endpoints', array( $this->api, 'register_routes' ) );
			foreach ( array( 'order', 'coupon', 'customer', 'product', 'report' ) as $resource ) {
				remove_filter( "dianxiaomi_api_{$resource}_response", array( $this->api, 'maybe_add_meta' ), 15 );
				remove_filter( "dianxiaomi_api_{$resource}_response", array( $this->api, 'filter_response_fields' ), 20 );
			}
			foreach ( $this->options as $name => $value ) {
				false === $value ? delete_option( $name ) : update_option( $name, $value );
			}
			remove_filter( 'pre_http_request', array( $this, 'block_http' ) );
			remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
			wp_set_current_user( $this->user_id );
			list( $_GET, $_POST, $_REQUEST, $_SERVER ) = $this->request_globals;
		} finally {
			parent::tear_down();
		}
	}

	public function block_http(): \WP_Error {
		return new \WP_Error( 'test_http_blocked', 'External requests are disabled during integration tests.' );
	}

	public static function storage_modes(): array {
		return array( 'CPT' => array( false ), 'HPOS' => array( true ) );
	}

	private function use_storage( bool $hpos ): void {
		update_option( 'woocommerce_custom_orders_table_enabled', $hpos ? 'yes' : 'no' );
		$this->assertSame( $hpos, OrderUtil::custom_orders_table_usage_is_enabled() );
	}

	/**
	 * Store an order whose creation and update dates are the same instant.
	 */
	private function create_dated_order( string $date, string $status = 'on-hold' ): int {
		$order = new \WC_Order();
		$order->set_status( $status );
		$order->set_date_created( $date );
		$order->save();
		$this->cleanup[] = $order;
		$order->set_date_modified( $date );
		$order->save();
		if ( ! OrderUtil::custom_orders_table_usage_is_enabled() ) {
			// CPT save() does not keep a backdated modification time. The order datastore does.
			$order->get_data_store()->update_order_from_object( $order );
		}
		return $order->get_id();
	}

	/**
	 * Send a query string through the route table, the way a client reaches the API.
	 */
	private function request( string $path, string $query = '' ): array {
		parse_str( $query, $params );
		$this->server->path         = $path;
		$this->server->method       = 'GET';
		$this->server->params       = array( 'GET' => $params, 'POST' => array() );
		$this->server->sent_headers = array();
		$result                     = $this->server->dispatch();
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_code() : '' );
		return $result;
	}

	private function listed_ids( string $query ): array {
		return array_column( $this->request( '/orders', $query )['orders'], 'id' );
	}

	public static function tied_sorts(): array {
		$data = array();
		foreach ( self::storage_modes() as $mode => [ $hpos ] ) {
			foreach ( array( 'date', 'modified' ) as $orderby ) {
				foreach ( array( 'ASC', 'DESC' ) as $order ) {
					$data[ "$mode $orderby $order" ] = array( $hpos, $orderby, $order );
				}
			}
		}
		return $data;
	}

	/**
	 * Bulk imports and bulk edits give many orders the same second. Paging must still return each one once.
	 *
	 * @dataProvider tied_sorts
	 */
	public function test_orders_of_the_same_second_are_paged_once( bool $hpos, string $orderby, string $order ): void {
		$this->use_storage( $hpos );
		$ids = array();
		for ( $i = 0; $i < 14; $i++ ) {
			$ids[] = $this->create_dated_order( '2041-01-01T12:00:00Z' );
		}
		$paged = array();
		foreach ( range( 1, 5 ) as $page ) {
			$paged = array_merge( $paged, $this->listed_ids( "page={$page}&filter[limit]=3&filter[orderby]={$orderby}&filter[order]={$order}&filter[created_at_min]=2041-01-01T00:00:00Z" ) );
		}
		$this->assertSame( 'ASC' === $order ? $ids : array_reverse( $ids ), $paged );
	}

	/**
	 * A full synchronization starts at the unix epoch and stops at a known date.
	 *
	 * @dataProvider storage_modes
	 */
	public function test_date_range_from_the_unix_epoch_keeps_the_upper_bound( bool $hpos ): void {
		$this->use_storage( $hpos );
		$inside  = $this->create_dated_order( '1999-01-01T12:00:00Z' );
		$outside = $this->create_dated_order( '1999-01-03T12:00:00Z' );
		foreach ( array( 'created', 'updated' ) as $date ) {
			foreach ( array( '1970-01-01T00:00:00Z', '0' ) as $epoch ) {
				$range = "filter[{$date}_at_min]={$epoch}&filter[{$date}_at_max]=1999-01-02T00:00:00Z";
				$ids   = $this->listed_ids( $range . '&filter[limit]=-1' );
				$this->assertContains( $inside, $ids, $range );
				$this->assertNotContains( $outside, $ids, $range );
				$this->assertSame( count( $ids ), $this->request( '/orders/count', $range )['count'] );
			}
		}
	}

	/**
	 * The block checkout stores a draft before the customer confirms anything.
	 *
	 * @dataProvider storage_modes
	 */
	public function test_unfinished_checkouts_are_not_orders( bool $hpos ): void {
		$this->use_storage( $hpos );
		$order = $this->create_dated_order( '2042-01-01T12:00:00Z', 'processing' );
		$draft = $this->create_dated_order( '2042-01-01T13:00:00Z', 'checkout-draft' );
		$since = 'filter[created_at_min]=2042-01-01T00:00:00Z';

		$this->assertSame( array( $order ), $this->listed_ids( $since ) );
		$this->assertSame( '1', $this->server->sent_headers['X-WC-Total'] );
		$this->assertSame( 1, $this->request( '/orders/count', $since )['count'] );
		$this->assertSame( array( $draft ), $this->listed_ids( $since . '&status=checkout-draft' ) );
	}

	/**
	 * limit=-1 puts every order on page 1, so page 2 has nothing left.
	 *
	 * @dataProvider storage_modes
	 */
	public function test_unlimited_list_has_a_single_page( bool $hpos ): void {
		$this->use_storage( $hpos );
		$ids   = array( $this->create_dated_order( '2043-01-01T12:00:00Z' ), $this->create_dated_order( '2043-01-02T12:00:00Z' ) );
		$query = 'filter[limit]=-1&filter[created_at_min]=2043-01-01T00:00:00Z';

		$this->assertSame( array_reverse( $ids ), $this->listed_ids( $query ) );
		$this->assertSame( '1', $this->server->sent_headers['X-WC-TotalPages'] );
		$this->assertSame( array(), $this->listed_ids( $query . '&page=2' ) );
		$this->assertSame( '2', $this->server->sent_headers['X-WC-Total'] );
	}

	/**
	 * @dataProvider storage_modes
	 */
	public function test_unlimited_list_honors_the_offset( bool $hpos ): void {
		$this->use_storage( $hpos );
		$ids = array();
		foreach ( range( 1, 3 ) as $day ) {
			$ids[] = $this->create_dated_order( "2044-01-0{$day}T12:00:00Z" );
		}

		$this->assertSame(
			array( $ids[0] ),
			$this->listed_ids( 'filter[limit]=-1&filter[offset]=2&filter[created_at_min]=2044-01-01T00:00:00Z' )
		);
		$this->assertSame( '3', $this->server->sent_headers['X-WC-Total'] );
	}

	/**
	 * An empty fields parameter selects nothing in particular. It does not ask for empty orders.
	 */
	public function test_blank_field_names_do_not_empty_the_orders(): void {
		$this->use_storage( true );
		$id    = $this->create_dated_order( '2045-01-01T12:00:00Z' );
		$since = '&filter[created_at_min]=2045-01-01T00:00:00Z';

		foreach ( array( 'fields=', 'fields[]=' ) as $fields ) {
			$this->assertSame( array( $id ), $this->listed_ids( $fields . $since ), $fields );
			$this->assertSame( $id, $this->request( "/orders/{$id}", $fields )['order']['id'] ?? null, $fields );
		}
		$this->assertSame(
			array( 'id' => $id, 'status' => 'on-hold' ),
			$this->request( "/orders/{$id}", 'fields=id, status,' )['order']
		);
	}

	/**
	 * Kuwaiti dinars have three decimals. Two decimals change the amount the customer paid.
	 */
	public function test_amounts_keep_the_store_price_decimals(): void {
		$this->use_storage( true );
		update_option( 'woocommerce_price_num_decimals', '3' );
		$product         = $this->create_product( array( 'regular_price' => '12.345' ) );
		$this->cleanup[] = $product;
		$order           = new \WC_Order();
		$order->set_status( 'on-hold' );
		$order->set_currency( 'KWD' );
		$order->add_product( $product, 1 );
		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_total( '1.119' );
		$order->add_item( $shipping );
		$order->calculate_totals();
		$order->save();
		$this->cleanup[] = $order;

		$data = $this->request( '/orders/' . $order->get_id() )['order'];
		$this->assertSame( '13.464', $data['total'] );
		$this->assertSame( '12.345', $data['subtotal'] );
		$this->assertSame( '1.119', $data['total_shipping'] );
		$this->assertSame( '12.345', $data['line_items'][0]['total'] );
		$this->assertSame( '12.345', $data['line_items'][0]['price'] );

		// Without decimals in the store, amounts keep the two decimals clients already receive.
		update_option( 'woocommerce_price_num_decimals', '0' );
		$this->assertSame( '13.46', $this->request( '/orders/' . $order->get_id() )['order']['total'] );
	}

	/**
	 * WooCommerce reports product 0 once the product is deleted. The exclusion setting still names it.
	 *
	 * @dataProvider storage_modes
	 */
	public function test_excluded_product_stays_excluded_after_its_deletion( bool $hpos ): void {
		$this->use_storage( $hpos );
		$kept            = $this->create_product( array( 'regular_price' => '10' ) );
		$this->cleanup[] = $kept;
		$gift            = $this->create_product( array( 'regular_price' => '4' ) );
		$gone            = $this->create_product( array( 'regular_price' => '3' ) );
		$order           = new \WC_Order();
		$order->set_status( 'on-hold' );
		$order->add_product( $kept, 2 );
		$order->add_product( $gift, 1 );
		$order->add_product( $gone, 1 );
		$order->save();
		$this->cleanup[] = $order;
		update_option( 'dianxiaomi_option_name', array( 'excluded_products' => array( $gift->get_id() ) ) );

		$path   = '/orders/' . $order->get_id();
		$before = $this->request( $path )['order'];
		$this->assertCount( 2, $before['line_items'] );
		$gift->delete( true );
		$gone->delete( true );
		wp_cache_flush();

		$after = $this->request( $path )['order'];
		$this->assertSame( array_column( $before['line_items'], 'id' ), array_column( $after['line_items'], 'id' ) );
		$this->assertSame( 3, $after['total_line_items_quantity'] );
		$this->assertSame( '23.00', $after['subtotal'] );
	}

	/**
	 * @dataProvider storage_modes
	 */
	public function test_totals_do_not_load_every_order( bool $hpos ): void {
		$this->use_storage( $hpos );
		for ( $i = 0; $i < 4; $i++ ) {
			$order = new \WC_Order();
			$order->set_status( 'on-hold' );
			$order->save();
			$this->cleanup[] = $order;
		}
		$largest = 0;
		$watch   = static function ( $results ) use ( &$largest ) {
			$largest = max( $largest, count( is_object( $results ) ? $results->orders : $results ) );
			return $results;
		};
		add_filter( 'woocommerce_order_query', $watch );
		try {
			$count = $this->request( '/orders/count', 'filter[limit]=1' );
			$list  = $this->request( '/orders', 'filter[limit]=1' );
		} finally {
			remove_filter( 'woocommerce_order_query', $watch );
		}

		$this->assertCount( 1, $list['orders'] );
		$this->assertGreaterThanOrEqual( 4, $count['count'] );
		$this->assertSame( (string) $count['count'], $this->server->sent_headers['X-WC-Total'] );
		$this->assertSame( (string) $count['count'], $this->server->sent_headers['X-WC-TotalPages'] );
		$this->assertSame( 1, $largest, 'A page or a count must not load the ID of every order of the store.' );
	}
}
