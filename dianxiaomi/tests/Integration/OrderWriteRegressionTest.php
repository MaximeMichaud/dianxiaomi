<?php
/**
 * Regression tests for the order routes that write.
 *
 * @package Dianxiaomi\Tests\Integration
 */

declare(strict_types=1);

namespace Dianxiaomi\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;

class OrderWriteRegressionTest extends TestCase {

	private \Dianxiaomi_API_Server $server;
	private \Dianxiaomi_API_Orders $api;
	private array $orders = array();
	private array $options = array();
	private array $mails = array();
	private array $request_globals;
	private int $original_user;
	private int $manager;
	private string $original_plugin;
	private \Closure $allow_storage_switch;
	private \Closure $block_http;
	private \Closure $capture_mail;

	protected function set_up(): void {
		parent::set_up();

		$this->original_user   = get_current_user_id();
		$this->request_globals = array( $_GET, $_POST, $_REQUEST );
		foreach ( array( 'woocommerce_custom_orders_table_enabled', 'woocommerce_custom_orders_table_data_sync_enabled', 'dianxiaomi_ignore_order_status', 'timezone_string' ) as $option ) {
			$this->options[ $option ] = get_option( $option );
		}
		$this->allow_storage_switch = static fn() => true;
		$this->block_http           = static fn() => new \WP_Error( 'test_http_blocked', 'External requests are disabled during order API tests.' );
		$this->capture_mail         = function ( $sent, array $mail ): bool {
			$this->mails[] = $mail;
			return true;
		};
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', $this->allow_storage_switch );
		add_filter( 'pre_http_request', $this->block_http );
		add_filter( 'pre_wp_mail', $this->capture_mail, 1, 2 );
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		update_option( 'dianxiaomi_ignore_order_status', 'no' );

		$this->original_plugin      = $this->get_plugin()->plugin;
		$this->get_plugin()->plugin = 'dianxiaomi';

		$api_dir = dirname( __DIR__, 2 ) . '/api/';
		require_once $api_dir . 'interface-dianxiaomi-api-handler.php';
		require_once $api_dir . 'class-dianxiaomi-api-json-handler.php';
		require_once $api_dir . 'class-dianxiaomi-api-server.php';
		require_once $api_dir . 'class-dianxiaomi-api-resource.php';
		require_once $api_dir . 'class-dianxiaomi-api-orders.php';

		$manager = wp_insert_user(
			array(
				'user_login' => 'order-write-' . wp_generate_uuid4(),
				'user_pass'  => wp_generate_password( 32 ),
				'role'       => 'shop_manager',
			)
		);
		$this->assertIsInt( $manager );
		$this->manager = $manager;
		wp_set_current_user( $manager );

		$this->server = new class( '/orders' ) extends \Dianxiaomi_API_Server {
			public string $body = '';

			public function get_raw_data(): string {
				return $this->body;
			}
		};
		$this->api = new \Dianxiaomi_API_Orders( $this->server );
	}

	protected function tear_down(): void {
		try {
			foreach ( $this->orders as $order ) {
				$order->delete( true );
			}
			wp_delete_user( $this->manager );
			foreach ( $this->options as $option => $value ) {
				if ( false === $value ) {
					delete_option( $option );
				} else {
					update_option( $option, $value );
				}
			}
		} finally {
			$this->get_plugin()->plugin = $this->original_plugin;
			remove_filter( 'dianxiaomi_api_endpoints', array( $this->api, 'register_routes' ) );
			foreach ( array( 'order', 'coupon', 'customer', 'product', 'report' ) as $resource ) {
				remove_filter( "dianxiaomi_api_{$resource}_response", array( $this->api, 'maybe_add_meta' ), 15 );
				remove_filter( "dianxiaomi_api_{$resource}_response", array( $this->api, 'filter_response_fields' ), 20 );
			}
			remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', $this->allow_storage_switch );
			remove_filter( 'pre_http_request', $this->block_http );
			remove_filter( 'pre_wp_mail', $this->capture_mail, 1 );
			list( $_GET, $_POST, $_REQUEST ) = $this->request_globals;
			wp_set_current_user( $this->original_user );
			parent::tear_down();
		}
	}

	public static function storage_modes(): array {
		return array(
			'CPT'  => array( false ),
			'HPOS' => array( true ),
		);
	}

	public static function write_routes(): array {
		return array(
			'edit, CPT'  => array( '', false ),
			'edit, HPOS' => array( '', true ),
			'ship, CPT'  => array( '/ship', false ),
			'ship, HPOS' => array( '/ship', true ),
		);
	}

	private function create_stored_order( bool $hpos ): int {
		update_option( 'woocommerce_custom_orders_table_enabled', $hpos ? 'yes' : 'no' );
		$order = $this->create_order();
		$order->set_billing_email( 'customer@example.org' );
		$order->save();
		$this->orders[] = $order;
		$this->mails    = array();
		return $order->get_id();
	}

	/**
	 * Send a JSON body the way the ERP does, through the route dispatcher.
	 *
	 * @return array<string, string> First tracking entry of the response.
	 */
	private function put( string $path, array $data ): array {
		$this->server->path   = $path;
		$this->server->method = 'PUT';
		$this->server->params = array(
			'GET'  => array(),
			'POST' => array(),
		);
		$this->server->body   = (string) wp_json_encode( $data );

		$response = $this->server->dispatch();
		$this->assertIsArray( $response, is_wp_error( $response ) ? $response->get_error_code() : '' );
		return $response['order']['trackings'][0];
	}

	private function customer_view( int $order_id ): string {
		ob_start();
		$this->get_plugin()->display_tracking_info( $order_id );
		return (string) ob_get_clean();
	}

	/**
	 * The completed email is the message that tells the customer how to follow the parcel.
	 */
	#[DataProvider( 'write_routes' )]
	public function test_completed_email_contains_the_tracking_number_sent_with_the_status( string $route, bool $hpos ): void {
		$id = $this->create_stored_order( $hpos );

		$seen     = array();
		$listener = static function ( int $order_id ) use ( &$seen ): void {
			$order  = wc_get_order( $order_id );
			$seen[] = $order instanceof \WC_Order ? $order->get_meta( '_dianxiaomi_tracking_number' ) : null;
		};
		add_action( 'woocommerce_order_status_completed', $listener, 1 );
		try {
			$this->put(
				'/orders/' . $id . $route,
				array(
					'status'            => 'completed',
					'tracking_provider' => 'ups',
					'tracking_number'   => '1ZEMAIL',
				)
			);
		} finally {
			remove_action( 'woocommerce_order_status_completed', $listener, 1 );
		}

		$this->assertSame( array( '1ZEMAIL' ), $seen );
		$this->assertCount( 1, $this->mails );
		$this->assertSame( 'customer@example.org', $this->mails[0]['to'] );
		$this->assertTrue( str_contains( $this->mails[0]['message'], '1ZEMAIL' ), 'The completed email has no tracking number.' );
	}

	/**
	 * A corrected carrier must not keep the extra link values of the previous one.
	 */
	#[DataProvider( 'write_routes' )]
	public function test_changing_the_carrier_replaces_its_required_fields( string $route, bool $hpos ): void {
		$id = $this->create_stored_order( $hpos );
		$this->put(
			'/orders/' . $id . '/ship',
			array(
				'status'               => 'completed',
				'tracking_provider'    => 'arrowxl',
				'tracking_number'      => 'AX1',
				'tracking_postal_code' => '75001',
			)
		);
		$this->assertStringContainsString( 'nums=AX1:75001"', $this->customer_view( $id ) );

		$this->put(
			'/orders/' . $id . $route,
			array(
				'status'            => 'completed',
				'tracking_provider' => 'ups',
				'tracking_number'   => '1ZFIXED',
			)
		);

		$html = $this->customer_view( $id );
		$this->assertStringContainsString( 'nums=1ZFIXED"', $html );
		$this->assertStringNotContainsString( '75001', $html );
	}

	/**
	 * Values pasted into the ERP keep their surrounding spaces. The meta box already removes them.
	 */
	#[DataProvider( 'write_routes' )]
	public function test_spaces_around_tracking_values_do_not_break_the_carrier_or_the_link( string $route, bool $hpos ): void {
		$id = $this->create_stored_order( $hpos );
		$this->put( '/orders/' . $id . '/ship', array( 'tracking_postal_code' => ' 75001 ' ) );

		$tracking = $this->put(
			'/orders/' . $id . $route,
			array(
				'status'            => 'completed',
				'tracking_provider' => ' arrowxl ',
				'tracking_number'   => " AX1\n",
			)
		);

		$this->assertSame( 'arrowxl', $tracking['tracking_provider'] );
		$this->assertSame( 'AX1', $tracking['tracking_number'] );
		$html = $this->customer_view( $id );
		$this->assertStringContainsString( 'shipped via Arrow XL<br/>', $html );
		$this->assertStringContainsString( 'nums=AX1:75001"', $html );
	}

	/**
	 * YYYYMMDD is the usual format of tracking_ship_date for these carriers. Read as a unix time, it falls in 1970.
	 */
	#[DataProvider( 'storage_modes' )]
	public function test_compact_ship_date_is_a_calendar_day( bool $hpos ): void {
		update_option( 'timezone_string', 'Asia/Tokyo' );
		$id       = $this->create_stored_order( $hpos );
		$midnight = (string) ( new \DateTimeImmutable( '2024-06-01 00:00:00', new \DateTimeZone( 'Asia/Tokyo' ) ) )->getTimestamp();

		foreach ( array( '20240601', 20240601, '2024-06-01', $midnight ) as $sent ) {
			$tracking = $this->put(
				'/orders/' . $id . '/ship',
				array(
					'tracking_provider'  => 'deutsch-post',
					'tracking_number'    => 'DE1',
					'tracking_ship_date' => $sent,
				)
			);
			$this->assertSame( $midnight, $tracking['tracking_ship_date'], 'sent ' . wp_json_encode( $sent ) );
			$this->assertStringContainsString( '1st June 2024', $this->customer_view( $id ) );
		}
	}
}
