<?php
/**
 * PAC_Pusher — Create or update WordPress posts from parsed PAC_File objects.
 *
 * @package Pages_as_Code
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PAC_Pusher {

	/**
	 * Push a parsed file to WordPress: carry out what PAC_Decision says. A refusal writes nothing.
	 *
	 * @param PAC_File $file Parsed file.
	 * @param array    $args {
	 *     Optional.
	 *
	 *     @type bool $force   Write over what was changed in WordPress since pac's last push.
	 *     @type bool $dry_run Decide, and write nothing.
	 * }
	 * @return array|WP_Error Result: status, id (0: not made), slug, title, file, post_type, css, js, changed (what was written).
	 */
	public static function push( PAC_File $file, $args = array() ) {
		$parent_id = 0;
		if ( '' !== $file->parent ) {
			$parent_id = self::resolve_parent( $file->parent, $file->post_type );
			if ( is_wp_error( $parent_id ) ) {
				return $parent_id;
			}
		}

		$post     = self::find_post_by_slug( $file->slug, $file->post_type );
		$wanted   = self::wanted( $file, $parent_id, $post ? $post->ID : 0 );
		$standing = $post ? self::standing( $post, array_keys( $wanted->meta ) ) : null;
		$decision = PAC_Decision::on( $wanted, $standing, ! empty( $args['force'] ) );
		if ( PAC_Decision::REFUSE === $decision->status ) {
			return self::refusal( $decision, $post );
		}

		$id = $post ? $post->ID : 0;
		// Nothing to write, and pac's own record of the post is already about this file: leave the post untouched.
		$recorded = PAC_Decision::NOTHING === $decision->status && $standing->as_pushed && null !== $standing->written && $standing->file_hash === $file->hash;
		if ( empty( $args['dry_run'] ) && ! $recorded ) {
			$id = self::write( $id, $file, $wanted, $decision );
			if ( is_wp_error( $id ) ) {
				return $id;
			}
		}
		return array(
			'status'    => $decision->status,
			'id'        => $id,
			'slug'      => $file->slug,
			'title'     => $file->title,
			'post_type' => $file->post_type,
			'file'      => $file->relative_path,
			'css'       => $file->css_path,
			'js'        => $file->js_path,
			'changed'   => array_merge(
				array_keys( $decision->fields ),
				array_map( static fn ( string $key ): string => ( null === $decision->meta[ $key ] ? '-' : '' ) . "meta $key", array_keys( $decision->meta ) ),
				array_keys( $decision->assets )
			),
		);
	}

	/** The file's side of the decision: each value as WordPress would save it, so a comparison with the post is a fair one. */
	private static function wanted( PAC_File $file, int $parent_id, int $post_id ): PAC_Wanted {
		$saved  = static fn ( string $field, string $value ): string => (string) wp_unslash( sanitize_post_field( $field, wp_slash( $value ), $post_id, 'db' ) );
		$fields = array(
			'title'   => $saved( 'post_title', $file->title ),
			'content' => $saved( 'post_content', $file->body ),
		);
		if ( null !== $file->status ) {
			$fields['status'] = $file->status;
		}
		// Hierarchy and templates are for pages.
		if ( 'page' === $file->post_type && $parent_id > 0 ) {
			$fields['parent'] = (string) $parent_id;
		}
		if ( 'page' === $file->post_type && '' !== $file->template ) {
			$fields['template'] = 'default' === $file->template ? '' : $file->template;
		}
		$meta = array();
		foreach ( $file->meta as $key => $value ) {
			$meta[ sanitize_key( (string) $key ) ] = sanitize_text_field( (string) $value );
		}
		$asset = static fn ( ?string $path, ?string $hash ): string => null === $path ? '' : PAC_Asset_Path::to_relative( $path ) . '|' . $hash;
		return new PAC_Wanted(
			$fields,
			$meta,
			array( 'css' => $asset( $file->css_path, $file->css_hash ), 'js' => $asset( $file->js_path, $file->js_hash ) ),
			$file->expect_hash,
			$file->hash
		);
	}

	/**
	 * The post's side of it.
	 *
	 * @param WP_Post  $post Post.
	 * @param string[] $keys The file's meta keys.
	 */
	private static function standing( WP_Post $post, array $keys ): PAC_Standing {
		$read     = static fn ( string $key ): string => (string) get_post_meta( $post->ID, $key, true );
		$tracked  = array_map( strval( ... ), (array) ( get_post_meta( $post->ID, '_pac_meta_keys', true ) ?: array() ) );
		$written  = get_post_meta( $post->ID, '_pac_written', true );
		$pushed   = $read( '_pac_last_push_gmt' );
		$content  = $read( '_pac_content_hash' );
		$meta     = array();
		foreach ( array_unique( array( ...$keys, ...$tracked ) ) as $key ) {
			$value        = metadata_exists( 'post', $post->ID, $key ) ? get_post_meta( $post->ID, $key, true ) : null;
			$meta[ $key ] = null === $value || is_scalar( $value ) ? ( null === $value ? null : (string) $value ) : maybe_serialize( $value );
		}
		$asset = static fn ( string $key ): string => '' === $read( "_pac_$key" ) ? '' : PAC_Asset_Path::to_relative( $read( "_pac_$key" ) ) . '|' . $read( "_pac_{$key}_hash" );
		return new PAC_Standing(
			self::fields( $post ),
			$meta,
			array( 'css' => $asset( 'css' ), 'js' => $asset( 'js' ) ),
			'' !== $content || '' !== $pushed,
			// Posts last pushed before 1.11.0 have no hash of their content: no revision may be newer than the push.
			'' !== $content ? hash_equals( $content, self::content_hash( $post->post_content ) )
				: '' !== $pushed && strtotime( self::last_change_gmt( $post ) . ' UTC' ) <= strtotime( $pushed ),
			is_array( $written ) ? $written : null,
			$tracked,
			$read( '_pac_hash' )
		);
	}

	/** @return array<string,string> The fields pac writes, as the post holds them. */
	private static function fields( WP_Post $post ): array {
		$template = 'page' === $post->post_type ? (string) get_post_meta( $post->ID, '_wp_page_template', true ) : '';
		return array(
			'title'    => $post->post_title,
			'content'  => $post->post_content,
			'status'   => $post->post_status,
			'parent'   => (string) $post->post_parent,
			'template' => 'default' === $template ? '' : $template,
		);
	}

	/**
	 * Write what was decided, and keep what it became: the next push compares with that.
	 *
	 * @return int|WP_Error Post ID.
	 */
	private static function write( int $id, PAC_File $file, PAC_Wanted $wanted, PAC_Decision $decision ) {
		$columns = array( 'title' => 'post_title', 'content' => 'post_content', 'status' => 'post_status', 'parent' => 'post_parent', 'template' => 'page_template' );
		$data    = array();
		foreach ( $decision->fields as $name => $value ) {
			$data[ $columns[ $name ] ] = 'parent' === $name ? (int) $value : $value;
		}
		if ( '' === ( $data['page_template'] ?? null ) ) {
			$data['page_template'] = 'default';
		}
		// Both functions unslash what they are given: without the slashes a `\u003c` in a block's JSON would become `u003c`.
		if ( 0 === $id ) {
			$id = wp_insert_post( wp_slash( $data + array( 'post_type' => $file->post_type, 'post_name' => $file->slug ) ), true );
		} elseif ( array() !== $data ) {
			$id = wp_update_post( wp_slash( array( 'ID' => $id ) + $data ), true );
		}
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		foreach ( $decision->meta as $key => $value ) {
			null === $value ? delete_post_meta( $id, $key ) : update_post_meta( $id, $key, wp_slash( $value ) );
		}
		foreach ( $decision->assets as $kind => $asset ) {
			if ( '' === $asset ) {
				delete_post_meta( $id, "_pac_$kind" );
				delete_post_meta( $id, "_pac_{$kind}_hash" );
				continue;
			}
			$at = (int) strrpos( $asset, '|' );
			update_post_meta( $id, "_pac_$kind", wp_slash( substr( $asset, 0, $at ) ) );
			update_post_meta( $id, "_pac_{$kind}_hash", substr( $asset, $at + 1 ) );
		}
		// Only meta or the page's css and js: the post is saved all the same, since page caches are emptied by the save.
		if ( array() === $data && array() !== $decision->meta + $decision->assets ) {
			wp_update_post( array( 'ID' => $id ) );
		}

		$keys = array_map( strval( ... ), array_keys( $wanted->meta ) );
		$keys ? update_post_meta( $id, '_pac_meta_keys', $keys ) : delete_post_meta( $id, '_pac_meta_keys' );

		$fields = self::fields( get_post( $id ) );
		update_post_meta( $id, '_pac_managed', '1' );
		update_post_meta( $id, '_pac_source', wp_slash( $file->relative_path ) );
		update_post_meta( $id, '_pac_hash', $file->hash );
		update_post_meta( $id, '_pac_last_push_gmt', gmdate( 'c' ) );
		update_post_meta( $id, '_pac_content_hash', self::content_hash( $fields['content'] ) );
		self::record( $id, array_keys( $wanted->fields ), $keys );
		return $id;
	}

	/**
	 * What the file and the post agree on now, beside the content: what a later push compares the post with.
	 *
	 * @param string[] $fields Names of the fields the file holds.
	 * @param string[] $keys   Its meta keys.
	 */
	public static function record( int $id, array $fields, array $keys ): void {
		clean_post_cache( $id );
		$holds = array_diff_key( array_intersect_key( self::fields( get_post( $id ) ), array_flip( $fields ) ), array( 'content' => 1 ) );
		$meta  = array();
		foreach ( $keys as $key ) {
			$meta[ $key ] = (string) get_post_meta( $id, $key, true );
		}
		update_post_meta( $id, '_pac_written', wp_slash( array( 'fields' => $holds, 'meta' => $meta ) ) );
	}

	/** Why a push was refused, and what to do. */
	private static function refusal( PAC_Decision $decision, WP_Post $post ): WP_Error {
		$label = sprintf( '%s "%s" (ID %d)', $post->post_type, $post->post_name, $post->ID );
		$why   = match ( $decision->why ) {
			'pac_post_changed'         => sprintf( '%s was changed in WordPress after pac last pushed it (%s), and the file does not have the change.', $label, implode( ', ', $decision->edited ) ),
			'pac_expect_hash_mismatch' => sprintf( '%s does not hold the content the file expects (expect_hash: differs). It changed since that hash was recorded.', $label ),
			default                    => sprintf( '%s exists and pac never pushed it, and the file declares no expect_hash: for its current content.', $label ),
		};
		return new WP_Error(
			$decision->why,
			sprintf(
				'Refused: %1$s Pull it first: `wp pac pull %2$s%3$s --revision-suffix` writes a copy beside your file; bring its edits and its expect_hash: line into your file, then push again. To discard the edits on purpose: --force.',
				$why,
				'page' === $post->post_type ? '' : $post->post_type . '/',
				$post->post_name
			),
			array( 'id' => $post->ID, 'current_hash' => self::content_hash( $post->post_content ), 'edited' => $decision->edited )
		);
	}

	/**
	 * Whether a file with this `expect_hash:` may replace a post's content as it is now. For a dry run that has no file yet.
	 *
	 * @return true|WP_Error
	 */
	public static function check_baseline( WP_Post $post, PAC_File $file ) {
		$standing = self::standing( $post, array() );
		$other    = new PAC_Wanted( array( 'content' => $post->post_content . ' ' ), expects: $file->expect_hash );
		$decision = PAC_Decision::on( $other, $standing );
		return PAC_Decision::REFUSE === $decision->status ? self::refusal( $decision, $post ) : true;
	}

	/**
	 * SHA-256 of a post's stored content: what `_pac_content_hash` holds and `expect_hash:` declares.
	 *
	 * @param string $content Raw post_content.
	 * @return string 64 hex characters.
	 */
	public static function content_hash( $content ) {
		return hash( 'sha256', (string) $content );
	}

	/**
	 * When a post's content last changed: its newest revision, else its own modified time (revisions off).
	 *
	 * @param WP_Post $post Post.
	 * @return string GMT datetime, `Y-m-d H:i:s`.
	 */
	private static function last_change_gmt( $post ) {
		$revisions = wp_get_post_revisions(
			$post->ID,
			array(
				'posts_per_page' => 1,
				'orderby'        => 'ID',
				'order'          => 'DESC',
			)
		);
		$latest    = $revisions ? reset( $revisions ) : null;
		return $latest ? $latest->post_modified_gmt : $post->post_modified_gmt;
	}

	/**
	 * Find a post by its slug within a given post type.
	 *
	 * @param string $slug      Post name (slug).
	 * @param string $post_type Post-type slug.
	 * @return WP_Post|null
	 */
	public static function find_post_by_slug( $slug, $post_type ) {
		$query = new WP_Query( array(
			'post_type'              => $post_type,
			'name'                   => $slug,
			'post_status'            => array( 'publish', 'draft', 'pending', 'private', 'future' ),
			'posts_per_page'         => 1,
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		) );

		if ( $query->have_posts() ) {
			return $query->posts[0];
		}

		return null;
	}

	/**
	 * Resolve a parent slug to its ID, scoped to a single post type.
	 *
	 * @param string $slug      Parent slug.
	 * @param string $post_type Post-type slug to look the parent up in.
	 * @return int|WP_Error Parent ID or error.
	 */
	private static function resolve_parent( $slug, $post_type ) {
		$parent = self::find_post_by_slug( $slug, $post_type );
		if ( ! $parent ) {
			return new WP_Error(
				'pac_parent_not_found',
				sprintf( 'Parent "%s" not found in post type "%s".', $slug, $post_type )
			);
		}
		return $parent->ID;
	}
}
