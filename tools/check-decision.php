<?php
/**
 * Runnable check: what a push does to a post (PAC_Decision), and the file format both ways (PAC_Serializer). Plain PHP.
 *
 *   php8.5 tools/check-decision.php
 */

declare(strict_types=1);

PHP_SAPI === 'cli' || exit;
defined( 'ABSPATH' ) || define( 'ABSPATH', __DIR__ );
foreach ( array( 'wanted', 'standing', 'decision', 'serializer' ) as $c ) {
	require_once dirname( __DIR__ ) . "/includes/class-pac-$c.php";
}

$checks = 0;
$is     = static function ( string $what, mixed $want, mixed $got ) use ( &$checks ): void {
	if ( $want !== $got ) {
		fwrite( STDERR, "FAIL: $what\n  want " . json_encode( $want ) . "\n  got  " . json_encode( $got ) . "\n" );
		exit( 1 );
	}
	++$checks;
};

/*
 * The table. A post pac pushed from a file saying title, content, status, template and two fields. Each row changes the
 * file, the post, or both, and says what comes out: the word, and what is written (or why it is refused, and over what).
 */
$fields  = array( 'title' => 'Om oss', 'content' => 'one', 'status' => 'publish', 'template' => 'wide' );
$meta    = array( 'a' => '1', 'b' => '2' );
$assets  = array( 'css' => 'pac/x.css|h1', 'js' => '' );
$file    = static fn ( array $f = array(), array $not = array(), array $m = array(), array $not_m = array(), array $as = array(), string $expects = '', string $hash = 'new' ): PAC_Wanted
	=> new PAC_Wanted( array_diff_key( $f + $fields, array_flip( $not ) ), array_diff_key( $m + $meta, array_flip( $not_m ) ), $as + $assets, $expects, $hash );
$post    = static fn ( array $f = array(), array $m = array(), array $as = array(), bool $pushed = true, bool $as_pushed = true, ?array $written = array( 'x' ), array $keys = array( 'a', 'b' ) ): PAC_Standing
	=> new PAC_Standing( $f + $fields + array( 'parent' => '0' ), $m + $meta, $as + $assets, $pushed, $as_pushed, array( 'x' ) === $written ? array( 'fields' => array_diff_key( $fields, array( 'content' => 1 ) ), 'meta' => $meta ) : $written, $keys, 'old' );
$edited  = array( 'content' => 'edited' );
$sees    = hash( 'sha256', 'edited' );
$parent  = array( 'fields' => array( 'parent' => '7' ), 'meta' => array() );

$table = array(
	// what => file, post, forced, outcome, written fields, written meta, written assets | why, over what.
	'nothing changed'                              => array( $file(), $post(), false, 'unchanged' ),
	'nothing changed, forced'                      => array( $file(), $post(), true, 'unchanged' ),
	'the text changed in the file'                 => array( $file( array( 'content' => 'two' ) ), $post(), false, 'updated', array( 'content' => 'two' ) ),
	'the same file, WordPress cleaned the text'    => array( $file( array( 'content' => 'one<x>' ), hash: 'old' ), $post(), false, 'unchanged' ),
	'P1 the same file, edited in WordPress'        => array( $file( hash: 'old' ), $post( $edited, as_pushed: false ), false, 'refused', 'pac_post_changed', array( 'content' ) ),
	'P1 the same, forced: the file is put back'    => array( $file( hash: 'old' ), $post( $edited, as_pushed: false ), true, 'updated', array( 'content' => 'one' ) ),
	'a new file, edited in WordPress'              => array( $file( array( 'content' => 'two' ) ), $post( $edited, as_pushed: false ), false, 'refused', 'pac_post_changed', array( 'content' ) ),
	'the same edit made in both'                   => array( $file( $edited ), $post( $edited, as_pushed: false ), false, 'unchanged' ),
	'the file ends with a line break'              => array( $file( array( 'content' => "one\n" ) ), $post(), false, 'unchanged' ),
	'the file has seen the edit'                   => array( $file( array( 'content' => 'two' ), expects: $sees ), $post( $edited, as_pushed: false ), false, 'updated', array( 'content' => 'two' ) ),
	'it has seen the text, not the title or status' => array( $file( array( 'content' => 'two' ), expects: $sees ), $post( array( 'title' => 'Hvem vi er', 'status' => 'private' ) + $edited, m: array( 'a' => '9' ), as_pushed: false ), false, 'refused', 'pac_post_changed', array( 'title', 'status', 'meta a' ) ),
	'the title changed in WordPress'               => array( $file( hash: 'old' ), $post( array( 'title' => 'Hvem vi er' ) ), false, 'refused', 'pac_post_changed', array( 'title' ) ),
	'the title in WordPress, the text in the file' => array( $file( array( 'content' => 'two' ) ), $post( array( 'title' => 'Hvem vi er' ) ), false, 'refused', 'pac_post_changed', array( 'title' ) ),
	'P1 a stylesheet added beside the same file'   => array( $file( as: array( 'js' => 'pac/x.js|h2' ), hash: 'old' ), $post(), false, 'updated', array(), array(), array( 'js' => 'pac/x.js|h2' ) ),
	'the stylesheet is gone'                       => array( $file( as: array( 'css' => '' ) ), $post(), false, 'updated', array(), array(), array( 'css' => '' ) ),
	'P4 no status: a published page stays so'      => array( $file( not: array( 'status' ) ), $post(), false, 'unchanged' ),
	'P4 no status: a hidden page stays so'         => array( $file( not: array( 'status' ) ), $post( array( 'status' => 'private' ) ), false, 'unchanged' ),
	'P4 no status on a new page: a draft'          => array( $file( not: array( 'status' ) ), null, false, 'created', array( 'title' => 'Om oss', 'content' => 'one', 'template' => 'wide', 'status' => 'draft' ), $meta, array( 'css' => 'pac/x.css|h1' ) ),
	'a new page'                                   => array( $file(), null, false, 'created', $fields, $meta, array( 'css' => 'pac/x.css|h1' ) ),
	'taken down in WordPress, the file publishes'  => array( $file(), $post( array( 'status' => 'draft' ) ), false, 'refused', 'pac_post_changed', array( 'status' ) ),
	'published with a date still to come'          => array( $file(), $post( array( 'status' => 'future' ) ), false, 'unchanged' ),
	'P3 the template taken out of the file'        => array( $file( not: array( 'template' ) ), $post(), false, 'updated', array( 'template' => '' ) ),
	'P3 the same, another one chosen in WordPress' => array( $file( not: array( 'template' ) ), $post( array( 'template' => 'narrow' ) ), false, 'unchanged' ),
	'P3 the same, no record of what pac put there' => array( $file( not: array( 'template' ) ), $post( written: null ), false, 'unchanged' ),
	'P3 the parent taken out of the file'          => array( $file(), $post( array( 'parent' => '7' ), written: $parent ), false, 'updated', array( 'parent' => '0' ) ),
	'a parent chosen in WordPress'                 => array( $file(), $post( array( 'parent' => '7' ) ), false, 'unchanged' ),
	'P3 a field taken out of the file'             => array( $file( not_m: array( 'b' ) ), $post(), false, 'updated', array(), array( 'b' => null ) ),
	'P3 the same, and gone from the post too'      => array( $file( not_m: array( 'b' ) ), $post( m: array( 'b' => null ) ), false, 'unchanged' ),
	'P3 the same, changed in WordPress'            => array( $file( not_m: array( 'b' ) ), $post( m: array( 'b' => '9' ) ), false, 'refused', 'pac_post_changed', array( 'meta b' ) ),
	'P3 a field pac never wrote stays'             => array( $file( not_m: array( 'b' ) ), $post( keys: array( 'a' ) ), false, 'unchanged' ),
	'a field changed in the file'                  => array( $file( m: array( 'a' => '5' ) ), $post(), false, 'updated', array(), array( 'a' => '5' ) ),
	'a field changed in WordPress'                 => array( $file(), $post( m: array( 'a' => '9' ) ), false, 'refused', 'pac_post_changed', array( 'meta a' ) ),
	'the same, forced'                             => array( $file(), $post( m: array( 'a' => '9' ) ), true, 'updated', array(), array( 'a' => '1' ) ),
	'a post pac never pushed'                      => array( $file(), $post( $edited, pushed: false, as_pushed: false, written: null, keys: array() ), false, 'refused', 'pac_unmanaged_post', array() ),
	'the same, the file expects something else'    => array( $file( expects: hash( 'sha256', 'x' ) ), $post( $edited, pushed: false, as_pushed: false, written: null, keys: array() ), false, 'refused', 'pac_expect_hash_mismatch', array() ),
	'the same, the file has seen it'               => array( $file( expects: $sees ), $post( $edited, pushed: false, as_pushed: false, written: null, keys: array() ), false, 'updated', array( 'content' => 'one' ) ),
	'no record, the file pac pushed: title edited' => array( $file( hash: 'old' ), $post( array( 'title' => 'Hvem vi er' ), written: null ), false, 'refused', 'pac_post_changed', array( 'title' ) ),
	'no record, another file: its title goes in'   => array( $file(), $post( array( 'title' => 'Hvem vi er' ), written: null ), false, 'updated', array( 'title' => 'Om oss' ) ),
);
foreach ( $table as $what => $row ) {
	list( $wanted, $standing, $force, $status ) = $row;
	$d = PAC_Decision::on( $wanted, $standing, $force );
	$is( $what, $status, $d->status );
	if ( 'refused' === $status ) {
		$is( "$what: why, and over what", array_slice( $row, 4 ), array( $d->why, $d->edited ) );
		$is( "$what: nothing to write", array( array(), array(), array() ), array( $d->fields, $d->meta, $d->assets ) );
	} else {
		$is( "$what: what is written", array_slice( $row, 4 ) + array( array(), array(), array() ), array( $d->fields, $d->meta, $d->assets ) );
	}
}

// The format: what is written reads back as the same text (P2), whatever it holds.
$text = static function ( string $value ) {
	$read = PAC_Serializer::read( PAC_Serializer::serialize( array( 'title' => $value, 'meta' => array( 'k' => $value ) ), 'body' ) );
	return is_array( $read ) ? array( (string) $read['fields']['title'], (string) $read['fields']['meta']['k'] ) : $read;
};
foreach ( array( 'Kakao: "rå", & ren', '"', "'Rå'", 'a\\b', '\\"', '007', '7', '-7', '-0', '0', '', ' x ', '- x', '# x', 'yes', 'True', "to\nlinjer", '\\n', '99999999999999999999' ) as $value ) {
	$is( 'round trip of ' . json_encode( $value ), array( $value, $value ), $text( $value ) );
}
mt_srand( 7 );
$signs = array( '"', '\\', "\n", ':', ' ', '#', '-', 'a', '0', '7', "'", ',', '&', 'é' );
for ( $i = 0; $i < 20000; $i++ ) {
	$value = '';
	for ( $n = mt_rand( 1, 7 ); $n > 0; $n-- ) {
		$value .= $signs[ array_rand( $signs ) ];
	}
	$is( 'round trip of ' . json_encode( $value ), array( $value, $value ), $text( $value ) );
}
$is( 'a yes or no and a number keep their type', array( 'a' => true, 'b' => false, 'c' => 12 ), PAC_Serializer::read( "---\na: true\nb: False\nc: 12\n---\nx" )['fields'] );
$is( 'a file without front matter says so', true, is_string( PAC_Serializer::read( 'x' ) ) );
$is( 'a line that is not front matter says so', true, is_string( PAC_Serializer::read( "---\njust words\n---\nx" ) ) );

echo count( $table ) . " cases of a push, $checks checks OK\n";
