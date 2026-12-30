<?php
/**
 * PAC_Standing — A post as it is now, and what pac last wrote on it.
 *
 * @package Pages_as_Code
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final readonly class PAC_Standing {

	/**
	 * @param array<string,string>  $fields    `title`, `content`, `status`, `parent`, `template`, as they are now.
	 * @param array<string,?string> $meta      The value now of every key the file or pac's last push names; null: not there.
	 * @param array<string,string>  $assets    `css` and `js`, in PAC_Wanted's form.
	 * @param bool                  $pushed    pac has pushed this post before.
	 * @param bool                  $as_pushed The content is still what pac saved last.
	 * @param ?array                $written   What pac wrote last: array{fields: array<string,string>, meta: array<string,string>}, only what its file said, or null
	 *                                         for a post last pushed before pac kept it (1.12.0).
	 * @param string[]              $meta_keys The meta keys pac wrote last.
	 * @param string                $file_hash The hash of the file pac last pushed here.
	 */
	public function __construct(
		public array $fields,
		public array $meta = array(),
		public array $assets = array( 'css' => '', 'js' => '' ),
		public bool $pushed = true,
		public bool $as_pushed = true,
		public ?array $written = null,
		public array $meta_keys = array(),
		public string $file_hash = '',
	) {
	}
}
