<?php
/**
 * Integration regression for the plugin selector on the settings page.
 *
 * @package Dianxiaomi\Tests\Integration
 */

declare(strict_types=1);

namespace Dianxiaomi\Tests\Integration;

class SettingsPluginSelectTest extends TestCase {
	public function test_active_plugin_is_a_selectable_option_after_loading_settings(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/template.php';
		$original = get_option( 'dianxiaomi_option_name' );
		$globals = array();
		foreach ( array( 'wp_settings_sections', 'wp_settings_fields', 'wp_registered_settings', 'new_allowed_options', 'new_whitelist_options' ) as $name ) {
			$globals[ $name ] = array( array_key_exists( $name, $GLOBALS ), $GLOBALS[ $name ] ?? null );
		}
		$settings = new \Dianxiaomi_Settings();
		try {
			update_option( 'dianxiaomi_option_name', array( 'plugin' => 'dianxiaomi' ) );
			$settings->page_init();
			ob_start();
			try {
				$settings->create_admin_page();
				$html = ob_get_contents();
			} finally {
				ob_end_clean();
			}
			$document = new \DOMDocument();
			$previous_errors = libxml_use_internal_errors( true );
			try {
				$document->loadHTML( $html );
			} finally {
				libxml_clear_errors();
				libxml_use_internal_errors( $previous_errors );
			}
			$xpath = new \DOMXPath( $document );
			$matches = $xpath->query( '//select[@id="plugin"]/option[@value="dianxiaomi"]' );
			$this->assertSame( 1, $matches->length, 'The settings selector needs an option element, not escaped HTML text.' );
			$this->assertSame( 'Dianxiaomi', $matches->item( 0 )->textContent );
			$this->assertTrue( $matches->item( 0 )->hasAttribute( 'selected' ) );
		} finally {
			foreach ( \Dianxiaomi_Settings::get_subscribed_events() as $hook => $callback ) {
				remove_action( $hook, array( $settings, $callback ) );
			}
			unregister_setting( 'dianxiaomi_option_group', 'dianxiaomi_option_name' );
			foreach ( $globals as $name => [ $existed, $value ] ) {
				if ( $existed ) {
					$GLOBALS[ $name ] = $value;
				} else {
					unset( $GLOBALS[ $name ] );
				}
			}
			if ( false === $original ) {
				delete_option( 'dianxiaomi_option_name' );
			} else {
				update_option( 'dianxiaomi_option_name', $original );
			}
		}
	}

	/**
	 * The custom domain is a URL prefix. Saving it must keep percent-encoding and a schemeless host.
	 */
	public function test_custom_domain_save_keeps_percent_encoding(): void {
		$settings = new \Dianxiaomi_Settings();
		try {
			$encoded = 'https://track.example.com/search?q=order%2F123&num=';
			$saved   = $settings->sanitize(
				array(
					'custom_domain' => $encoded,
					'plugin'        => 'dianxiaomi',
				)
			);
			$this->assertSame( $encoded, $saved['custom_domain'] );

			$schemeless = $settings->sanitize( array( 'custom_domain' => 'track.example.com/?num=' ) );
			$this->assertSame( 'track.example.com/?num=', $schemeless['custom_domain'] );

			$tracker = $settings->sanitize( array( 'custom_domain' => 'https://t.17track.net/en#nums=' ) );
			$this->assertSame( 'https://t.17track.net/en#nums=', $tracker['custom_domain'] );

			$tagged = $settings->sanitize(
				array( 'custom_domain' => '<script>alert(1)</script>https://track.example/?num=' )
			);
			$this->assertIsString( $tagged['custom_domain'] );
			$this->assertStringNotContainsString( '<', $tagged['custom_domain'] );
			$this->assertStringContainsString( 'https://track.example/?num=', $tagged['custom_domain'] );

			$order = $this->create_order();
			$this->set_tracking_info( $order, 'ups', 'ENC1', 'UPS' );
			$plugin                   = $this->get_plugin();
			$plugin->plugin           = 'dianxiaomi';
			$plugin->use_track_button = false;
			$plugin->custom_domain    = $saved['custom_domain'];
			ob_start();
			$plugin->display_tracking_info( $order->get_id() );
			$html = (string) ob_get_clean();
			$this->assertStringContainsString( 'order%2F123', $html );
			$this->assertStringContainsString( 'num=ENC1', $html );
			$this->assertStringNotContainsString( 'order123', $html );
		} finally {
			foreach ( \Dianxiaomi_Settings::get_subscribed_events() as $hook => $callback ) {
				remove_action( $hook, array( $settings, $callback ) );
			}
		}
	}

	public function test_empty_custom_domain_field_matches_the_storefront_tracker(): void {
		$this->assertSettingsHtml(
			array( 'plugin' => 'dianxiaomi' ),
			function ( \DOMXPath $xpath ): void {
				$matches = $xpath->query( '//input[@id="custom_domain"]' );
				$this->assertSame( 1, $matches->length );
				$this->assertSame( 'https://t.17track.net/en#nums=', $matches->item( 0 )->getAttribute( 'value' ) );
			}
		);
	}

	public function test_track_button_checkbox_stays_checked_for_stored_string_one(): void {
		$this->assertSettingsHtml(
			array(
				'plugin'           => 'dianxiaomi',
				'use_track_button' => '1',
			),
			function ( \DOMXPath $xpath ): void {
				$matches = $xpath->query( '//input[@id="use_track_button" and @checked]' );
				$this->assertSame( 1, $matches->length, 'A stored "1" enables the track button and must render checked.' );
			}
		);
	}

	public function test_shipment_tracking_plugin_is_selectable_when_active(): void {
		$reflection = new \ReflectionClass( \Dianxiaomi_Dependencies::class );
		$property   = $reflection->getProperty( 'active_plugins' );
		$original_plugins = $property->getValue();
		$property->setValue(
			null,
			array_merge(
				is_array( $original_plugins ) ? $original_plugins : array(),
				array( 'woocommerce-shipment-tracking/woocommerce-shipment-tracking.php' )
			)
		);
		try {
			$this->assertSettingsHtml(
				array( 'plugin' => 'wc-shipment-tracking' ),
				function ( \DOMXPath $xpath ): void {
					$matches = $xpath->query( '//select[@id="plugin"]/option[@value="wc-shipment-tracking"]' );
					$this->assertSame( 1, $matches->length );
					$this->assertSame( 'WooCommerce Shipment Tracking', $matches->item( 0 )->textContent );
					$this->assertTrue( $matches->item( 0 )->hasAttribute( 'selected' ) );
				}
			);
		} finally {
			$property->setValue( null, $original_plugins );
		}
	}

	/**
	 * A second download installs as "dianxiaomi-1". Losing the option there would hide the tracking on the next save.
	 */
	public function test_plugin_stays_selectable_from_a_renamed_folder(): void {
		global $wp_plugin_paths;
		$original_paths   = $wp_plugin_paths;
		$property         = new \ReflectionProperty( \Dianxiaomi_Dependencies::class, 'active_plugins' );
		$original_plugins = $property->getValue();
		$wp_plugin_paths  = array( wp_normalize_path( WP_PLUGIN_DIR . '/dianxiaomi-1' ) => wp_normalize_path( dirname( DIANXIAOMI_FILE ) ) );
		$property->setValue( null, array( 'woocommerce/woocommerce.php', plugin_basename( DIANXIAOMI_FILE ) ) );
		try {
			$this->assertSame( 'dianxiaomi-1/dianxiaomi.php', plugin_basename( DIANXIAOMI_FILE ) );
			$this->assertSettingsHtml(
				array( 'plugin' => 'dianxiaomi' ),
				function ( \DOMXPath $xpath ): void {
					$this->assertSame( 1, $xpath->query( '//select[@id="plugin"]/option[@value="dianxiaomi" and @selected]' )->length );
				}
			);
		} finally {
			$property->setValue( null, $original_plugins );
			$wp_plugin_paths = $original_paths;
		}
	}

	/**
	 * @param array<string, mixed>    $options
	 * @param callable(\DOMXPath):void $assert
	 */
	private function assertSettingsHtml( array $options, callable $assert ): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/template.php';
		$original = get_option( 'dianxiaomi_option_name' );
		$globals  = array();
		foreach ( array( 'wp_settings_sections', 'wp_settings_fields', 'wp_registered_settings', 'new_allowed_options', 'new_whitelist_options' ) as $name ) {
			$globals[ $name ] = array( array_key_exists( $name, $GLOBALS ), $GLOBALS[ $name ] ?? null );
		}
		$settings = new \Dianxiaomi_Settings();
		try {
			update_option( 'dianxiaomi_option_name', $options );
			$settings->page_init();
			ob_start();
			try {
				$settings->create_admin_page();
				$html = ob_get_contents();
			} finally {
				ob_end_clean();
			}
			$document        = new \DOMDocument();
			$previous_errors = libxml_use_internal_errors( true );
			try {
				$document->loadHTML( (string) $html );
			} finally {
				libxml_clear_errors();
				libxml_use_internal_errors( $previous_errors );
			}
			$assert( new \DOMXPath( $document ) );
		} finally {
			foreach ( \Dianxiaomi_Settings::get_subscribed_events() as $hook => $callback ) {
				remove_action( $hook, array( $settings, $callback ) );
			}
			unregister_setting( 'dianxiaomi_option_group', 'dianxiaomi_option_name' );
			foreach ( $globals as $name => [ $existed, $value ] ) {
				if ( $existed ) {
					$GLOBALS[ $name ] = $value;
				} else {
					unset( $GLOBALS[ $name ] );
				}
			}
			if ( false === $original ) {
				delete_option( 'dianxiaomi_option_name' );
			} else {
				update_option( 'dianxiaomi_option_name', $original );
			}
		}
	}
}
