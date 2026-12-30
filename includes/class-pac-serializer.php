<?php
/**
 * PAC_Serializer — The file format, both ways: front matter (a small part of YAML) and the body of block markup.
 *
 * What serialize() writes, read() reads back as the same text.
 *
 * @package Pages_as_Code
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PAC_Serializer {

	private const array ESCAPES = array( '\\' => '\\\\', '"' => '\\"', "\n" => '\\n' );

	/**
	 * A file: front matter between `---` lines, then the body.
	 *
	 * @param array  $fields Front matter in order; a value that is an array is a map one level deep (`meta:`).
	 * @param string $body   Block markup.
	 */
	public static function serialize( $fields, $body ): string {
		$lines = array();
		foreach ( $fields as $key => $value ) {
			if ( ! is_array( $value ) ) {
				$lines[] = $key . ': ' . self::write_value( $value );
				continue;
			}
			$lines[] = $key . ':';
			foreach ( $value as $sub_key => $sub_value ) {
				$lines[] = '  ' . $sub_key . ': ' . self::write_value( $sub_value );
			}
		}
		return "---\n" . implode( "\n", $lines ) . "\n---\n" . trim( (string) $body ) . "\n";
	}

	/**
	 * The two parts of a file.
	 *
	 * @return array{fields: array<string,mixed>, body: string}|string What it holds, or why it can't be read.
	 */
	public static function read( string $raw ): array|string {
		if ( ! preg_match( '/\A---\r?\n(.*?)\r?\n---\r?\n(.*)\z/s', $raw, $parts ) ) {
			return 'File does not contain valid front matter delimiters.';
		}
		$fields = array();
		$map    = null;
		foreach ( preg_split( '/\r?\n/', $parts[1] ) as $line ) {
			$text = ltrim( $line );
			if ( '' === $text || '#' === $text[0] ) {
				continue;
			}
			if ( null !== $map && strlen( $line ) - strlen( $text ) >= 2 ) {
				if ( preg_match( '/^(\w[\w-]*):\s*(.+)$/', $text, $m ) ) {
					$fields[ $map ][ $m[1] ] = self::read_value( trim( $m[2] ) );
				}
				continue;
			}
			$map = null;
			if ( preg_match( '/^(\w[\w-]*):\s*$/', $text, $m ) ) {
				$map            = $m[1];
				$fields[ $map ] = array();
			} elseif ( preg_match( '/^(\w[\w-]*):\s+(.+)$/', $text, $m ) ) {
				$fields[ $m[1] ] = self::read_value( trim( $m[2] ) );
			} else {
				return sprintf( 'Unparseable YAML line: %s', $line );
			}
		}
		return array( 'fields' => $fields, 'body' => ltrim( $parts[2] ) );
	}

	/** Quoted wherever the bare text would be read as something else: a sign of YAML's, a yes or no, another number (`007`). */
	private static function write_value( mixed $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		$value = (string) $value;
		$bare  = '' !== $value && trim( $value ) === $value
			&& ! preg_match( '/[:{}\[\]&*?|>!%@`#,\n\r]|^["\'-]/', $value )
			&& ! in_array( strtolower( $value ), array( 'true', 'false', 'null', 'yes', 'no' ), true )
			&& ( ! ctype_digit( $value ) || (string) (int) $value === $value );
		return $bare || preg_match( '/^-[1-9]\d{0,17}\z/', $value ) ? $value : '"' . strtr( str_replace( "\r", '', $value ), self::ESCAPES ) . '"';
	}

	private static function read_value( string $value ): string|int|bool {
		if ( strlen( $value ) > 1 && $value[0] === $value[-1] && in_array( $value[0], array( '"', "'" ), true ) ) {
			$inside = substr( $value, 1, -1 );
			return '"' === $value[0] ? strtr( $inside, array_flip( self::ESCAPES ) ) : $inside;
		}
		return match ( true ) {
			'true' === strtolower( $value )  => true,
			'false' === strtolower( $value ) => false,
			(string) (int) $value === $value => (int) $value,
			default                          => $value,
		};
	}
}
