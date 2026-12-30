<?php
/**
 * Runnable check: `wp pac push` never overwrites a post changed since its baseline (issue #7). Exits non-zero on failure.
 *
 *   gp wp <site> eval-file wp-content/plugins/pages-as-code/tools/check-push-guard.php
 *
 * Writes: two private test pages (`pac-guard-check-*`) and their files in a temp pages root; both are deleted at the
 * end, also on failure. Proves: push → editor edit → push is refused; pull → push is accepted; --force is accepted;
 * an unmanaged post is refused without expect_hash:, refused with a wrong one, accepted with the right one; a
 * pre-1.11 post (no _pac_content_hash) falls back to the revision time; a refusal writes nothing.
 */

PHP_SAPI === 'cli' || exit;

$fail = static function ( $msg ) {
	fwrite( STDERR, "FAIL: {$msg}\n" );
	exit( 1 );
};
$ok   = static function ( $msg ) {
	echo "ok  {$msg}\n";
};

// Setup: an administrator (as `--user=` would give), a throwaway pages root, cleanup on any exit.
$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
$admins || $fail( 'test setup: no administrator' );
wp_set_current_user( (int) $admins[0] );

$root = sys_get_temp_dir() . '/pac-guard-check-' . wp_generate_password( 8, false, false );
wp_mkdir_p( $root ) || $fail( "test setup: cannot create {$root}" );
add_filter( 'pac_pages_root', static function () use ( $root ) {
	return $root;
}, 999 );

$suffix  = strtolower( wp_generate_password( 6, false, false ) );
$slug    = 'pac-guard-check-' . $suffix;
$slug_u  = 'pac-guard-check-unmanaged-' . $suffix;
$created = array();
register_shutdown_function( static function () use ( &$created, $root ) {
	foreach ( $created as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( (array) glob( $root . '/*' ) as $f ) {
		is_file( $f ) && unlink( $f );
	}
	is_dir( $root ) && rmdir( $root );
} );

$para  = static function ( $text ) {
	return "<!-- wp:paragraph -->\n<p>{$text}</p>\n<!-- /wp:paragraph -->";
};
$write = static function ( $name, $slug, $body, $extra = '' ) use ( $root ) {
	file_put_contents( "{$root}/{$name}", "---\ntitle: PAC guard check\nslug: {$slug}\nstatus: private\n{$extra}---\n{$body}\n" );
};
$push  = static function ( $name, $force = false ) use ( $fail ) {
	$file = PAC_File::parse( $name );
	is_wp_error( $file ) && $fail( "parse {$name}: " . $file->get_error_message() );
	return PAC_Pusher::push( $file, array( 'force' => $force ) );
};
$expect_status = static function ( $result, $status, $what ) use ( $fail, $ok ) {
	if ( is_wp_error( $result ) ) {
		$fail( "{$what}: expected {$status}, got refusal " . $result->get_error_code() . ': ' . $result->get_error_message() );
	}
	$status === $result['status'] || $fail( "{$what}: expected {$status}, got {$result['status']}" );
	$ok( "{$what}: {$status}" );
	return $result;
};
// Everything a push could write: content, modified time, revision count, every meta row (straight from the db).
$state = static function ( $id ) {
	global $wpdb;
	clean_post_cache( $id );
	$p = get_post( $id );
	return array(
		'content'   => $p->post_content,
		'modified'  => $p->post_modified_gmt,
		'title'     => $p->post_title,
		'revisions' => count( wp_get_post_revisions( $id, array( 'fields' => 'ids' ) ) ),
		'meta'      => $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d ORDER BY meta_id", $id ), ARRAY_A ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	);
};
$expect_refusal = static function ( $name, $id, $code, $what ) use ( $push, $state, $fail, $ok ) {
	$before = $state( $id );
	$result = $push( $name );
	is_wp_error( $result ) || $fail( "{$what}: expected refusal {$code}, got {$result['status']}" );
	$code === $result->get_error_code() || $fail( "{$what}: expected {$code}, got " . $result->get_error_code() . ': ' . $result->get_error_message() );
	$before === $state( $id ) || $fail( "{$what}: the refusal changed the post (content, revisions or meta)" );
	$ok( "{$what}: refused ({$code}), nothing written" );
};
$editor_edit = static function ( $id, $text ) use ( $para ) {
	$r = wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $para( $text ) ) ), true );
	is_wp_error( $r ) && exit( 'FAIL: editor edit: ' . $r->get_error_message() . "\n" );
};

// 1. A post pac pushed: push → push again → change the file → push.
$write( 'a.html', $slug, $para( 'One' ) );
$id        = $expect_status( $push( 'a.html' ), 'created', 'first push' )['id'];
$created[] = $id;
get_post_meta( $id, '_pac_content_hash', true ) === PAC_Pusher::content_hash( get_post( $id )->post_content ) || $fail( '_pac_content_hash does not hold the stored content hash' );
$expect_status( $push( 'a.html' ), 'unchanged', 'same file again' );
$write( 'a.html', $slug, $para( 'Two' ) );
$expect_status( $push( 'a.html' ), 'updated', 'changed file, post untouched since the push' );

// 2. Edited in the editor after the push: the next push is refused.
$editor_edit( $id, 'Edited in wp-admin' );
$write( 'a.html', $slug, $para( 'Three' ) );
$expect_refusal( 'a.html', $id, 'pac_post_changed', 'push after an editor edit' );

// 3. Pull, then push: accepted, and the editor's text is what goes back.
$pulled = PAC_Puller::pull( $slug, 'page', array( 'force' => true ) );
is_wp_error( $pulled ) && $fail( 'pull: ' . $pulled->get_error_message() );
$raw = file_get_contents( "{$root}/{$pulled['file']}" );
false !== strpos( $raw, 'expect_hash: ' . PAC_Pusher::content_hash( get_post( $id )->post_content ) ) || $fail( 'pulled file carries no expect_hash: of the current content' );
file_put_contents( "{$root}/{$pulled['file']}", rtrim( $raw ) . "\n\n" . $para( 'Added after pull' ) . "\n" );
$expect_status( $push( $pulled['file'] ), 'updated', 'pull, then push' );
false !== strpos( get_post( $id )->post_content, 'Edited in wp-admin' ) || $fail( 'pull → push lost the editor edit' );

// 4. --force overwrites an edited post.
$editor_edit( $id, 'Edited again' );
$write( 'a.html', $slug, $para( 'Forced' ) );
$expect_refusal( 'a.html', $id, 'pac_post_changed', 'push after a second editor edit' );
$expect_status( $push( 'a.html', true ), 'updated', '--force after an editor edit' );
false !== strpos( get_post( $id )->post_content, 'Forced' ) || $fail( '--force did not write the file' );

// 5. Pre-1.11 post (no _pac_content_hash): the revision time decides.
delete_post_meta( $id, '_pac_content_hash' );
update_post_meta( $id, '_pac_last_push_gmt', gmdate( 'c', time() + 120 ) );
$write( 'a.html', $slug, $para( 'Legacy clean' ) );
$expect_status( $push( 'a.html' ), 'updated', 'pre-1.11 post, no revision after its last push' );
delete_post_meta( $id, '_pac_content_hash' );
update_post_meta( $id, '_pac_last_push_gmt', gmdate( 'c', time() - 3600 ) );
$editor_edit( $id, 'Legacy edit' );
$write( 'a.html', $slug, $para( 'Legacy push' ) );
$expect_refusal( 'a.html', $id, 'pac_post_changed', 'pre-1.11 post with a revision newer than its last push' );

// 6. A post pac never pushed (a live page the launch overwrites).
$uid = wp_insert_post( wp_slash( array( 'post_type' => 'page', 'post_status' => 'private', 'post_title' => 'Unmanaged', 'post_name' => $slug_u, 'post_content' => $para( 'Live text' ) ) ), true );
is_wp_error( $uid ) && $fail( 'test setup: ' . $uid->get_error_message() );
$created[] = $uid;
$right     = PAC_Pusher::content_hash( get_post( $uid )->post_content );
$wrong     = PAC_Pusher::content_hash( 'something else' );
$write( 'u.html', $slug_u, $para( 'New text' ) );
$expect_refusal( 'u.html', $uid, 'pac_unmanaged_post', 'unmanaged post, no expect_hash' );
$write( 'u.html', $slug_u, $para( 'New text' ), "expect_hash: {$wrong}\n" );
$expect_refusal( 'u.html', $uid, 'pac_expect_hash_mismatch', 'unmanaged post, wrong expect_hash' );
$write( 'u.html', $slug_u, $para( 'New text' ), "expect_hash: sha256:{$right}\n" );
$expect_status( $push( 'u.html' ), 'updated', 'unmanaged post, right expect_hash' );
'1' === get_post_meta( $uid, '_pac_managed', true ) || $fail( 'accepted push did not mark the post managed' );

// 6b. The same file again after an edit is refused, not called unchanged; --force puts the file back (#8, P1).
$editor_edit( $uid, 'Edited, file not touched' );
$expect_refusal( 'u.html', $uid, 'pac_post_changed', 'same file after an editor edit' );
$expect_status( $push( 'u.html', true ), 'updated', 'same file, --force' );
false !== strpos( get_post( $uid )->post_content, 'New text' ) || $fail( '--force with an unchanged file did not put it back' );
$before = $state( $uid );
$expect_status( $push( 'u.html' ), 'unchanged', 'same file, nothing edited' );
$before === $state( $uid ) || $fail( 'an unchanged push wrote something' );
file_put_contents( "{$root}/u.css", 'p{}' );
$ok( 'a stylesheet outside wp-content is not taken: ' . $expect_status( $push( 'u.html' ), 'unchanged', 'stylesheet beside it' )['status'] );

// 6c. Taken out of the file: pac's own field goes, another's stays, the status stays (#8, P3 and P4).
update_post_meta( $uid, 'pac_guard_theirs', 'keep' );
$write( 'u.html', $slug_u, $para( 'New text' ), "meta:\n  pac_guard_a: 'one'\n  pac_guard_b: \"back\\\\slash\"\n" );
$r = $expect_status( $push( 'u.html' ), 'updated', 'two fields added' );
array( 'meta pac_guard_a', 'meta pac_guard_b' ) === $r['changed'] || $fail( 'changed says: ' . implode( ', ', $r['changed'] ) );
'back\\slash' === get_post_meta( $uid, 'pac_guard_b', true ) || $fail( 'a backslash in a field was lost: ' . get_post_meta( $uid, 'pac_guard_b', true ) );
file_put_contents( "{$root}/u.html", "---\ntitle: 'Kakao: \"rå\", & ren'\nslug: {$slug_u}\nmeta:\n  pac_guard_a: 'one'\n---\n" . $para( 'New text' ) . "\n" );
$before = $state( $uid );
$dry    = PAC_Pusher::push( PAC_File::parse( 'u.html' ), array( 'dry_run' => true ) );
array( 'updated', array( 'title', '-meta pac_guard_b' ) ) === array( $dry['status'], $dry['changed'] ) || $fail( 'dry run says: ' . wp_json_encode( $dry ) );
$before === $state( $uid ) || $fail( 'the dry run wrote something' );
$expect_status( $push( 'u.html' ), 'updated', 'a field and the status taken out' );
metadata_exists( 'post', $uid, 'pac_guard_b' ) && $fail( 'the field taken out of the file is still on the post' );
'keep' === get_post_meta( $uid, 'pac_guard_theirs', true ) || $fail( 'a field pac never wrote was removed' );
'private' === get_post_status( $uid ) || $fail( 'a file without status: changed the status to ' . get_post_status( $uid ) );

// 6d. A title with quotes and a colon survives pull and push, over and over (#8, P2).
for ( $i = 0; $i < 3; $i++ ) {
	$pulled = PAC_Puller::pull( $slug_u, 'page', array( 'force' => true ) );
	$file   = PAC_File::parse( $pulled['file'] );
	get_post( $uid )->post_title === $file->title || $fail( "round {$i}: the pulled title reads {$file->title}" );
	$expect_status( PAC_Pusher::push( $file ), 'unchanged', "pull and push, round {$i}" );
}

// 6e. A pulled file has seen the whole page as it was then: its title may change in the file; one changed in WordPress since is safe.
$retitle = static function ( $title ) use ( $root, $pulled ) {
	file_put_contents( "{$root}/{$pulled['file']}", preg_replace( '/^title:.*$/m', "title: {$title}", file_get_contents( "{$root}/{$pulled['file']}" ) ) );
};
wp_update_post( array( 'ID' => $uid, 'post_title' => 'Changed in WordPress' ) );
$pulled = PAC_Puller::pull( $slug_u, 'page', array( 'force' => true ) );
$retitle( 'Changed in the file' );
$expect_status( $push( $pulled['file'] ), 'updated', 'pulled, then a new title in the file' );
wp_update_post( array( 'ID' => $uid, 'post_title' => 'Changed in WordPress again', 'post_status' => 'draft' ) );
$expect_refusal( $pulled['file'], $uid, 'pac_post_changed', 'the same file after the title and status changed in WordPress, though its expect_hash fits' );
PAC_Puller::pull( $slug_u, 'page', array( 'revision_suffix' => true ) );
$expect_refusal( $pulled['file'], $uid, 'pac_post_changed', 'a copy pulled beside the file does not make the file newer' );
array_map( 'unlink', glob( "{$root}/*.r*.html" ) );

// 6f. A push that changes only a field saves the post too: that is what empties the page cache.
$pulled = PAC_Puller::pull( $slug_u, 'page', array( 'force' => true ) );
file_put_contents( "{$root}/{$pulled['file']}", preg_replace( '/pac_guard_a: .*/', 'pac_guard_a: three', file_get_contents( "{$root}/{$pulled['file']}" ), -1, $n ) );
$saves = did_action( 'save_post_page' );
array( 'meta pac_guard_a' ) === $expect_status( $push( $pulled['file'] ), 'updated', 'only a field changed' )['changed'] && 1 === $n && did_action( 'save_post_page' ) === $saves + 1 || $fail( 'a push of one field did not save the post' );

$file = PAC_File::parse( '../' . basename( $root ) . '-x/../../etc/hostname' );
is_wp_error( $file ) && 'pac_path_traversal' === $file->get_error_code() || $fail( 'a path outside the root was read' );
$write( 'word.html', $slug_u, $para( 'x' ) );
file_put_contents( "{$root}/word.html", str_replace( 'status: private', 'status: pubilsh', file_get_contents( "{$root}/word.html" ) ) );
is_wp_error( PAC_File::parse( 'word.html' ) ) || $fail( 'a status WordPress does not know was accepted' );
$ok( 'a path outside the root and an unknown status are refused' );

// 7. A malformed expect_hash is a parse error, not a silent pass.
$write( 'bad.html', $slug_u, $para( 'x' ), "expect_hash: abc\n" );
is_wp_error( PAC_File::parse( 'bad.html' ) ) || $fail( 'malformed expect_hash parsed' );
$ok( 'malformed expect_hash: parse error' );

// 8. The CLI exposes --force on push and the hash command.
$cmd = WP_CLI::get_runner()->find_command_to_run( array( 'pac', 'push' ) );
( is_array( $cmd ) && false !== strpos( $cmd[0]->get_synopsis(), '--force' ) ) || $fail( 'wp pac push has no --force' );
WP_CLI::get_runner()->find_command_to_run( array( 'pac', 'hash' ) ) || $fail( 'wp pac hash not registered' );
$ok( 'wp pac push --force and wp pac hash registered' );

echo "OK\n";
