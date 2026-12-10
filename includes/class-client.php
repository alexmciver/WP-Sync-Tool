<?php
defined( 'ABSPATH' ) || exit;

/** Talks to the live site's endpoints. */
final class LivePull_Client {

	private $base;
	private $secret;
	/** Set for pushes: sent as X-LivePull-Push-Key instead of the read-only pull key. */
	private $push_key = '';
	/**
	 * One-hour Copy everything grant, sent as X-LivePull-Full-Copy.
	 *
	 * @var string
	 */
	private $full_grant = '';
	/** Address url_allowed() approved for the last non-live host, so the request uses exactly that. */
	private $pinned = null;

	public function __construct( $base, $secret ) {
		$this->base   = untrailingslashit( $base );
		$this->secret = $secret;
	}

	/** A client that talks to live's push endpoints with the push key (never the pull key). */
	public static function for_push( $base, $push_key ) {
		$c           = new self( $base, '' );
		$c->push_key = (string) $push_key;
		return $c;
	}

	/**
	 * Send a Copy everything grant code with later requests.
	 *
	 * @param string $token Grant code from live.
	 * @return self
	 */
	public function with_full_grant( $token ) {
		$this->full_grant = (string) $token;
		return $this;
	}

	/** @var array Extra request headers (e.g. a plugin-files grant). */
	private $extra = array();

	/**
	 * Send an extra LivePull header with requests from this client.
	 *
	 * @param string $name  Header name (X-LivePull-…).
	 * @param string $value Value.
	 * @return self
	 */
	public function with_header( $name, $value ) {
		if ( 0 === stripos( (string) $name, 'X-LivePull-' ) ) {
			$this->extra[ (string) $name ] = (string) $value;
		}
		return $this;
	}

	/**
	 * GET one of live's endpoints that answers with a file, saving it to $dest.
	 *
	 * @param string $route  Endpoint.
	 * @param array  $params Query.
	 * @param string $dest   File to write.
	 * @return true|WP_Error
	 */
	public function get_file( $route, array $params, $dest ) {
		wp_mkdir_p( dirname( $dest ) );
		$last = null;
		foreach ( $this->urls( $route, $params ) as $style => $url ) {
			$res = $this->fetch( $url, array( 'headers' => $this->headers(), 'timeout' => 300, 'stream' => true, 'filename' => $dest, 'sslverify' => self::sslverify() ), 'api' );
			if ( is_wp_error( $res ) ) {
				return new WP_Error( $res->get_error_code(), $res->get_error_message() . ' (' . $this->base . ')' );
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			if ( 200 === $code && '' !== (string) wp_remote_retrieve_header( $res, 'x-livepull-plugin' ) ) {
				update_option( 'livepull_remote_url_style', $style, false );
				return true;
			}
			// An error answer is JSON, written to the file instead of a zip.
			$body = wp_json_file_decode( $dest, array( 'associative' => true ) );
			wp_delete_file( $dest );
			if ( 404 === $code && isset( $body['code'] ) && 'rest_no_route' === $body['code'] ) {
				$last = new WP_Error( 'livepull_http_404', 'Live\'s LivePull can\'t send plugin files (it\'s older than 1.6.0, or it\'s the WordPress.org version). Update LivePull on live, or update this plugin by hand.', array( 'status' => 404 ) );
				continue;
			}
			$err = isset( $body['code'] ) && is_string( $body['code'] ) && preg_match( '/^livepull_[a-z0-9_]+$/', $body['code'] ) ? $body['code'] : 'livepull_http_' . $code;
			return new WP_Error( $err, isset( $body['message'] ) ? (string) $body['message'] : sprintf( 'Live answered with an error (HTTP %d) instead of the plugin.', $code ), array( 'status' => $code ) );
		}
		return $last ? $last : new WP_Error( 'livepull_download', 'Couldn\'t download from live.' );
	}

	private function headers() {
		$h = '' !== $this->push_key ? array( 'X-LivePull-Push-Key' => $this->push_key ) : array( 'X-LivePull-Key' => $this->secret );
		if ( '' !== $this->full_grant ) {
			$h['X-LivePull-Full-Copy'] = $this->full_grant;
		}
		$h += $this->extra;
		$h += array(
			'Accept'        => 'application/json',
			'X-LivePull-Site' => substr( LivePull_Config::site_key(), 0, 8 ), // So live leaves out changes this site pushed itself.
			'Cache-Control' => 'no-cache, no-store',
			'Pragma'        => 'no-cache',
		);
		if ( defined( 'LIVEPULL_REMOTE_BASIC_AUTH' ) && LIVEPULL_REMOTE_BASIC_AUTH ) {
			$h['Authorization'] = 'Basic ' . base64_encode( LIVEPULL_REMOTE_BASIC_AUTH ); // phpcs:ignore
		}
		return $h;
	}

	/**
	 * The two ways to reach the REST API. /wp-json/ is tried first because page caches
	 * almost always skip it; ?rest_route= works even without pretty permalinks.
	 */
	private function urls( $route, array $params ) {
		$params['_livepull'] = (string) microtime( true ); // Defeat caches that ignore headers.
		$pretty = add_query_arg( $params, $this->base . '/wp-json/livepull/v1/' . ltrim( $route, '/' ) );
		$plain  = add_query_arg( array_merge( array( 'rest_route' => '/livepull/v1/' . ltrim( $route, '/' ) ), $params ), $this->base . '/' );
		$order  = get_option( 'livepull_remote_url_style' ) === 'plain' ? array( 'plain' => $plain, 'pretty' => $pretty ) : array( 'pretty' => $pretty, 'plain' => $plain );
		return $order;
	}

	/** @return array|WP_Error */
	public function get( $route, array $params = array() ) {
		$last_error = null;
		foreach ( $this->urls( $route, $params ) as $style => $url ) {
			$res = $this->fetch( $url, array( 'headers' => $this->headers(), 'timeout' => 60, 'sslverify' => self::sslverify() ), 'api' );
			if ( is_wp_error( $res ) ) {
				// Network-level failure: the other URL style won't help.
				return new WP_Error( $res->get_error_code(), $res->get_error_message() . ' (' . $this->base . ')' );
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			$raw  = wp_remote_retrieve_body( $res );
			$body = json_decode( $raw, true );

			if ( ! is_array( $body ) ) {
				// HTML or empty: a cache, firewall or theme answered instead of WordPress's API.
				$snippet    = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( substr( $raw, 0, 3000 ) ) ) );
				$last_error = new WP_Error(
					'livepull_not_json',
					sprintf(
						'The live site returned a web page instead of data (HTTP %d%s). This is usually a page cache or firewall answering instead of WordPress. Exclude /wp-json/ and URLs containing rest_route= from caching on live (host cache, cache plugin, Cloudflare "Cache Everything" rules).',
						$code,
						$snippet ? ': "' . substr( $snippet, 0, 80 ) . '…"' : ''
					),
					array( 'status' => $code, 'url' => $url )
				);
				continue;
			}
			if ( 404 === $code && isset( $body['code'] ) && 'rest_no_route' === $body['code'] ) {
				$last_error = new WP_Error( 'livepull_http_404', 'WordPress on live answered, but LivePull isn\'t running there. Install and activate LivePull on the live site too (if live still has the older "WP Sync" plugin, replace it with LivePull).', array( 'status' => 404 ) );
				continue;
			}
			if ( 200 !== $code ) {
				$msg = isset( $body['message'] ) ? $body['message'] : 'HTTP ' . $code;
				// Keep LivePull's own reason from live (e.g. "not found", "list expired") so callers can act on it.
				$err = isset( $body['code'] ) && is_string( $body['code'] ) && preg_match( '/^livepull_[a-z0-9_]+$/', $body['code'] ) ? $body['code'] : 'livepull_http_' . $code;
				return new WP_Error( $err, $msg, array( 'status' => $code, 'url' => $url ) );
			}
			update_option( 'livepull_remote_url_style', $style, false );
			return $body;
		}
		return $last_error;
	}

	/**
	 * POST JSON to one of live's endpoints (pushes). Redirects are never followed: a POST
	 * that gets redirected is refused rather than re-sent somewhere else, and an https live
	 * site is only ever reached over https.
	 *
	 * @return array|WP_Error
	 */
	public function post( $route, array $body ) {
		if ( 'https' !== strtolower( (string) wp_parse_url( $this->base, PHP_URL_SCHEME ) ) && ! self::local_host( $this->base ) ) {
			return new WP_Error( 'livepull_push_http', 'Pushes only go to a live site over https, so the push key and your content are never sent unencrypted.' );
		}
		$json = wp_json_encode( $body );
		if ( false === $json ) {
			return new WP_Error( 'livepull_push_encode', 'Some content couldn\'t be packaged for sending (invalid characters).' );
		}
		$last_error = null;
		foreach ( $this->urls( $route, array() ) as $style => $url ) {
			$res = wp_remote_post( $url, array(
				'headers'     => array_merge( $this->headers(), array( 'Content-Type' => 'application/json' ) ),
				'body'        => $json,
				'timeout'     => 120,
				'redirection' => 0,
				'sslverify'   => self::sslverify(),
			) );
			if ( is_wp_error( $res ) ) {
				return new WP_Error( $res->get_error_code(), $res->get_error_message() . ' (' . $this->base . ')' );
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			if ( $code >= 300 && $code < 400 ) {
				return new WP_Error( 'livepull_redirect', 'The live site redirected the push to another address. LivePull doesn\'t follow redirects when sending content, so it stopped. Check the live site\'s address in the push code.' );
			}
			$raw  = wp_remote_retrieve_body( $res );
			$data = json_decode( $raw, true );
			if ( ! is_array( $data ) ) {
				$last_error = new WP_Error( 'livepull_not_json', sprintf( 'The live site returned a web page instead of data (HTTP %d). A firewall or cache may be blocking LivePull\'s requests to /wp-json/.', $code ), array( 'status' => $code ) );
				// Only a "not found" page means the request didn't arrive: try the other address
				// style. Anything else (an error page) may mean it did, so it's never sent twice.
				if ( 404 !== $code ) {
					return $last_error;
				}
				continue;
			}
			if ( 404 === $code && isset( $data['code'] ) && 'rest_no_route' === $data['code'] ) {
				$last_error = new WP_Error( 'livepull_http_404', 'The live site doesn\'t accept pushes: update LivePull on live to the same version as this site.', array( 'status' => 404 ) );
				continue;
			}
			if ( 200 !== $code ) {
				$msg = isset( $data['message'] ) ? (string) $data['message'] : 'HTTP ' . $code;
				$err = isset( $data['code'] ) && is_string( $data['code'] ) && preg_match( '/^livepull_[a-z0-9_]+$/', $data['code'] ) ? $data['code'] : 'livepull_http_' . $code;
				return new WP_Error( $err, $msg, array( 'status' => $code, 'data' => isset( $data['data'] ) ? $data['data'] : null ) );
			}
			update_option( 'livepull_remote_url_style', $style, false );
			return $data;
		}
		return $last_error;
	}

	/** localhost / 127.0.0.1 / *.test / *.local: development sites without https. */
	public static function local_host( $url ) {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		return in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true ) || (bool) preg_match( '/\.(test|local|localhost)$/', $host );
	}

	/**
	 * Media may come from the live site itself or a public CDN, but never from a private or
	 * internal address (a compromised or spoofed live site must not be able to make this
	 * server fetch things from its own network).
	 */
	private function url_allowed( $url ) {
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return false;
		}
		$host         = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$this->pinned = null;
		if ( $host && $host === strtolower( (string) wp_parse_url( $this->base, PHP_URL_HOST ) ) ) {
			return true;
		}
		if ( ! wp_http_validate_url( $url ) ) {
			return false;
		}
		// Also refuse link-local / reserved ranges WordPress's check lets through
		// (e.g. 169.254.169.254, which hands out credentials on cloud servers).
		$ip = filter_var( $host, FILTER_VALIDATE_IP ) ? $host : gethostbyname( $host );
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}
		if ( ! filter_var( $host, FILTER_VALIDATE_IP ) ) {
			$this->pinned = array( $host, $ip ); // Connect to the address that was checked, not a fresh lookup.
		}
		return true;
	}

	/** @return true|WP_Error */
	public function download( $url, $dest ) {
		if ( ! $this->url_allowed( $url ) ) {
			return new WP_Error( 'livepull_url', 'Refused to download from ' . wp_parse_url( $url, PHP_URL_HOST ) . ' (not the live site or a public address).' );
		}
		wp_mkdir_p( dirname( $dest ) );
		$tmp = $dest . '.livepull-part';
		$res = $this->fetch( $url, array( 'timeout' => 60, 'stream' => true, 'filename' => $tmp, 'sslverify' => self::sslverify() ), 'download' );
		if ( is_wp_error( $res ) ) {
			@unlink( $tmp ); // phpcs:ignore
			return $res;
		}
		$code = wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			@unlink( $tmp ); // phpcs:ignore
			return new WP_Error( 'livepull_download', 'HTTP ' . $code . ' for ' . LivePull_Config::scrub( $url ) );
		}
		if ( ! LivePull_Config::fs()->move( $tmp, $dest, true ) ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'livepull_download', 'Could not write ' . $dest );
		}
		return true;
	}

	/**
	 * GET with redirects followed one hop at a time, so every hop is checked:
	 * - 'api': only to the live site itself (http→https and www/non-www allowed), so the
	 *   key is never sent anywhere else.
	 * - 'download': every hop must pass url_allowed(); login details only go to the live host.
	 *
	 * @return array|WP_Error
	 */
	private function fetch( $url, array $args, $purpose ) {
		$args['redirection'] = 0;
		$api_headers         = isset( $args['headers'] ) ? $args['headers'] : array();
		$prev_scheme         = '';
		for ( $hop = 0; $hop <= 5; $hop++ ) {
			// A redirect never drops from https to http, whatever the starting address was
			// (http → https → http included), so credentials are never sent in clear text.
			if ( 'https' === $prev_scheme && 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ) {
				return new WP_Error( 'livepull_redirect', 'The live site redirected from https to plain http. LivePull won\'t follow a redirect that drops encryption, so it stopped. Check the live site\'s https setup.' );
			}
			$prev_scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
			if ( 'api' === $purpose ) {
				if ( 'https' === strtolower( (string) wp_parse_url( $this->base, PHP_URL_SCHEME ) ) && 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ) {
					return new WP_Error( 'livepull_redirect', 'The live site redirected from https to plain http. LivePull won\'t send its key over an unencrypted connection, so it stopped. Check the live site\'s https setup.' );
				}
				if ( ! $this->same_site( $url ) ) {
					return new WP_Error( 'livepull_redirect', sprintf( 'The live site redirected to a different address (%s). LivePull only sends its key to the live site, so it stopped. Check the live site\'s address in the connection settings.', (string) wp_parse_url( $url, PHP_URL_HOST ) ) );
				}
				$args['headers'] = $api_headers;
			} else {
				if ( ! $this->url_allowed( $url ) ) {
					return new WP_Error( 'livepull_url', 'Refused to download from ' . wp_parse_url( $url, PHP_URL_HOST ) . ' (not the live site or a public address).' );
				}
				$args['headers'] = $this->download_headers( $url );
			}
			$pin = null;
			if ( 'download' === $purpose && $this->pinned ) {
				list( $host, $ip ) = $this->pinned;
				$port = wp_parse_url( $url, PHP_URL_PORT );
				$port = $port ? $port : ( 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) ? 443 : 80 );
				$pin  = function ( $handle ) use ( $host, $port, $ip ) {
					curl_setopt( $handle, CURLOPT_RESOLVE, array( $host . ':' . $port . ':' . $ip ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- pins the checked address (DNS rebinding).
				};
				add_action( 'http_api_curl', $pin );
			}
			$res = wp_remote_get( $url, $args );
			if ( $pin ) {
				remove_action( 'http_api_curl', $pin );
			}
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$code     = (int) wp_remote_retrieve_response_code( $res );
			$location = wp_remote_retrieve_header( $res, 'location' );
			if ( $code < 300 || $code > 399 || ! $location ) {
				return $res;
			}
			if ( is_array( $location ) ) {
				$location = end( $location );
			}
			$url = WP_Http::make_absolute_url( $location, $url );
		}
		return new WP_Error( 'livepull_redirect', 'Too many redirects from ' . wp_parse_url( $url, PHP_URL_HOST ) . '.' );
	}

	/**
	 * Same site as live: same host, ignoring a leading "www.". http may move up to https but
	 * never down: if live's address is https, a redirect to http is refused, so the key and any
	 * basic-auth details are never sent unencrypted.
	 */
	private function same_site( $url ) {
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		if ( 'https' === strtolower( (string) wp_parse_url( $this->base, PHP_URL_SCHEME ) ) && 'https' !== $scheme ) {
			return false;
		}
		$strip  = function ( $h ) {
			$h = strtolower( (string) $h );
			return 0 === strpos( $h, 'www.' ) ? substr( $h, 4 ) : $h;
		};
		$a = $strip( wp_parse_url( $url, PHP_URL_HOST ) );
		return in_array( $scheme, array( 'http', 'https' ), true ) && '' !== $a
			&& $a === $strip( wp_parse_url( $this->base, PHP_URL_HOST ) )
			&& wp_parse_url( $url, PHP_URL_PORT ) === wp_parse_url( $this->base, PHP_URL_PORT );
	}

	private static function sslverify() {
		return defined( 'LIVEPULL_SSL_VERIFY' ) ? (bool) LIVEPULL_SSL_VERIFY : true;
	}

	private function download_headers( $url ) {
		// Only send basic auth to the live host itself, never to a CDN.
		// Never over plain http when live's address is https.
		if ( defined( 'LIVEPULL_REMOTE_BASIC_AUTH' ) && LIVEPULL_REMOTE_BASIC_AUTH
			&& wp_parse_url( $url, PHP_URL_HOST ) === wp_parse_url( $this->base, PHP_URL_HOST )
			&& ( 'https' === strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) || 'https' !== strtolower( (string) wp_parse_url( $this->base, PHP_URL_SCHEME ) ) ) ) {
			return array( 'Authorization' => 'Basic ' . base64_encode( LIVEPULL_REMOTE_BASIC_AUTH ) ); // phpcs:ignore
		}
		return array();
	}
}
