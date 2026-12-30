<?php
/**
 * PAC_CLI — WP-CLI command for Pages as Code.
 *
 * @package Pages_as_Code
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PAC_CLI {

	/**
	 * Push a file to WordPress.
	 *
	 * Writes what differs between the file and the post. A push that would write over something changed in
	 * WordPress since pac's last push, or over a post pac never pushed, is refused and writes nothing, unless the
	 * file's `expect_hash:` (written by `wp pac pull`) shows that it was made from the content as it is now.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : File path relative to the pages root.
	 *
	 * [--post-type=<slug>]
	 * : Override the post type. Wins over the front-matter `type:` field when
	 * both are present. Defaults to `page` when neither is set.
	 *
	 * [--force]
	 * : Write over what was changed in WordPress; the changes are lost. `PAC_FORCE=1` in the environment does the
	 * same.
	 *
	 * [--dry-run]
	 * : Say what the push would do, and write nothing.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: human
	 * options:
	 *   - human
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp pac push about.html
	 *     wp pac push products/cacao-200g.html
	 *     wp pac push some/random/path/cacao.html --post-type=product
	 *     wp pac push about.html --dry-run
	 *     wp pac push about.html --format=json
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function push( $args, $assoc_args ) {
		$relative_path = $args[0];
		$format        = WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'human' );
		$flag_type     = WP_CLI\Utils\get_flag_value( $assoc_args, 'post-type', null );

		// Parse the file (this also validates any front-matter `type:`).
		$file = PAC_File::parse( $relative_path );
		if ( is_wp_error( $file ) ) {
			$this->output_error( $file->get_error_message(), $relative_path, $format );
			return;
		}

		// Resolve final post type: --post-type flag > front-matter type: > 'page'.
		$post_type = pac_resolve_post_type( $file, $flag_type );
		if ( is_wp_error( $post_type ) ) {
			$this->output_error( $post_type->get_error_message(), $relative_path, $format );
			return;
		}
		$file->post_type = $post_type;

		// Capability check, scoped to the resolved post type.
		$cap = pac_post_type_capability( $post_type );
		if ( ! current_user_can( $cap ) ) {
			WP_CLI::error( sprintf( 'You do not have permission (%s) to push %s.', $cap, $post_type ) );
		}

		// Push to WordPress.
		$force  = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'force', false ) || '1' === getenv( 'PAC_FORCE' );
		$dry    = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$result = PAC_Pusher::push( $file, array( 'force' => $force, 'dry_run' => $dry ) );
		if ( is_wp_error( $result ) ) {
			$this->output_error( $result->get_error_message(), $relative_path, $format, $result->get_error_code() );
			return;
		}

		$this->output_result( $result, $format, $dry );
	}

	/**
	 * Pull a WordPress post to a local file.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Post slug. Accepts `<post_type>/<slug>` shorthand, e.g. `product/cacao-200g`.
	 * A bare slug defaults to post type `page`.
	 *
	 * [--post-type=<slug>]
	 * : Explicit post type. Wins over the path-style shorthand.
	 *
	 * [--dir=<dir>]
	 * : Subdirectory under the pages root to write the file into. Overrides
	 * the per-type default dir from the pac_post_types filter.
	 *
	 * [--force]
	 * : Overwrite existing file without prompting.
	 *
	 * [--revision-suffix]
	 * : Append revision ID to filename (e.g. about.r123.html).
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: human
	 * options:
	 *   - human
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp pac pull about
	 *     wp pac pull product/cacao-200g
	 *     wp pac pull cacao-200g --post-type=product
	 *     wp pac pull about --dir=drafts/
	 *     wp pac pull about --revision-suffix
	 *     wp pac pull about --force --format=json
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function pull( $args, $assoc_args ) {
		$raw_slug  = $args[0];
		$format    = WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'human' );
		$flag_type = WP_CLI\Utils\get_flag_value( $assoc_args, 'post-type', null );

		list( $shorthand_type, $slug ) = self::type_and_slug( $raw_slug, $flag_type );

		// Resolve final post type: flag > shorthand > 'page'.
		$post_type = pac_resolve_post_type( $shorthand_type, $flag_type );
		if ( is_wp_error( $post_type ) ) {
			$this->output_error( $post_type->get_error_message(), $raw_slug, $format );
			return;
		}

		// Capability check, scoped to the resolved post type.
		$cap = pac_post_type_capability( $post_type );
		if ( ! current_user_can( $cap ) ) {
			WP_CLI::error( sprintf( 'You do not have permission (%s) to pull %s.', $cap, $post_type ) );
		}

		$options = array(
			'dir'             => WP_CLI\Utils\get_flag_value( $assoc_args, 'dir', null ),
			'force'           => WP_CLI\Utils\get_flag_value( $assoc_args, 'force', false ),
			'revision_suffix' => WP_CLI\Utils\get_flag_value( $assoc_args, 'revision-suffix', false ),
		);

		$result = PAC_Puller::pull( $slug, $post_type, $options );
		if ( is_wp_error( $result ) ) {
			$this->output_error( $result->get_error_message(), $raw_slug, $format );
			return;
		}

		if ( 'json' === $format ) {
			WP_CLI::line( wp_json_encode( $result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
			return;
		}

		WP_CLI::success(
			sprintf(
				'Pulled %s "%s" to %s (revision %s).',
				$result['post_type'],
				$result['title'],
				$result['file'],
				$result['revision']
			)
		);
	}

	/**
	 * Print the content hash of a post: the value a file's `expect_hash:` takes.
	 *
	 * A file that targets a post pac never pushed (e.g. an existing live page) must declare this hash, taken
	 * when someone saw the content it replaces; the push is refused if the post has changed since.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Post slug. Accepts `<post_type>/<slug>` shorthand.
	 *
	 * [--post-type=<slug>]
	 * : Explicit post type. Wins over the path-style shorthand.
	 *
	 * ## EXAMPLES
	 *
	 *     wp pac hash forside
	 *     wp pac hash product/myrvann-cacao
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function hash( $args, $assoc_args ) {
		$flag_type = WP_CLI\Utils\get_flag_value( $assoc_args, 'post-type', null );
		list( $shorthand_type, $slug ) = self::type_and_slug( $args[0], $flag_type );

		$post_type = pac_resolve_post_type( $shorthand_type, $flag_type );
		if ( is_wp_error( $post_type ) ) {
			WP_CLI::error( $post_type->get_error_message() );
		}

		$cap = pac_post_type_capability( $post_type );
		if ( ! current_user_can( $cap ) ) {
			WP_CLI::error( sprintf( 'You do not have permission (%s) to read %s.', $cap, $post_type ) );
		}

		$post = PAC_Pusher::find_post_by_slug( $slug, $post_type );
		if ( ! $post ) {
			WP_CLI::error( sprintf( 'No %s found with slug "%s".', $post_type, $slug ) );
		}

		WP_CLI::line( PAC_Pusher::content_hash( $post->post_content ) );
	}

	/**
	 * `product/cacao-200g` as its type and slug. Without a type, or with the flag set, all of it is the slug.
	 *
	 * @return array{0: ?string, 1: string}
	 */
	private static function type_and_slug( string $name, ?string $flag ): array {
		return null === $flag && str_contains( $name, '/' ) ? explode( '/', $name, 2 ) : array( null, $name );
	}

	/**
	 * Output a successful result.
	 *
	 * @param array  $result Push result.
	 * @param string $format Output format.
	 * @param bool   $dry    Nothing was written.
	 */
	private function output_result( $result, $format, $dry ) {
		if ( 'json' === $format ) {
			WP_CLI::line( wp_json_encode( $result ) );
			return;
		}

		$changed = $result['changed'] ? ': ' . implode( ', ', $result['changed'] ) : '';
		$name    = sprintf( '%s "%s"', $result['post_type'], $result['title'] );
		$where   = sprintf( '(ID %d, slug: %s)', $result['id'], $result['slug'] );
		WP_CLI::success(
			match ( $result['status'] ) {
				'created' => $dry ? "Would create $name (slug: {$result['slug']})." : "Created $name $where.",
				'updated' => ( $dry ? 'Would update' : 'Updated' ) . " $name $where$changed.",
				default   => ucfirst( $name ) . ' unchanged, skipping.',
			}
		);

		// Report resolved assets.
		if ( ! empty( $result['css'] ) ) {
			WP_CLI::log( sprintf( '  CSS: %s', $result['css'] ) );
		}
		if ( ! empty( $result['js'] ) ) {
			WP_CLI::log( sprintf( '  JS:  %s', $result['js'] ) );
		}
	}

	/**
	 * Output an error.
	 *
	 * @param string $message       Error message.
	 * @param string $relative_path File path or slug for JSON output.
	 * @param string $format        Output format.
	 * @param string $code          Error code (JSON only), e.g. `pac_post_changed` for a refused push.
	 */
	private function output_error( $message, $relative_path, $format, $code = '' ) {
		if ( 'json' === $format ) {
			WP_CLI::line(
				wp_json_encode( array(
					'status'  => 'error',
					'code'    => $code,
					'message' => $message,
					'file'    => $relative_path,
				) )
			);
			WP_CLI::halt( 1 );
			return;
		}

		WP_CLI::error( $message );
	}
}
