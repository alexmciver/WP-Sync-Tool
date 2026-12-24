<?php
defined( 'ABSPATH' ) || exit;

// LivePull's job is moving content between databases, so it reads and writes tables directly
// (always through $wpdb with prepared values). Results are never cached on purpose: each read
// must see the database as it is right now.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

/**
 * Builds the JSON payload describing one post or term's current state on this site.
 */
final class LivePull_Exporter {

	/** @var array{post:array<int,string>,term:array<int,string>} remote ID => sync ID */
	private $idmap = array( 'post' => array(), 'term' => array() );

	public static function post( $post_id ) {
		$e = new self();
		return $e->build_post( (int) $post_id );
	}

	public static function term( $term_id ) {
		$e = new self();
		return $e->build_term( (int) $term_id );
	}

	/** A pulled setting. Name-based, so it needs no ID mapping of its own. */
	public static function option( $name ) {
		$spec = LivePull_Config::option_spec( $name );
		if ( null === $spec ) {
			return null;
		}
		global $wpdb;
		$exists = null !== $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		if ( ! $exists ) {
			return true === $spec ? self::tombstone( 'option', LivePull_Config::option_sid( $name ) ) : null;
		}
		$value = get_option( $name );
		if ( is_array( $spec ) ) {
			$sub = array();
			foreach ( $spec as $k ) {
				if ( is_array( $value ) && array_key_exists( $k, $value ) ) {
					$sub[ $k ] = $value[ $k ];
				}
			}
			$value = $sub;
		}
		$e    = new self();
		$refs = LivePull_Config::option_refs( $name );
		if ( $refs ) {
			if ( is_array( $refs ) ) {
				foreach ( $refs as $k => $kind ) {
					if ( is_array( $value ) && isset( $value[ $k ] ) ) {
						foreach ( LivePull_Refs::ids_in_value( $value[ $k ] ) as $id ) {
							$e->remember_public( $kind, $id );
						}
					}
				}
			} else {
				foreach ( LivePull_Refs::ids_in_value( $value ) as $id ) {
					$e->remember_public( $refs, $id );
				}
			}
		}
		return array(
			'type'    => 'option',
			'sync_id' => LivePull_Config::option_sid( $name ),
			'option'  => array( 'name' => $name, 'mode' => true === $spec ? 'whole' : 'keys', 'value' => maybe_serialize( $value ), 'refs' => is_string( $refs ) ? $refs : '' ),
			'idmap'   => $e->idmap_public(),
		);
	}

	/** @internal */
	public function idmap_public() {
		return $this->idmap;
	}

	/**
	 * A comment or review. The commenter's IP address and browser are left out; the name,
	 * email and website come across (as they would with Copy everything).
	 */
	public static function comment( $comment_id ) {
		$c = get_comment( (int) $comment_id );
		if ( ! $c || ! LivePull_Logger::comment_syncable( $c ) || in_array( (string) $c->comment_approved, array( 'spam', 'trash', 'post-trashed' ), true ) ) {
			return null;
		}
		$meta    = array();
		$private = array_filter( array( (string) $c->comment_author_IP, (string) $c->comment_agent ) );
		foreach ( (array) get_comment_meta( $c->comment_ID ) as $k => $vals ) {
			if ( LivePull_Config::is_ignored_meta( $k ) || LivePull_Config::is_private_comment_meta( $k ) ) {
				continue;
			}
			// Anything else that recorded the commenter's IP address or browser stays on live too.
			foreach ( $private as $p ) {
				if ( false !== strpos( implode( "\n", array_map( 'strval', (array) $vals ) ), $p ) ) {
					continue 2;
				}
			}
			$meta[ $k ] = $vals;
		}
		$user = $c->user_id ? get_userdata( $c->user_id ) : false;
		return array(
			'type'        => 'comment',
			'sync_id'     => LivePull_Ids::for_comment( $c->comment_ID ),
			'post_sid'    => LivePull_Ids::for_post( $c->comment_post_ID ),
			'parent_sid'  => $c->comment_parent ? LivePull_Ids::for_comment( $c->comment_parent ) : '',
			'comment'     => array(
				'comment_author'       => $c->comment_author,
				'comment_author_email' => $c->comment_author_email,
				'comment_author_url'   => $c->comment_author_url,
				'comment_date'         => $c->comment_date,
				'comment_date_gmt'     => $c->comment_date_gmt,
				'comment_content'      => $c->comment_content,
				'comment_approved'     => (string) $c->comment_approved,
				'comment_type'         => $c->comment_type,
				'comment_karma'        => (int) $c->comment_karma,
				'user_login'           => $user ? $user->user_login : '',
				'user_email'           => $user ? $user->user_email : '',
			),
			'meta'        => $meta,
			'post_title'  => get_the_title( $c->comment_post_ID ),
		);
	}

	public static function tombstone( $type, $sid ) {
		return array( 'type' => $type, 'sync_id' => $sid, 'deleted' => true );
	}

	/**
	 * Read only: describe items without giving anything a new LivePull ID (copies kept for Put
	 * back are taken while WordPress is deleting things, when IDs may already be wiped).
	 */
	public static $read_only = false;

	private function remember( $kind, $id ) {
		$id = (int) $id;
		if ( $id <= 0 || isset( $this->idmap[ $kind ][ $id ] ) ) {
			return $id;
		}
		if ( self::$read_only ) {
			$sid = 'post' === $kind ? ( LivePull_Ids::for_post( $id, false ) ?: LivePull_Logger::deleted_sid( 'post', $id ) ) : ( LivePull_Ids::for_term( $id, false ) ?: LivePull_Logger::deleted_sid( 'term', $id ) );
		} else {
			$sid = 'post' === $kind ? LivePull_Ids::for_post( $id ) : LivePull_Ids::for_term( $id );
		}
		if ( $sid ) {
			$this->idmap[ $kind ][ $id ] = $sid;
		}
		return $id;
	}

	private function strip_meta( array $meta ) {
		foreach ( array_keys( $meta ) as $k ) {
			if ( LivePull_Config::is_ignored_meta( $k ) ) {
				unset( $meta[ $k ] );
			}
		}
		return $meta;
	}

	/** Record every ID referenced by ref meta keys. */
	private function collect_meta_refs( array $meta, array $ref_keys ) {
		foreach ( $ref_keys as $key => $kind ) {
			if ( empty( $meta[ $key ] ) ) {
				continue;
			}
			foreach ( $meta[ $key ] as $raw ) {
				foreach ( LivePull_Refs::ids_in_value( LivePull_Payload::unserialize( $raw ) ) as $id ) {
					$this->remember( $kind, $id );
				}
			}
		}
	}

	private function collect_content_refs( $content, $field ) {
		$self = $this;
		LivePull_Refs::walk_content(
			$content,
			function ( $kind, $id ) use ( $self ) {
				return $self->remember_public( $kind, $id );
			},
			$field
		);
	}

	/** @internal Closure access for PHP 7.4. */
	public function remember_public( $kind, $id ) {
		return $this->remember( $kind, $id );
	}

	private function build_post( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || 'auto-draft' === $post->post_status || ! LivePull_Config::recordable_post_type( $post->post_type ) ) {
			return null;
		}
		$sid      = self::$read_only ? ( LivePull_Ids::for_post( $post->ID, false ) ?: LivePull_Logger::deleted_sid( 'post', $post->ID ) ) : LivePull_Ids::for_post( $post->ID );
		if ( ! $sid ) {
			return null;
		}
		$meta     = $this->strip_meta( (array) get_post_meta( $post->ID ) );
		$ref_keys = LivePull_Refs::meta_ref_keys( $meta, 'post', $post->ID );

		$this->collect_meta_refs( $meta, $ref_keys );
		$this->collect_content_refs( $post->post_content, 'post_content' );
		$this->collect_content_refs( $post->post_excerpt, 'post_excerpt' );
		foreach ( LivePull_Refs::content_meta_keys() as $ck ) {
			if ( isset( $meta[ $ck ] ) ) {
				foreach ( (array) $meta[ $ck ] as $raw ) {
					$self = $this;
					LivePull_Refs::walk_value( LivePull_Payload::unserialize( $raw ), function ( $kind, $id ) use ( $self ) {
						return $self->remember_public( $kind, $id );
					}, $ck );
				}
			}
		}
		if ( $post->post_parent ) {
			$this->remember( 'post', $post->post_parent );
		}

		// Terms, by taxonomy, as sync IDs.
		$terms = array();
		foreach ( get_object_taxonomies( $post->post_type ) as $tax ) {
			if ( ! LivePull_Config::recordable_taxonomy( $tax ) ) {
				continue;
			}
			$ids = wp_get_object_terms( $post->ID, $tax, array( 'fields' => 'ids', 'orderby' => 'term_order' ) );
			if ( is_wp_error( $ids ) ) {
				continue;
			}
			$terms[ $tax ] = array();
			foreach ( $ids as $tid ) {
				$tsid = self::$read_only ? ( LivePull_Ids::for_term( $tid, false ) ?: LivePull_Logger::deleted_sid( 'term', $tid ) ) : LivePull_Ids::for_term( $tid );
				if ( $tsid ) {
					$terms[ $tax ][] = $tsid;
				}
			}
		}

		$author = $post->post_author ? get_userdata( $post->post_author ) : false;

		$payload = array(
			'type'    => 'post',
			'sync_id' => $sid,
			'remote_id' => $post->ID,
			'post'    => array(
				'post_type'         => $post->post_type,
				'post_status'       => $post->post_status,
				'post_title'        => $post->post_title,
				'post_content'      => $post->post_content,
				'post_excerpt'      => $post->post_excerpt,
				'post_name'         => $post->post_name,
				'post_date'         => $post->post_date,
				'post_date_gmt'     => $post->post_date_gmt,
				'post_modified'     => $post->post_modified,
				'post_modified_gmt' => $post->post_modified_gmt,
				'comment_status'    => $post->comment_status,
				'ping_status'       => $post->ping_status,
				'post_password'     => $post->post_password,
				'menu_order'        => (int) $post->menu_order,
				'post_mime_type'    => $post->post_mime_type,
				'post_parent'       => (int) $post->post_parent,
				'author_login'      => $author ? $author->user_login : '',
			),
			'meta'     => $meta,
			'ref_keys' => $ref_keys,
			'terms'    => $terms,
		);

		if ( 'attachment' === $post->post_type ) {
			$payload['files'] = $this->attachment_files( $post->ID, $meta );
		}

		$payload['idmap'] = $this->idmap;
		return $payload;
	}

	/** Every file belonging to an attachment: original, sizes, pre-scaled original. */
	private function attachment_files( $post_id, array $meta ) {
		$file = isset( $meta['_wp_attached_file'][0] ) ? $meta['_wp_attached_file'][0] : '';
		$url  = wp_get_attachment_url( $post_id );
		if ( ! $file || ! $url ) {
			return array();
		}
		$files    = array( array( 'path' => $file, 'url' => $url ) );
		$dir      = dirname( $file );
		$dir      = ( '.' === $dir ) ? '' : $dir . '/';
		$url_dir  = trailingslashit( dirname( $url ) );
		$metadata = isset( $meta['_wp_attachment_metadata'][0] ) ? LivePull_Payload::unserialize( $meta['_wp_attachment_metadata'][0] ) : array();
		$extra    = array();
		if ( is_array( $metadata ) ) {
			if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
				foreach ( $metadata['sizes'] as $size ) {
					if ( ! empty( $size['file'] ) ) {
						$extra[] = $size['file'];
					}
				}
			}
			if ( ! empty( $metadata['original_image'] ) ) {
				$extra[] = $metadata['original_image'];
			}
		}
		foreach ( array_unique( $extra ) as $name ) {
			$files[] = array( 'path' => $dir . $name, 'url' => $url_dir . rawurlencode( $name ) );
		}
		// Media offloaded to S3/a CDN (WP Offload Media and similar) is fetched from wherever
		// WordPress says it lives; the normal uploads address is kept as a second try, and the
		// other way round.
		$uploads = wp_get_upload_dir();
		foreach ( $files as &$f ) {
			$local = $uploads['baseurl'] . '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $f['path'] ) ) );
			if ( $local !== $f['url'] ) {
				$f['alt'] = $local;
			}
		}
		unset( $f );
		return $files;
	}

	private function build_term( $term_id ) {
		$term = get_term( $term_id );
		if ( ! $term || is_wp_error( $term ) || ! LivePull_Config::recordable_taxonomy( $term->taxonomy ) ) {
			return null;
		}
		$sid      = self::$read_only ? ( LivePull_Ids::for_term( $term->term_id, false ) ?: LivePull_Logger::deleted_sid( 'term', $term->term_id ) ) : LivePull_Ids::for_term( $term->term_id );
		if ( ! $sid ) {
			return null;
		}
		$meta     = $this->strip_meta( (array) get_term_meta( $term->term_id ) );
		$ref_keys = LivePull_Refs::meta_ref_keys( $meta, 'term', $term->term_id );
		$this->collect_meta_refs( $meta, $ref_keys );
		$desc_kind = LivePull_Refs::description_kind( $term->taxonomy );
		if ( $desc_kind ) {
			foreach ( LivePull_Refs::ids_in_value( LivePull_Payload::unserialize( $term->description ) ) as $rid ) {
				$this->remember( $desc_kind, $rid );
			}
		} else {
			$this->collect_content_refs( $term->description, 'term_description' );
		}
		$wc_attr = null;
		if ( 0 === strpos( $term->taxonomy, 'pa_' ) && function_exists( 'wc_attribute_taxonomy_id_by_name' ) ) {
			$a = wc_get_attribute( wc_attribute_taxonomy_id_by_name( $term->taxonomy ) );
			if ( $a ) {
				$wc_attr = array( 'name' => $a->name, 'slug' => substr( $a->slug, 3 ), 'type' => $a->type, 'order_by' => $a->order_by, 'has_archives' => (bool) $a->has_archives );
			}
		}
		if ( $term->parent ) {
			$this->remember( 'term', $term->parent );
		}
		$out = array(
			'type'      => 'term',
			'sync_id'   => $sid,
			'remote_id' => $term->term_id,
			'term'      => array(
				'taxonomy'    => $term->taxonomy,
				'name'        => $term->name,
				'slug'        => $term->slug,
				'description' => $term->description,
				'parent'      => (int) $term->parent,
			),
			'meta'      => $meta,
			'ref_keys'  => $ref_keys,
			'wc_attribute' => $wc_attr,
			'idmap'     => $this->idmap,
		);
		if ( 'nav_menu' === $term->taxonomy && ! self::$read_only ) {
			// Every link in it, so the other site can tell which of its own are out of date.
			$out['menu_items'] = array_values( array_filter( array_map( array( 'LivePull_Ids', 'for_post' ), LivePull_Importer::menu_link_ids( $term->term_id ) ) ) );
		}
		return $out;
	}
}

/**
 * Helpers shared by exporter and importer.
 */
final class LivePull_Payload {

	/**
	 * Unserialize without ever instantiating classes from remote data (object injection safe).
	 * Objects come back as __PHP_Incomplete_Class and re-serialize unchanged.
	 */
	public static function unserialize( $raw ) {
		if ( ! is_string( $raw ) || ! is_serialized( $raw ) ) {
			return $raw;
		}
		// Plain stdClass objects are safe (no methods); anything else stays an inert placeholder.
		$value = @unserialize( trim( $raw ), array( 'allowed_classes' => array( 'stdClass' ) ) ); // phpcs:ignore
		return ( false === $value && 'b:0;' !== trim( $raw ) ) ? $raw : $value;
	}

	/**
	 * True when a value (or a stored, possibly serialized, string) holds an object of any class
	 * other than stdClass. Such data is never saved: WordPress unserializes stored values without
	 * a class restriction, so it would create that object (and run its code) on the next read.
	 *
	 * @param mixed $value A value, or a stored string that may be serialized.
	 * @return bool
	 */
	public static function has_foreign_object( $value ) {
		if ( is_string( $value ) ) {
			if ( ! is_serialized( $value ) ) {
				return false;
			}
			// Cheap first check: no object or custom-serialized token at all.
			if ( ! preg_match( '/(?:^|[;{}])\s*[OC]:\d+:"/', $value ) ) {
				return false;
			}
			$value = self::unserialize( $value );
			if ( is_string( $value ) ) {
				return true; // Looked like an object but couldn't be read: refuse rather than store it raw.
			}
		}
		if ( is_object( $value ) && ! ( $value instanceof stdClass ) ) {
			return true;
		}
		if ( is_array( $value ) || $value instanceof stdClass ) {
			foreach ( (array) $value as $v ) {
				if ( self::has_foreign_object( $v ) ) {
					return true;
				}
			}
		}
		return false;
	}
}
