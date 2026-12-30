<?php
/**
 * PAC_Wanted — What a file asks a post to be, each value as WordPress would save it.
 *
 * @package Pages_as_Code
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final readonly class PAC_Wanted {

	/**
	 * @param array<string,string> $fields    `title` and `content`, and only where the file says so `status`, `parent` (the ID
	 *                                        as text) and `template` ('' for WordPress' default).
	 * @param array<string,string> $meta      The file's own fields: meta key => value.
	 * @param array<string,string> $assets    `css` and `js`: "<path in wp-content>|<sha256>", or '' for none.
	 * @param string               $expects   The file's `expect_hash:`, or ''.
	 * @param string               $file_hash SHA-256 of the whole file.
	 */
	public function __construct(
		public array $fields,
		public array $meta = array(),
		public array $assets = array( 'css' => '', 'js' => '' ),
		public string $expects = '',
		public string $file_hash = '',
	) {
	}
}
