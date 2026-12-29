<?php
/**
 * Regression tests for the API server, its authentication and its entry point.
 *
 * @package Dianxiaomi\Tests\Integration
 */

declare(strict_types=1);

namespace Dianxiaomi\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Each test runs in its own process so that the HTTP status can be read back.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class ApiServerRegressionTest extends TestCase {
	private \WP_User $user;
	private string $key;
	private array $orders = array();
	private array $sent_headers = array();

	protected function set_up(): void {
		parent::set_up();

		foreach ( array(
			'api/interface-dianxiaomi-api-handler.php',
			'api/class-dianxiaomi-api-json-handler.php',
			'api/class-dianxiaomi-api-server.php',
			'api/class-dianxiaomi-api-authentication.php',
			'inc/traits/trait-api-response.php',
			'inc/traits/trait-woocommerce-helper.php',
			'api/class-dianxiaomi-api-resource.php',
			'api/class-dianxiaomi-api-orders.php',
		) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/' . $file;
		}

		$user_id = wp_insert_user(
			array(
				'user_login' => 'api-server-' . wp_generate_uuid4(),
				'user_pass'  => wp_generate_password( 32 ),
				'role'       => 'shop_manager',
			)
		);
		$this->assertIsInt( $user_id );
		$this->user = new \WP_User( $user_id );
		$this->key  = 'ck_' . bin2hex( random_bytes( 20 ) );
		add_user_meta( $user_id, 'dianxiaomi_wp_api_key', $this->key );
		wp_set_current_user( 0 );
		status_header( 200 );
	}

	protected function tear_down(): void {
		foreach ( $this->orders as $order ) {
			$order->delete( true );
		}
		wp_delete_user( $this->user->ID );
		parent::tear_down();
	}

	public static function xml_requests(): array {
		return array(
			'Accept application/xml' => array( '/', 'application/xml' ),
			'Accept text/xml'        => array( '/', 'text/xml' ),
			'xml suffix'             => array( '/orders.xml', '' ),
		);
	}

	/** WooCommerce no longer ships the XML handler. The request must not crash the site. */
	#[DataProvider( 'xml_requests' )]
	public function test_xml_requests_receive_a_json_response( string $path, string $accept ): void {
		$_SERVER['HTTP_ACCEPT'] = $accept;
		$data                   = json_decode( $this->serve( $path ), true, 512, JSON_THROW_ON_ERROR );

		$this->assertSame( '/' === $path ? 200 : 404, http_response_code() );
		$this->assertArrayHasKey( '/' === $path ? 'store' : 'errors', $data );
	}

	/** A shared cache keys on the URL. It must not replay an authenticated order list to anyone. */
	public function test_authenticated_responses_forbid_caching(): void {
		$this->serve( '/orders' );

		$this->assertSame( 200, http_response_code() );
		$cache_control = $this->sent_headers['Cache-Control'] ?? array();
		$this->assertCount( 1, $cache_control );
		$this->assertStringContainsString( 'no-store', $cache_control[0] );
		$this->assertStringContainsString( 'private', $cache_control[0] );
	}

	/** Behind a TLS proxy, WordPress sees plain HTTP while the store address is HTTPS. */
	public function test_pagination_links_keep_the_store_scheme_behind_a_tls_proxy(): void {
		add_filter( 'option_home', static fn (): string => 'https://store.example.test', 20 );
		$this->orders = array( $this->create_order(), $this->create_order() );
		$this->assertFalse( is_ssl() );

		$this->serve( '/orders', array( 'filter' => array( 'limit' => '1' ) ) );

		$links = $this->sent_headers['Link'] ?? array();
		$this->assertNotEmpty( $links );
		foreach ( $links as $link ) {
			$this->assertStringStartsWith( '<https://store.example.test/dianxiaomi-api/v1/orders?', $link );
		}
	}

	/** wp user meta delete, an import or a deleted account never clears the key lookup cache. */
	public function test_key_removed_outside_the_profile_stops_authenticating(): void {
		$this->serve( '/orders' );
		$this->assertSame( 200, http_response_code() );

		delete_user_meta( $this->user->ID, 'dianxiaomi_wp_api_key', $this->key );
		$data = json_decode( $this->serve( '/orders' ), true, 512, JSON_THROW_ON_ERROR );

		$this->assertSame( 401, http_response_code() );
		$this->assertArrayNotHasKey( 'orders', $data );
	}

	public function test_key_moved_to_another_account_follows_that_account(): void {
		$this->serve( '/orders' );
		delete_user_meta( $this->user->ID, 'dianxiaomi_wp_api_key', $this->key );
		$other = wp_insert_user(
			array(
				'user_login' => 'api-server-' . wp_generate_uuid4(),
				'user_pass'  => wp_generate_password( 32 ),
				'role'       => 'shop_manager',
			)
		);
		$this->assertIsInt( $other );
		add_user_meta( $other, 'dianxiaomi_wp_api_key', $this->key );
		try {
			$this->serve( '/orders' );
			$this->assertSame( 200, http_response_code() );
			$this->assertSame( $other, get_current_user_id() );
		} finally {
			wp_delete_user( $other );
		}
	}

	/** PHP parses a multipart body itself and leaves the raw body empty. */
	public function test_multipart_shipment_is_rejected_instead_of_ignored(): void {
		$order                     = $this->create_order();
		$this->orders              = array( $order );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['CONTENT_TYPE']   = 'multipart/form-data; boundary=dxm';
		$_POST                     = array( 'tracking_provider' => 'dhl', 'tracking_number' => 'MULTI1' );

		$data = json_decode( $this->serve( '/orders/' . $order->get_id() . '/ship' ), true, 512, JSON_THROW_ON_ERROR );

		$this->assertSame( 400, http_response_code() );
		$this->assertSame( 'dianxiaomi_api_invalid_json', $data['errors'][0]['code'] );
	}

	public static function json_bodies(): array {
		return array(
			'list of shipments'  => array( '[{"tracking_number":"LIST1"}]', false ),
			'list of values'     => array( '["LIST1"]', false ),
			'object'             => array( '{"tracking_number":"LIST1"}', true ),
			'empty object'       => array( '{}', true ),
			'empty PHP array'    => array( '[]', true ),
			'empty body'         => array( '', true ),
		);
	}

	/** A list carries no named field, so accepting it drops the shipment and still answers 200. */
	#[DataProvider( 'json_bodies' )]
	public function test_json_list_bodies_are_rejected( string $body, bool $accepted ): void {
		$parsed = ( new \Dianxiaomi_API_JSON_Handler() )->parse_body( $body );

		if ( $accepted ) {
			$this->assertSame( (array) json_decode( $body, true ), $parsed );
			return;
		}
		$this->assertInstanceOf( \WP_Error::class, $parsed );
		$this->assertSame( array( 'status' => 400 ), $parsed->get_error_data() );
	}

	public function test_authentication_messages_are_plain_text(): void {
		$this->key = '';
		$missing   = json_decode( $this->serve( '/orders' ), true, 512, JSON_THROW_ON_ERROR );
		$this->key = 'ck_unknown';
		$invalid   = json_decode( $this->serve( '/orders' ), true, 512, JSON_THROW_ON_ERROR );

		$this->assertSame( "Dianxiaomi's WordPress Key is missing", $missing['errors'][0]['message'] );
		$this->assertSame( "Dianxiaomi's WordPress API Key is invalid", $invalid['errors'][0]['message'] );
	}

	public static function legacy_requests(): array {
		return array(
			'unknown version'  => array( 'v2/orders/12/ship', false, 400 ),
			'missing version'  => array( 'orders', false, 400 ),
			'registered hook'  => array( 'dxm_registered', true, 200 ),
		);
	}

	/** An address without the right version falls through to the legacy endpoint, which records nothing. */
	#[DataProvider( 'legacy_requests' )]
	public function test_legacy_endpoint_reports_unhandled_requests( string $path, bool $registered, int $status ): void {
		global $wp;
		$handled = 0;
		if ( $registered ) {
			add_action(
				'woocommerce_api_' . $path,
				static function () use ( &$handled ): void {
					++$handled;
				}
			);
		}
		// The endpoint ends with die(). Leave through the last hook it fires.
		add_action(
			'all',
			static function ( string $hook ) use ( $path ): void {
				if ( 'woocommerce_api_' . $path === $hook && ! has_action( $hook ) ) {
					throw new \RuntimeException( 'legacy' );
				}
			}
		);
		if ( $registered ) {
			add_action(
				'woocommerce_api_' . $path,
				static function (): void {
					throw new \RuntimeException( 'legacy' );
				},
				20
			);
		}
		$wp->query_vars = array( 'dianxiaomi-api' => $path );
		$level          = ob_get_level();
		try {
			$this->get_plugin()->api->handle_api_requests();
			$this->fail( 'The legacy endpoint must fire its hook.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'legacy', $e->getMessage() );
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
		}
		$this->assertSame( $registered ? 1 : 0, $handled );
		$this->assertSame( $status, http_response_code() );
	}

	public static function competing_ids(): array {
		return array(
			'order'       => array( 'GET', '', false ),
			'notes'       => array( 'GET', '/notes', false ),
			'shipment'    => array( 'POST', '/ship', false ),
			'edit'        => array( 'PUT', '', false ),
			'repeated id' => array( 'GET', '', true ),
		);
	}

	/** The order in the address is the one the client named. A query parameter must not replace it. */
	#[DataProvider( 'competing_ids' )]
	public function test_query_id_does_not_replace_the_order_in_the_address( string $method, string $suffix, bool $repeated ): void {
		$this->orders = array( $this->create_order(), $this->create_order() );
		list( $named, $other ) = $this->orders;
		$named->add_order_note( 'Named order.' );
		$other->add_order_note( 'Other order.' );
		$_SERVER['REQUEST_METHOD'] = $method;
		$id                        = (string) $other->get_id();
		$_POST                     = $repeated ? array() : array( 'id' => $id );

		$data = json_decode( $this->serve( '/orders/' . $named->get_id() . $suffix, array( 'id' => $repeated ? array( $id ) : $id ) ), true, 512, JSON_THROW_ON_ERROR );

		$this->assertSame( 200, http_response_code() );
		if ( '/notes' === $suffix ) {
			$this->assertContains( 'Named order.', array_column( $data['order_notes'], 'note' ) );
			$this->assertNotContains( 'Other order.', array_column( $data['order_notes'], 'note' ) );
		} else {
			$this->assertSame( $named->get_id(), $data['order']['id'] );
		}
	}

	/** Run a whole request with the key in its header, as handle_api_requests() does before it exits. */
	private function serve( string $path, array $query = array() ): string {
		$api = $this->get_plugin()->api;
		wp_set_current_user( 0 );
		status_header( 200 );
		unset( $_SERVER['HTTP_DIANXIAOMI_WP_KEY'] );
		if ( '' !== $this->key ) {
			$_SERVER['HTTP_DIANXIAOMI_WP_KEY'] = $this->key;
		}
		$_SERVER['REQUEST_METHOD'] ??= 'GET';
		$_SERVER['REQUEST_URI']      = '/dianxiaomi-api/v1' . $path . ( $query ? '?' . http_build_query( $query ) : '' );
		$_GET                        = $query;
		$_REQUEST                    = array();
		remove_all_filters( 'dianxiaomi_api_check_authentication' );
		remove_all_filters( 'dianxiaomi_api_endpoints' );
		new \Dianxiaomi_API_Authentication();
		// PHP CLI keeps no header list.
		$api->server = new class( $path ) extends \Dianxiaomi_API_Server {
			public array $sent = array();

			public function header( string $key, string $value, bool $replace = true ): void {
				$this->sent[ $key ][] = $value;
			}
		};
		new \Dianxiaomi_API_Orders( $api->server );
		ob_start();
		try {
			$api->server->serve_request();
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
			$this->sent_headers = $api->server->sent;
		}
	}
}
