<?php
/**
 * Dianxiaomi API Authentication Class.
 *
 * @author      Dianxiaomi
 *
 * @category    API
 * @package     Dianxiaomi/API
 *
 * @since       1
 * @version     1.30
 */

declare(strict_types=1);

/** Alex 02/03/2024
 * Utilisation de tableaux courts :
 * Remplacement des array() par [] pour une syntaxe plus moderne et concise.
 * Opérateur null coalescent :
 * Utilisation de ?? pour gérer les cas o les indices de tableau ou les variables peuvent ne pas être définis.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
} // Exit if accessed directly

if ( ! function_exists( 'getallheaders' ) ) {
	/**
	 * Get all HTTP headers.
	 *
	 * @return array<string, string> HTTP headers.
	 */
	function getallheaders(): array {
		$headers = array();
		foreach ( $_SERVER as $name => $value ) {
			if ( is_string( $name ) && substr( $name, 0, 5 ) === 'HTTP_' ) {
				$header_key             = str_replace( ' ', '-', ucwords( strtolower( str_replace( '_', ' ', substr( $name, 5 ) ) ) ) );
				$headers[ $header_key ] = is_string( $value ) ? $value : '';
			}
		}
		return $headers;
	}
}
/**
 * Dianxiaomi API Authentication Class.
 *
 * @author      Dianxiaomi
 *
 * @category    API
 * @package     Dianxiaomi/API
 *
 * @since       1
 */
final class Dianxiaomi_API_Authentication {

	public function __construct() {
		add_filter( 'dianxiaomi_api_check_authentication', array( $this, 'authenticate' ), 0 );
	}

	public function authenticate( mixed $user ): WP_User|WP_Error {
		if ( '/' === get_dianxiaomi_instance()->api->server->path ) {
			return new WP_User( 0 );
		}

		try {
			$user = $this->perform_authentication();
		} catch ( Exception $e ) {
			// The message is escaped for HTML when thrown. The JSON response needs the plain text.
			$user = new WP_Error( 'dianxiaomi_api_authentication_error', wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ), array( 'status' => $e->getCode() ) );
		}

		return $user;
	}

	private function perform_authentication(): WP_User {
		$raw_headers  = getallheaders();
		$headers_json = wp_json_encode( $raw_headers );
		/** @var array<string, string> $headers */
		$headers = $headers_json ? json_decode( $headers_json, true ) : $raw_headers;
		if ( ! is_array( $headers ) ) {
			$headers = array();
		}
		// HTTP header names are case-insensitive, including when normalized by a proxy.
		$headers = array_change_key_case( $headers, CASE_LOWER );
		$key     = 'aftership_wp_key';
		$key1    = 'aftership-wp-key';
		$key2    = 'dianxiaomi-wp-key';
		$qskey   = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : null;
		// Vérification de la clé API
		$api_key = $headers[ $key ] ?? $headers[ $key1 ] ?? $headers[ $key2 ] ?? $qskey;
		if ( empty( $api_key ) || ! is_string( $api_key ) ) {
			throw new Exception( esc_html__( 'Dianxiaomi\'s WordPress Key is missing', 'dianxiaomi' ), 404 );
		}
		// Valider la clé API et obtenir l'utilisateur
		$user = $this->get_user_by_api_key( $api_key );
		// Génération du nonce si la clé API est valide
		$nonce             = isset( $_REQUEST['_wpnonce'] ) && is_string( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '';
		$_GET['_wpnonce']  = $nonce;
		$_POST['_wpnonce'] = $nonce;
		// Vérification du nonce pour les requêtes GET et POST
		// Vérification du nonce
		$wpnonce = '';
		if ( isset( $_GET['_wpnonce'] ) && is_string( $_GET['_wpnonce'] ) ) {
			$wpnonce = sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) );
		} elseif ( isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ) {
			$wpnonce = sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) );
		}
		if ( ! wp_verify_nonce( $wpnonce, 'dianxiaomi_action' ) ) {
			throw new Exception( esc_html__( 'Nonce verification failed', 'dianxiaomi' ), 403 );
		}
		return $user;
	}

	private function get_user_by_api_key( string $api_key ): WP_User {
		global $wpdb;
		$cache_key = 'dianxiaomi_user_' . md5( $api_key );
		$user_id   = wp_cache_get( $cache_key );
		// Only the profile form clears this entry. A persistent cache must not outlive a key removed elsewhere.
		if ( is_numeric( $user_id ) && ! in_array( $api_key, (array) get_user_meta( (int) $user_id, 'dianxiaomi_wp_api_key', false ), true ) ) {
			$user_id = false;
		}
		if ( false === $user_id ) {
			$user_id = get_users(
				array(
					'meta_key'   => 'dianxiaomi_wp_api_key',
					'meta_value' => $api_key,
					'number'     => 1,
					'fields'     => 'ID',
				)
			);
			$user_id = ! empty( $user_id ) ? $user_id[0] : false;
			if ( $user_id ) {
				wp_cache_set( $cache_key, $user_id, '', 3600 );
			}
		}
		if ( ! $user_id ) {
			throw new Exception( esc_html__( 'Dianxiaomi\'s WordPress API Key is invalid', 'dianxiaomi' ), 401 );
		}
		/** @var int|string $user_id */
		return new WP_User( (int) $user_id );
	}
}
