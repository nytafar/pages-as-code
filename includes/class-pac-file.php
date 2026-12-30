<?php
/**
 * PAC_File — Parse page files with YAML front matter and Gutenberg block markup.
 *
 * @package Pages_as_Code
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PAC_File {

	public private(set) string $slug = '';

	/** Open: a caller that resolves another type for the file sets it (`--post-type`). */
	public string $post_type = 'page';

	public private(set) string $title = '';

	/** Null when the file doesn't say: a new post becomes a draft, an existing one keeps its status. */
	public private(set) ?string $status = null;

	public private(set) string $template = '';

	/** The parent page's slug, or ''. */
	public private(set) string $parent = '';

	/** Post meta from front matter: key => scalar. */
	public private(set) array $meta = array();

	/** SHA-256 of the post content this file was made to replace (`expect_hash:`), or ''. Open: a dry run asks with a hash alone. */
	public string $expect_hash = '';

	/** Block markup. */
	public private(set) string $body = '';

	/** SHA-256 of the whole file. */
	public private(set) string $hash = '';

	/** Path under the pages root. */
	public private(set) string $relative_path = '';

	/** Absolute paths of the page's own CSS and JS, and their SHA-256, or null. */
	public private(set) ?string $css_path = null;
	public private(set) ?string $js_path  = null;
	public private(set) ?string $css_hash = null;
	public private(set) ?string $js_hash  = null;

	/**
	 * Parse a page file.
	 *
	 * @param string $relative_path File path relative to the pages root.
	 * @return PAC_File|WP_Error Parsed file object or error.
	 */
	public static function parse( $relative_path ) {
		// Resolve and validate path.
		$full_path = self::resolve_path( $relative_path );
		if ( is_wp_error( $full_path ) ) {
			return $full_path;
		}

		if ( ! file_exists( $full_path ) ) {
			return new WP_Error( 'pac_file_not_found', sprintf( 'File not found: %s', $relative_path ) );
		}

		$raw = file_get_contents( $full_path );
		if ( false === $raw ) {
			return new WP_Error( 'pac_file_read_error', sprintf( 'Cannot read file: %s', $relative_path ) );
		}

		$parts = PAC_Serializer::read( $raw );
		if ( is_string( $parts ) ) {
			return new WP_Error( 'pac_front_matter_error', sprintf( 'Front matter parse error in %s: %s', $relative_path, $parts ) );
		}
		$yaml = $parts['fields'];

		// Validate required fields.
		if ( empty( $yaml['title'] ) ) {
			return new WP_Error(
				'pac_missing_title',
				sprintf( 'Front matter parse error in %s: missing title field.', $relative_path )
			);
		}

		// Build PAC_File instance.
		$file                = new self();
		$file->relative_path = $relative_path;
		$file->title         = (string) $yaml['title'];
		$file->body          = $parts['body'];
		$file->hash          = hash( 'sha256', $raw );

		// Slug resolution: front matter > filename.
		if ( ! empty( $yaml['slug'] ) ) {
			$file->slug = sanitize_title( (string) $yaml['slug'] );
		} else {
			// Strip .rNNN revision suffix before sanitizing (e.g. about.r123.html → about).
			$filename   = pathinfo( $relative_path, PATHINFO_FILENAME );
			$filename   = preg_replace( '/\.r\d+$/', '', $filename );
			$file->slug = sanitize_title( $filename );
		}

		if ( empty( $file->slug ) ) {
			return new WP_Error( 'pac_invalid_slug', sprintf( 'Cannot derive a valid slug from %s.', $relative_path ) );
		}

		// Optional fields.
		if ( ! empty( $yaml['status'] ) ) {
			$file->status = sanitize_key( (string) $yaml['status'] );
			// WordPress saves any word, and a page with a status it doesn't know is on no list and at no address.
			if ( ! in_array( $file->status, get_post_stati(), true ) ) {
				return new WP_Error(
					'pac_front_matter_error',
					sprintf( 'Front matter parse error in %s: "%s" is not a post status.', $relative_path, $file->status )
				);
			}
		}
		if ( ! empty( $yaml['type'] ) ) {
			$post_type = sanitize_key( (string) $yaml['type'] );
			$types     = pac_post_types();
			if ( ! isset( $types[ $post_type ] ) ) {
				return new WP_Error(
					'pac_unregistered_post_type',
					sprintf(
						'Front matter parse error in %s: post type "%s" is not registered. Register it via the pac_post_types filter.',
						$relative_path,
						$post_type
					)
				);
			}
			$file->post_type = $post_type;
		}
		if ( ! empty( $yaml['template'] ) ) {
			$file->template = (string) $yaml['template'];
		}
		if ( ! empty( $yaml['parent'] ) ) {
			$file->parent = sanitize_title( (string) $yaml['parent'] );
		}
		if ( isset( $yaml['expect_hash'] ) && '' !== (string) $yaml['expect_hash'] ) {
			$expect = strtolower( preg_replace( '/^sha256:/i', '', trim( (string) $yaml['expect_hash'] ) ) );
			if ( ! preg_match( '/^[0-9a-f]{64}$/', $expect ) ) {
				return new WP_Error(
					'pac_front_matter_error',
					sprintf( 'Front matter parse error in %s: expect_hash must be 64 hex characters (sha256 of post_content).', $relative_path )
				);
			}
			$file->expect_hash = $expect;
		}
		if ( ! empty( $yaml['meta'] ) && is_array( $yaml['meta'] ) ) {
			$file->meta = array_filter( $yaml['meta'], 'is_scalar' );
		}

		// Resolve sibling CSS/JS assets.
		$full_path = pac_pages_root() . '/' . $relative_path;
		$css_front = isset( $yaml['css'] ) ? (string) $yaml['css'] : null;
		$js_front  = isset( $yaml['js'] ) ? (string) $yaml['js'] : null;

		$file->css_path = self::resolve_asset( $full_path, 'css', $css_front );
		$file->js_path  = self::resolve_asset( $full_path, 'js', $js_front );

		if ( null !== $file->css_path ) {
			$file->css_hash = hash_file( 'sha256', $file->css_path );
		}
		if ( null !== $file->js_path ) {
			$file->js_hash = hash_file( 'sha256', $file->js_path );
		}

		return $file;
	}

	/**
	 * Resolve an asset (CSS or JS) for a page file.
	 *
	 * Resolution order:
	 * 1. Front matter explicit path (relative to WP_CONTENT_DIR)
	 * 2. Sibling file with same basename: about.html -> about.css
	 * 3. Shared directory: pages/css/about.css or pages/js/about.js
	 *
	 * @param string      $page_path Full path to the .html page file.
	 * @param string      $ext       Asset extension: 'css' or 'js'.
	 * @param string|null $front     Front matter override path (relative to WP_CONTENT_DIR), or null.
	 * @return string|null Validated absolute path, or null if no asset found.
	 */
	public static function resolve_asset( $page_path, $ext, $front = null ) {
		// 1. Front matter explicit path.
		if ( null !== $front && '' !== $front ) {
			$candidate = WP_CONTENT_DIR . '/' . ltrim( $front, '/' );
			if ( self::validate_asset_path( $candidate ) ) {
				return $candidate;
			}
			return null;
		}

		$basename = pathinfo( $page_path, PATHINFO_FILENAME );
		$dir      = dirname( $page_path );

		// 2. Sibling file.
		$sibling = $dir . '/' . $basename . '.' . $ext;
		if ( self::validate_asset_path( $sibling ) ) {
			return $sibling;
		}

		// 3. Shared directory under pages root.
		$shared = pac_pages_root() . '/' . $ext . '/' . $basename . '.' . $ext;
		if ( self::validate_asset_path( $shared ) ) {
			return $shared;
		}

		return null;
	}

	/**
	 * Validate that an asset path exists and is safely under WP_CONTENT_DIR.
	 *
	 * @param string $path Absolute path to validate.
	 * @return bool True if the file exists and is within WP_CONTENT_DIR.
	 */
	public static function validate_asset_path( $path ) {
		$real = realpath( $path );
		if ( false === $real ) {
			return false;
		}
		if ( ! is_file( $real ) || ! is_readable( $real ) ) {
			return false;
		}
		return PAC_Asset_Path::inside( $real, WP_CONTENT_DIR );
	}

	/**
	 * Resolve a relative path inside the pages root and validate it.
	 *
	 * @param string $relative_path Relative file path.
	 * @return string|WP_Error Full path or error.
	 */
	private static function resolve_path( $relative_path ) {
		// Reject empty paths.
		if ( empty( $relative_path ) ) {
			return new WP_Error( 'pac_empty_path', 'File path is empty.' );
		}

		$full_path = pac_pages_root() . '/' . $relative_path;
		if ( ! PAC_Asset_Path::inside( $full_path, pac_pages_root() ) ) {
			return new WP_Error( 'pac_path_traversal', sprintf( 'Path outside managed root: %s', $relative_path ) );
		}
		return $full_path;
	}
}
