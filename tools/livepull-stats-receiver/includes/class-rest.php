<?php
defined( 'ABSPATH' ) || exit;

/**
 * POST /wp-json/livepull-stats/v1/ping
 *
 * Public, because LivePull sites aren't logged in here. So it is strict: a small body, a fixed
 * list of fields each checked against its own pattern, one accepted ping per site ID every six
 * hours, and a cap on how many new IDs can appear per hour. It reads nothing from the request
 * except the JSON body: no IP address, no headers, no user agent.
 */
final class LPStats_Rest {

	const MAX_BODY   = 2048;           // Bytes. A real message is about 200.
	const PER_SITE   = 6 * HOUR_IN_SECONDS;
	const NEW_PER_HR = 500;            // New IDs accepted per hour, whoever sends them.

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		register_rest_route(
			'livepull-stats/v1',
			'/ping',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'ping' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Check every field against the allowlist. Unknown fields are dropped (never stored); a
	 * missing or malformed known field rejects the whole message.
	 *
	 * @param mixed $data The decoded JSON.
	 * @return array|WP_Error The clean fields, or why not.
	 */
	public static function clean( $data ) {
		if ( ! is_array( $data ) || array() === $data || array_keys( $data ) === range( 0, count( $data ) - 1 ) ) {
			return new WP_Error( 'lpstats_shape', 'Expected a JSON object.', array( 'status' => 400 ) );
		}
		$strings = array(
			'site_id'  => '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
			'livepull' => '/^\d{1,3}\.\d{1,3}\.\d{1,3}(-[0-9A-Za-z.]{1,12})?$/',
			'wp'       => '/^\d{1,2}\.\d{1,2}(\.\d{1,2})?(-[0-9A-Za-z.]{1,12})?$/',
			'php'      => '/^\d{1,2}\.\d{1,2}(\.\d{1,3})?$/',
		);
		$enums   = array(
			'edition' => array( 'github', 'wordpress-org' ),
			'role'    => array( 'live', 'local', 'unknown' ),
		);
		$bools   = array( 'pull', 'push', 'full_copy' );
		$out     = array();
		foreach ( $strings as $key => $pattern ) {
			if ( ! isset( $data[ $key ] ) || ! is_string( $data[ $key ] ) || strlen( $data[ $key ] ) > 40 || ! preg_match( $pattern, $data[ $key ] ) ) {
				return new WP_Error( 'lpstats_field', 'Invalid or missing field: ' . $key, array( 'status' => 400 ) );
			}
			$out[ $key ] = $data[ $key ];
		}
		foreach ( $enums as $key => $allowed ) {
			if ( ! isset( $data[ $key ] ) || ! is_string( $data[ $key ] ) || ! in_array( $data[ $key ], $allowed, true ) ) {
				return new WP_Error( 'lpstats_field', 'Invalid or missing field: ' . $key, array( 'status' => 400 ) );
			}
			$out[ $key ] = $data[ $key ];
		}
		foreach ( $bools as $key ) {
			if ( ! isset( $data[ $key ] ) || ! is_bool( $data[ $key ] ) ) {
				return new WP_Error( 'lpstats_field', 'Invalid or missing field: ' . $key, array( 'status' => 400 ) );
			}
			$out[ $key ] = $data[ $key ];
		}
		return $out;
	}

	public static function ping( WP_REST_Request $request ) {
		$body = (string) $request->get_body();
		if ( strlen( $body ) > self::MAX_BODY ) {
			return new WP_Error( 'lpstats_size', 'Too large.', array( 'status' => 413 ) );
		}
		$clean = self::clean( json_decode( $body, true, 4 ) );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}

		$limit = 'lpstats_seen_' . md5( $clean['site_id'] );
		if ( false !== get_transient( $limit ) ) {
			return new WP_Error( 'lpstats_rate', 'Already received recently.', array( 'status' => 429 ) );
		}
		if ( ! LPStats_Store::known( $clean['site_id'] ) ) {
			$hour = 'lpstats_new_' . gmdate( 'YmdH' );
			$n    = (int) get_transient( $hour );
			if ( $n >= self::NEW_PER_HR ) {
				return new WP_Error( 'lpstats_busy', 'Try again later.', array( 'status' => 429 ) );
			}
			set_transient( $hour, $n + 1, 2 * HOUR_IN_SECONDS );
		}
		if ( ! LPStats_Store::upsert( $clean ) ) {
			return new WP_Error( 'lpstats_store', 'Could not save.', array( 'status' => 500 ) );
		}
		set_transient( $limit, 1, self::PER_SITE );

		$response = new WP_REST_Response( array( 'ok' => true ), 200 );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}
}
