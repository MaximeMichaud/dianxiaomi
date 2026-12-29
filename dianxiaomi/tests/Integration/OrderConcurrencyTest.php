<?php
/**
 * Regression tests for order updates sent at the same time.
 *
 * @package Dianxiaomi\Tests\Integration
 */

declare(strict_types=1);

namespace Dianxiaomi\Tests\Integration;

/**
 * An ERP can repeat a request before the first one has finished. Each request runs in its own process, as on a web server.
 */
class OrderConcurrencyTest extends TestCase {

	private ?\WC_Order $order = null;
	private mixed $storage;
	private mixed $sync;
	private string $directory;

	protected function set_up(): void {
		parent::set_up();
		$this->storage   = get_option( 'woocommerce_custom_orders_table_enabled' );
		$this->sync      = get_option( 'woocommerce_custom_orders_table_data_sync_enabled' );
		$this->directory = sys_get_temp_dir() . '/dianxiaomi-' . wp_generate_uuid4();
		mkdir( $this->directory );
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
	}

	protected function tear_down(): void {
		try {
			if ( null !== $this->order ) {
				$this->order->delete( true );
			}
			array_map( 'unlink', (array) glob( $this->directory . '/*' ) );
			rmdir( $this->directory );
			update_option( 'woocommerce_custom_orders_table_enabled', $this->storage );
			update_option( 'woocommerce_custom_orders_table_data_sync_enabled', $this->sync );
			remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		} finally {
			parent::tear_down();
		}
	}

	public static function write_routes(): array {
		return array(
			'edit, CPT'  => array( 'edit_order', 'no' ),
			'edit, HPOS' => array( 'edit_order', 'yes' ),
			'ship, CPT'  => array( 'ship_order', 'no' ),
			'ship, HPOS' => array( 'ship_order', 'yes' ),
		);
	}

	/**
	 * @dataProvider write_routes
	 */
	public function test_simultaneous_updates_send_one_completed_email( string $method, string $hpos ): void {
		update_option( 'woocommerce_custom_orders_table_enabled', $hpos );
		$this->order = $this->create_order();
		$this->order->set_billing_email( 'customer@example.org' );
		$this->order->save();

		$first  = $this->start( $method, '1ZFIRST' );
		$second = $this->start( $method, '1ZSECOND' );
		$output = $this->finish( $first ) . $this->finish( $second );

		$this->assertSame( 2, substr_count( $output, '[completed]' ), $output );
		$this->assertSame( 1, substr_count( $output, '[mail to customer@example.org]' ), $output );

		wp_cache_flush();
		$rows = wc_get_order( $this->order->get_id() )->get_meta( '_dianxiaomi_tracking_number', false );
		$this->assertCount( 1, $rows, 'The order keeps a single tracking number.' );
	}

	/**
	 * Start one request. Both wait for each other, then stay half a second between reading and saving the order.
	 *
	 * @return array{0: resource, 1: resource}
	 */
	private function start( string $method, string $number ): array {
		$root = var_export( dirname( __DIR__, 2 ) . '/', true );
		$code = 'require ' . var_export( ABSPATH . 'wp-load.php', true ) . ';
			foreach ( array( "inc/traits/trait-api-response", "inc/traits/trait-woocommerce-helper", "api/interface-dianxiaomi-api-handler", "api/class-dianxiaomi-api-json-handler", "api/class-dianxiaomi-api-server", "api/class-dianxiaomi-api-resource", "api/class-dianxiaomi-api-orders" ) as $file ) { require_once ' . $root . ' . $file . ".php"; }
			add_filter( "pre_http_request", static fn() => new WP_Error( "blocked" ) );
			add_filter( "pre_wp_mail", static function ( $sent, $mail ) { echo "[mail to " . $mail["to"] . "]"; return true; }, 1, 2 );
			add_action( "woocommerce_before_order_object_save", static function () { usleep( 500000 ); } );
			wp_set_current_user( get_users( array( "role" => "administrator", "number" => 1 ) )[0]->ID );
			$orders = new Dianxiaomi_API_Orders( new Dianxiaomi_API_Server( "/orders" ) );
			touch( ' . var_export( $this->directory . '/' . $number, true ) . ' );
			for ( $i = 0; $i < 600 && count( glob( ' . var_export( $this->directory . '/*', true ) . ' ) ) < 2; $i++ ) { usleep( 50000 ); }
			$result = $orders->' . $method . '( ' . $this->order->get_id() . ', array( "status" => "completed", "tracking_provider" => "ups", "tracking_number" => "' . $number . '" ) );
			echo is_wp_error( $result ) ? $result->get_error_code() : "[" . $result["order"]["status"] . "]";';
		$pipes   = array();
		$process = proc_open( array( PHP_BINARY, '-d', 'display_errors=1', '-d', 'log_errors=0', '-r', $code ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'redirect', 1 ) ), $pipes );
		$this->assertIsResource( $process );
		return array( $process, $pipes[1] );
	}

	/**
	 * @param array{0: resource, 1: resource} $request
	 */
	private function finish( array $request ): string {
		$output = (string) stream_get_contents( $request[1] );
		fclose( $request[1] );
		proc_close( $request[0] );
		return $output;
	}
}
