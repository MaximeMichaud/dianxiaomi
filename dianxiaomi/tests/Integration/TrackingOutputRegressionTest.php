<?php
/**
 * Regression tests for the tracking details customers read on their order page and in emails.
 *
 * @package Dianxiaomi\Tests\Integration
 */

declare(strict_types=1);

namespace Dianxiaomi\Tests\Integration;

/**
 * Test the tracking output of the order page and of the WooCommerce emails.
 */
class TrackingOutputRegressionTest extends TestCase {

	/** @var array{plugin: string, use_track_button: bool, custom_domain: string} */
	private array $plugin_state;

	/** @var mixed */
	private $saved_options;

	protected function set_up(): void {
		parent::set_up();
		$plugin              = $this->get_plugin();
		$this->saved_options = get_option( 'dianxiaomi_option_name' );
		$this->plugin_state  = array(
			'plugin'           => $plugin->plugin,
			'use_track_button' => $plugin->use_track_button,
			'custom_domain'    => $plugin->custom_domain,
		);

		$plugin->plugin           = 'dianxiaomi';
		$plugin->use_track_button = true;
		$plugin->custom_domain    = 'https://track.example.com/?num=';

		// Tests that restore a hook snapshot can drop the hooks of the mailer singleton.
		$details = array( WC()->mailer(), 'order_details' );
		if ( false === has_action( 'woocommerce_email_order_details', $details ) ) {
			add_action( 'woocommerce_email_order_details', $details, 10, 4 );
		}
	}

	protected function tear_down(): void {
		$plugin                   = $this->get_plugin();
		$plugin->plugin           = $this->plugin_state['plugin'];
		$plugin->use_track_button = $this->plugin_state['use_track_button'];
		$plugin->custom_domain    = $this->plugin_state['custom_domain'];
		if ( false === $this->saved_options ) {
			delete_option( 'dianxiaomi_option_name' );
		} else {
			update_option( 'dianxiaomi_option_name', $this->saved_options );
		}
		parent::tear_down();
	}

	/**
	 * Output of the customer order page hook.
	 */
	private function order_page( \WC_Order $order ): string {
		ob_start();
		$this->get_plugin()->display_tracking_info( $order->get_id() );
		return (string) ob_get_clean();
	}

	/**
	 * Body of the "completed order" email, as WooCommerce sends it.
	 */
	private function completed_email( \WC_Order $order, string $type ): string {
		$email             = clone WC()->mailer()->get_emails()['WC_Email_Customer_Completed_Order'];
		$email->object     = $order;
		$email->email_type = $type;
		return $email->get_content();
	}

	/**
	 * Decoded link targets found in some HTML.
	 *
	 * @return array<int, string>
	 */
	private function links( string $html ): array {
		preg_match_all( '#<a [^>]*href="([^"]*)"#', $html, $matches );
		return array_map( static fn( string $url ): string => html_entity_decode( $url, ENT_QUOTES, 'UTF-8' ), $matches[1] );
	}

	public function test_special_characters_of_a_tracking_number_reach_the_tracker(): void {
		$order = $this->create_order();
		$this->set_tracking_info( $order, 'ups', 'AB 12&x=3#4+5/6中', 'UPS' );

		$links = $this->links( $this->order_page( $order ) );

		$this->assertCount( 2, $links );
		foreach ( $links as $link ) {
			$query = array();
			parse_str( (string) wp_parse_url( $link, PHP_URL_QUERY ), $query );
			$this->assertSame( array( 'num' => 'AB 12&x=3#4+5/6中' ), $query );
		}
	}

	public function test_special_characters_of_shipment_tracking_numbers_reach_the_tracker(): void {
		$listed = $this->create_order();
		$listed->update_meta_data( '_wc_shipment_tracking_items', array( array( 'tracking_provider' => 'ups', 'tracking_number' => 'AB&1#2' ) ) );
		$listed->save();
		$legacy = $this->create_order();
		$legacy->update_meta_data( '_tracking_number', 'ups#AB&1+2:75 001' );
		$legacy->save();
		$this->get_plugin()->plugin = 'wc-shipment-tracking';

		$this->assertSame( array( 'https://track.example.com/?num=AB%261%232' ), $this->links( $this->order_page( $listed ) ) );
		$this->assertSame( array( 'https://track.example.com/?num=AB%261%2B2:75%20001' ), $this->links( $this->order_page( $legacy ) ) );
	}

	public function test_tracking_domain_with_a_port_keeps_its_host(): void {
		$order = $this->create_order();
		$this->set_tracking_info( $order, 'ups', 'PORT1', 'UPS' );
		$this->get_plugin()->custom_domain = 'track.example.com:8443/?num=';

		$this->assertSame(
			array( '//track.example.com:8443/?num=PORT1', '//track.example.com:8443/?num=PORT1' ),
			$this->links( $this->order_page( $order ) )
		);
	}

	public function test_track_button_keeps_a_host_followed_by_a_path_and_courier_fields(): void {
		$order = $this->create_order();
		$this->set_tracking_info( $order, 'postnl', 'NL1', 'PostNL Domestic' );
		$order->update_meta_data( '_dianxiaomi_tracking_postal', '1011AB' );
		$order->update_meta_data( '_dianxiaomi_tracking_required_fields', 'tracking_postal_code' );
		$order->save();
		$this->get_plugin()->custom_domain = 'track.example.com/parcel/';

		$this->assertSame(
			array( '//track.example.com/parcel/NL1:1011AB', '//track.example.com/parcel/NL1:1011AB' ),
			$this->links( $this->order_page( $order ) )
		);
	}

	public function test_email_tracking_link_is_absolute_without_a_domain_scheme(): void {
		$order = $this->create_order();
		$this->set_tracking_info( $order, 'ups', 'MAIL1', 'UPS' );

		foreach ( array( 'track.example.com/?num=', '//track.example.com/?num=' ) as $domain ) {
			$this->get_plugin()->custom_domain = $domain;
			$this->assertContains( 'https://track.example.com/?num=MAIL1', $this->links( $this->completed_email( $order, 'html' ) ) );
		}
	}

	public function test_plain_text_tracking_number_ends_its_own_line(): void {
		$order = $this->create_order();
		$this->set_tracking_info( $order, 'ups', '1ZLINE', 'UPS' );

		$this->assertMatchesRegularExpression( '/^Tracking number is 1ZLINE$/m', $this->completed_email( $order, 'plain' ) );
	}

	public function test_plain_text_email_survives_a_less_than_sign_in_the_message(): void {
		$order = $this->create_order();
		$this->set_tracking_info( $order, 'ups', '1ZLESS', 'UPS' );
		$settings = new \Dianxiaomi_Settings();
		update_option(
			'dianxiaomi_option_name',
			$settings->sanitize(
				array(
					'plugin'          => 'dianxiaomi',
					'track_message_1' => 'Delivered in <5 days via ',
					'track_message_2' => 'Tracking number is ',
				)
			)
		);

		$email = $this->completed_email( $order, 'plain' );

		$this->assertStringContainsString( 'Delivered in <5 days via UPS', $email );
		$this->assertStringContainsString( 'Tracking number is 1ZLESS', $email );
		$this->assertStringContainsStringIgnoringCase( 'Order #' . $order->get_order_number(), $email );
	}

	/**
	 * WooCommerce 10.7 gives its sample order the ID 12345, which can belong to a real order.
	 */
	public function test_email_preview_does_not_show_the_tracking_of_a_real_order(): void {
		global $wpdb;
		$order = wc_get_order( 12345 );
		if ( ! $order instanceof \WC_Order ) {
			// phpcs:ignore WordPress.DB -- Test fixture.
			$wpdb->query( "ALTER TABLE {$wpdb->posts} AUTO_INCREMENT = 12345" );
			$order = $this->create_order();
		}
		$this->assertSame( 12345, $order->get_id() );
		$this->set_tracking_info( $order, 'ups', '1ZOTHERCUSTOMER', 'UPS' );

		$preview = wc_get_container()->get( \Automattic\WooCommerce\Internal\Admin\EmailPreview\EmailPreview::class );
		$preview->set_email_type( 'WC_Email_Customer_Completed_Order' );
		$content = $preview->render();

		$this->assertStringContainsString( '12345', $content );
		$this->assertStringNotContainsString( '1ZOTHERCUSTOMER', $content );
	}

	/**
	 * Releases before 1.6.2 stored the ship date as midnight UTC.
	 */
	public function test_ship_dates_saved_as_utc_midnight_keep_their_day_west_of_utc(): void {
		$timezone = get_option( 'timezone_string' );
		update_option( 'timezone_string', 'America/Toronto' );
		try {
			$order = $this->create_order();
			$this->set_tracking_info( $order, 'deutsch-post', 'DE1', 'Deutsche Post' );
			$order->update_meta_data( '_dianxiaomi_tracking_shipdate', (string) strtotime( '2025-12-01' ) );
			$order->update_meta_data( '_dianxiaomi_tracking_required_fields', 'tracking_ship_date' );
			$order->save();

			$page = $this->order_page( $order );
			ob_start();
			$this->get_plugin()->meta_box( $order );
			$meta_box = (string) ob_get_clean();
			$site_day = dianxiaomi_wpdate( 'Y-m-d H:i', ( new \DateTimeImmutable( '2025-12-01', wp_timezone() ) )->getTimestamp() );
		} finally {
			update_option( 'timezone_string', $timezone );
		}

		$this->assertStringContainsString( '(Monday 1st December 2025)', $page );
		$this->assertStringContainsString( 'value="2025-12-01"', $meta_box );
		$this->assertSame( '2025-12-01 00:00', $site_day );
	}

	public function test_ship_date_has_no_english_ordinal_in_another_language(): void {
		$french      = static fn(): string => 'fr_FR';
		$date_format = get_option( 'date_format' );
		$order       = $this->create_order();
		$this->set_tracking_info( $order, 'deutsch-post', 'DE2', 'Deutsche Post' );
		$order->update_meta_data( '_dianxiaomi_tracking_shipdate', (string) strtotime( '2024-06-01 12:00:00' ) );
		$order->update_meta_data( '_dianxiaomi_tracking_required_fields', 'tracking_ship_date' );
		$order->save();

		update_option( 'date_format', 'j F Y' );
		add_filter( 'locale', $french );
		try {
			$page = $this->order_page( $order );
		} finally {
			remove_filter( 'locale', $french );
			update_option( 'date_format', $date_format );
		}

		$this->assertStringContainsString( '(1 June 2024)', $page );
	}

	public function test_track_button_styles_stay_inside_the_widget(): void {
		$order = $this->create_order();
		$this->set_tracking_info( $order, 'ups', 'STYLE1', 'UPS' );

		$this->assertSame( 1, preg_match( '#<style>(.*?)</style>#s', $this->order_page( $order ), $style ) );
		preg_match_all( '/([^{}]+)\{/', $style[1], $rules );
		$leaking = array();
		foreach ( explode( ',', implode( ',', $rules[1] ) ) as $selector ) {
			if ( preg_match( '/tracking-|trackdog/', $selector ) !== 1 ) {
				$leaking[] = trim( $selector );
			}
		}

		$this->assertSame( array(), $leaking );
	}
}
