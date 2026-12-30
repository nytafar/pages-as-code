<?php
/**
 * PAC_Decision — What a push does to a post: a comparison of the file, the post and what pac last wrote. No WordPress.
 *
 * The file wins over what pac wrote. It never wins over what somebody changed in WordPress since: then the push is
 * refused and names what was changed, unless the file has seen it (`expect_hash:`, for the content) or the push is forced.
 *
 * @package Pages_as_Code
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final readonly class PAC_Decision {

	public const string CREATE  = 'created';
	public const string UPDATE  = 'updated';
	public const string NOTHING = 'unchanged';
	public const string REFUSE  = 'refused';

	/**
	 * @param string                $status The outcome, in the words the CLI prints.
	 * @param array<string,string>  $fields Post fields to write.
	 * @param array<string,?string> $meta   Meta to write; null removes the key.
	 * @param array<string,string>  $assets `css` and `js` to record; '' removes it.
	 * @param string                $why    A refusal's code: `pac_post_changed`, `pac_unmanaged_post`, `pac_expect_hash_mismatch`.
	 * @param string[]              $edited What was changed in WordPress since, on `pac_post_changed`.
	 */
	private function __construct(
		public string $status,
		public array $fields = array(),
		public array $meta = array(),
		public array $assets = array(),
		public string $why = '',
		public array $edited = array(),
	) {
	}

	public static function on( PAC_Wanted $file, ?PAC_Standing $post, bool $force = false ): self {
		if ( null === $post ) {
			return new self( self::CREATE, $file->fields + array( 'status' => 'draft' ), $file->meta, array_filter( $file->assets ) );
		}

		$seen = '' !== $file->expects && hash_equals( $file->expects, hash( 'sha256', $post->fields['content'] ) );
		if ( ! $force && ! $seen && ! $post->pushed ) {
			return new self( self::REFUSE, why: '' !== $file->expects ? 'pac_expect_hash_mismatch' : 'pac_unmanaged_post' );
		}

		// The same file, and the content as pac saved it: what differs between the two is WordPress' own cleaning.
		$same_file = '' !== $file->file_hash && $file->file_hash === $post->file_hash;
		$content   = $same_file && $post->as_pushed ? $post->fields['content'] : $file->fields['content'];

		$fields = array_filter(
			array( 'content' => $content ) + $file->fields,
			static fn ( string $value, string $name ): bool => ! self::same( $name, $value, $post->fields[ $name ] ),
			ARRAY_FILTER_USE_BOTH
		);
		// Taken out of the file: the one pac put there goes, one chosen in WordPress stays. A status is only ever left alone.
		foreach ( array( 'template' => '', 'parent' => '0' ) as $name => $none ) {
			$put = $post->written['fields'][ $name ] ?? $none;
			if ( ! isset( $file->fields[ $name ] ) && $put !== $none && $put === $post->fields[ $name ] ) {
				$fields[ $name ] = $none;
			}
		}

		$meta = array_filter( $file->meta, static fn ( string $value, string $key ): bool => ( $post->meta[ $key ] ?? null ) !== $value, ARRAY_FILTER_USE_BOTH );
		foreach ( array_diff( $post->meta_keys, array_keys( $file->meta ) ) as $gone ) {
			if ( null !== ( $post->meta[ $gone ] ?? null ) ) {
				$meta[ $gone ] = null;
			}
		}

		$edited = $force ? array() : self::edited( $file, $post, $same_file, $seen, $fields, $meta );
		if ( array() !== $edited ) {
			return new self( self::REFUSE, why: 'pac_post_changed', edited: $edited );
		}

		$assets = array_diff_assoc( $file->assets, $post->assets );
		return new self( array() === $fields && array() === $meta && array() === $assets ? self::NOTHING : self::UPDATE, $fields, $meta, $assets );
	}

	/** Two values of a field that mean the same. */
	private static function same( string $name, string $file, string $post ): bool {
		return $file === $post || match ( $name ) {
			'content' => rtrim( $file ) === rtrim( $post ), // A file ends with a line break, a post saved in the editor doesn't.
			'status'  => 'publish' === $file && 'future' === $post, // What `publish` becomes on a post with a coming date.
			default   => false,
		};
	}

	/**
	 * What this push would write over that somebody changed in WordPress since pac's last push.
	 *
	 * `expect_hash:` says the file has seen the content, and nothing of the title, the status or the rest.
	 *
	 * Before 1.12.0 pac kept no record but the content's. There, if this is the file it pushed, the file says what it wrote.
	 *
	 * @param array<string,string>  $fields
	 * @param array<string,?string> $meta
	 * @return string[]
	 */
	private static function edited( PAC_Wanted $file, PAC_Standing $post, bool $same_file, bool $seen, array $fields, array $meta ): array {
		$written = $post->written ?? ( $same_file ? array( 'fields' => $file->fields, 'meta' => $file->meta ) : array( 'fields' => array(), 'meta' => array() ) );
		$out     = isset( $fields['content'] ) && ! $post->as_pushed && ! $seen ? array( 'content' ) : array();
		foreach ( array_keys( array_diff_key( $fields, array( 'content' => 1 ) ) ) as $name ) {
			if ( isset( $written['fields'][ $name ] ) && ! self::same( $name, $written['fields'][ $name ], $post->fields[ $name ] ) ) {
				$out[] = $name;
			}
		}
		foreach ( array_keys( $meta ) as $key ) {
			if ( isset( $written['meta'][ $key ] ) && $written['meta'][ $key ] !== ( $post->meta[ $key ] ?? null ) ) {
				$out[] = "meta $key";
			}
		}
		return $out;
	}
}
