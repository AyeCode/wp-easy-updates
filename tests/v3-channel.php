<?php
// wp eval-file: checks for the AyeCode v3 beta channel (contract section 11): the mirrored state, the stable channel
// staying as it was, the update transient, plugins_api and the download on a v3 site, auto-updates, and the card.
// All HTTP is answered by a pre_http_request mock; nothing leaves the machine. Needs GeoDirectory and UsersWP
// installed (the free cores) and at least two AyeCode add-ons with an "Update ID".
$p = 0; $f = 0; $chk = function ( $n, $ok, $i = '' ) use ( &$p, &$f ) { WP_CLI::line( ( $ok ? 'ok   ' : 'FAIL ' ) . $n . ( $i ? "  $i" : '' ) ); $ok ? $p++ : $f++; };
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
require_once ABSPATH . 'wp-admin/includes/plugin-install.php';

global $wp_filter;
$admin = null;
foreach ( $wp_filter['upgrader_package_options']->callbacks as $prio => $cbs ) { foreach ( $cbs as $cb ) { if ( is_array( $cb['function'] ) && $cb['function'][0] instanceof External_Updates_Admin ) { $admin = $cb['function'][0]; } } }
$V = 'External_Updates_V3'; $U = 'External_Updates_V3_Upgrade';
$chk( 'found the WPEU admin instance and the v3 class', $admin && class_exists( $V ) );

$GD = 'geodirectory/geodirectory.php'; $UWP = 'userswp/userswp.php';
$all = get_plugins();
$chk( 'the free cores are installed and have no update headers', isset( $all[ $GD ], $all[ $UWP ] ) && empty( $all[ $GD ]['Update URL'] ) && empty( $all[ $UWP ]['Update URL'] ) );
$addons = array();
foreach ( $all as $pf => $pk ) { if ( ! empty( $pk['Update URL'] ) && External_Updates_API::is_ours( $pk['Update URL'] ) && absint( $pk['Update ID'] ) ) { $addons[] = $pf; } }
$A1 = isset( $addons[0] ) ? $addons[0] : ''; $A2 = isset( $addons[1] ) ? $addons[1] : ''; $A3 = isset( $addons[2] ) ? $addons[2] : '';
$chk( 'found three AyeCode add-ons with an Update ID', $A1 && $A2 && $A3, "$A1 $A2 $A3" );
$gd_v = $all[ $GD ]['Version']; $uwp_v = $all[ $UWP ]['Version'];

// State: the token and keys are filtered, the v3 options and the down flag are put back at the end.
$before = array( 'state' => get_site_option( $V::OPTION_STATE, null ), 'items' => get_site_option( $V::OPTION_ITEMS, null ), 'down' => get_option( 'exup_api_down_until' ) );
$base_filter = function () { return 'https://api.ayecode.io'; };
add_filter( 'wp_easy_updates_api_base', $base_filter );
$token = str_repeat( 'T', 43 ); $use_token = true;
$tok = function () use ( &$use_token, $token ) { return $use_token ? $token : ''; };
add_filter( 'pre_option_ayecode_connect_site_token', $tok );
add_filter( 'pre_option_exup_site_token', '__return_empty_string' );
add_filter( 'pre_option_exup_api_down_until', '__return_zero' );
add_filter( 'pre_option_exup_keys', '__return_empty_array' );
foreach ( array( 'wp_version_check', 'wp_update_plugins', 'wp_update_themes' ) as $core_cb ) { remove_action( 'upgrader_process_complete', $core_cb, 10 ); }
$admin_id = (int) current( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) ) );

$state = function ( $channel, $eligible = true, $age = 0 ) use ( $V ) { update_site_option( $V::OPTION_STATE, array( 'eligible' => $eligible, 'channel' => $channel, 'channel_at' => 'v3' === $channel ? '2026-12-08T10:46:35.269Z' : '', 'time' => time() - $age ) ); };
$items = function ( $plugins, $age = 0 ) use ( $V ) { update_site_option( $V::OPTION_ITEMS, array( 'time' => time() - $age, 'plugins' => $plugins ) ); };
$core_items = array(
	$GD  => array( 'plugin' => $GD, 'item_id' => 9000002, 'name' => 'GeoDirectory', 'installed' => $gd_v, 'v3_version' => '3.0.0-beta.1', 'active' => true, 'group' => 'ready' ),
	$UWP => array( 'plugin' => $UWP, 'item_id' => 9000003, 'name' => 'UsersWP', 'installed' => $uwp_v, 'v3_version' => '', 'active' => false, 'group' => 'missing' ),
	'wp-easy-updates/external-updates.php' => array( 'plugin' => 'wp-easy-updates/external-updates.php', 'item_id' => 9000001, 'name' => 'WP Easy Updates', 'installed' => '2.0.1', 'v3_version' => '', 'active' => true, 'group' => 'unchanged' ),
);

// HTTP mock: records every request, answers per path.
$hits = array(); $answer = array( 'code' => 200, 'body' => array() );
$spy = function ( $pre, $args, $url ) use ( &$hits, &$answer ) {
	$body = is_string( $args['body'] ) ? json_decode( $args['body'], true ) : $args['body'];
	$hits[] = array( 'url' => $url, 'args' => $args, 'body' => $body );
	$a = is_callable( $answer ) ? call_user_func( $answer, $url, $body ) : $answer;
	return array( 'response' => array( 'code' => $a['code'], 'message' => '' ), 'body' => wp_json_encode( $a['body'] ), 'headers' => array(), 'cookies' => array() );
};
add_filter( 'pre_http_request', $spy, 10, 3 );
$to = function ( $part ) use ( &$hits ) { return array_values( array_filter( $hits, function ( $h ) use ( $part ) { return false !== strpos( $h['url'], $part ); } ) ); };

// A fresh update check through the real filter (core runs it twice per check; the second run does the work).
$reset = function () use ( $admin ) { foreach ( array( 'has_plugin_check_run' => true, 'version_info_cache' => array() ) as $prop => $val ) { $r = new ReflectionProperty( 'External_Updates_Admin', $prop ); $r->setAccessible( true ); $r->setValue( $admin, $val ); } };
$wporg = function ( $slug, $file, $v = '2.99.0' ) { return (object) array( 'id' => 'w.org/plugins/' . $slug, 'slug' => $slug, 'plugin' => $file, 'new_version' => $v, 'url' => 'https://wordpress.org/plugins/' . $slug . '/', 'package' => 'https://downloads.wordpress.org/plugin/' . $slug . '.' . $v . '.zip' ); };
$run = function () use ( $admin, $reset, $wporg, $GD, $UWP, &$hits ) {
	$hits = array(); $reset();
	$t = new stdClass(); $t->last_checked = 1; $t->checked = array();
	$t->response  = array( $GD => $wporg( 'geodirectory', $GD ), $UWP => $wporg( 'userswp', $UWP ), 'hello.php' => $wporg( 'hello-dolly', 'hello.php' ) );
	$t->no_update = array( $GD => $wporg( 'geodirectory', $GD, '2.0' ), 'akismet/akismet.php' => $wporg( 'akismet', 'akismet/akismet.php', '5.3.3' ) );
	return apply_filters( 'pre_set_site_transient_update_plugins', $t );
};
$sent = function () use ( $to ) { $u = $to( '/v1/updates' ); $out = array(); foreach ( $u ? (array) $u[0]['body']['packages'] : array() as $pk ) { $out[ $pk['slug'] ] = $pk; } return $out; };
$link = function ( $id, $v, $ch = '' ) { return 'https://api.ayecode.io/dl/' . $id . '/' . $v . '?exp=9999999999&sid=7&k=&b=0' . ( $ch ? '&ch=' . $ch : '' ) . '&sig=abc'; };
$entry = function ( $slug, $v, $package, $extra = array() ) { return array_merge( array( 'new_version' => $v, 'stable_version' => '', 'name' => 'Name of ' . $slug, 'slug' => $slug, 'url' => '', 'package' => $package, 'download_link' => $package, 'sections' => serialize( array( 'description' => 'D', 'changelog' => 'v3 changelog' ) ), 'banners' => serialize( array( 'high' => '', 'low' => '' ) ), 'icons' => serialize( array( '1x' => 'https://example.com/i.png' ) ), 'tested' => '7.1.2', 'license' => 'free' ), $extra ); };

/* ---- 1. Stable channel: exactly as before ---- */
$state( 'stable' ); $items( $core_items );
$chk( 'stable mirror: is_v3() is false', ! $V::is_v3() );
$chk( 'stable: the cores are not managed packages', ! array_intersect( array( $GD, $UWP ), array_keys( $admin->get_packages_for_update( 'plugin' ) ) ) );
// A confused answer: v3 builds sent to a site whose own mirror says stable (and no site.v3 to move the mirror).
$answer = function ( $url, $body ) use ( $entry, $link, $A1, $A2 ) {
	if ( false === strpos( $url, '/v1/updates' ) ) { return array( 'code' => 200, 'body' => array() ); }
	return array( 'code' => 200, 'body' => array( 'packages' => array(
		$A1 => $entry( $A1, '99.0', $link( 1, '99.0' ) ),
		$A2 => $entry( $A2, '3.0.0-beta.1', $link( 2, '3.0.0-beta.1', 'v3' ), array( 'channel' => 'v3', 'v3_build' => 'v3' ) ),
	), 'site' => array( 'id' => 7, 'local' => true ) ) );
};
$t = $run(); $s = $sent();
$chk( 'stable: the cores are not sent to the API', $s && ! isset( $s[ $GD ] ) && ! isset( $s[ $UWP ] ), count( $s ) . ' packages' );
$chk( 'stable: add-ons are sent as before, with their Update ID', isset( $s[ $A1 ] ) && absint( $all[ $A1 ]['Update ID'] ) === (int) $s[ $A1 ]['item_id'] && $all[ $A1 ]['Version'] === $s[ $A1 ]['version'] );
$chk( 'stable: WordPress.org offer for a core is left alone', isset( $t->response[ $GD ] ) && 'w.org/plugins/geodirectory' === $t->response[ $GD ]->id && isset( $t->response[ $UWP ] ) && '2.0' === $t->no_update[ $GD ]->new_version );
$chk( 'stable: a normal add-on answer is offered', isset( $t->response[ $A1 ] ) && '99.0' === $t->response[ $A1 ]->new_version );
$chk( 'stable: a v3 answer is never offered (mirror is not v3)', ! isset( $t->response[ $A2 ] ) );
$chk( 'stable: other plugins untouched', isset( $t->response['hello.php'], $t->no_update['akismet/akismet.php'] ) );
$chk( 'stable: add-ons the batch did not answer are still asked about per product domain, as before', count( $to( '/v1/updates' ) ) > 1, count( $to( '/v1/updates' ) ) . ' requests' );
$chk( 'stable: no v3 check from the update cycle', ! $to( '/v1/connect/v3/' ) );
$hits = array();
$o = apply_filters( 'upgrader_package_options', array( 'package' => 'https://downloads.wordpress.org/plugin/geodirectory.2.99.0.zip', 'hook_extra' => array( 'plugin' => $GD ) ) );
$chk( 'stable: a core still downloads from WordPress.org, no API call', 'https://downloads.wordpress.org/plugin/geodirectory.2.99.0.zip' === $o['package'] && ! $hits );
$chk( 'stable: plugins_api for a core is not ours', false === $admin->plugins_api_filter( false, 'plugin_information', (object) array( 'slug' => 'geodirectory' ) ) && ! $hits );
$chk( 'stable: auto-update decision untouched', null === apply_filters( 'auto_update_plugin', null, (object) array( 'plugin' => $GD, 'new_version' => '2.99.0' ) ) && true === apply_filters( 'auto_update_plugin', true, (object) array( 'plugin' => $A1, 'new_version' => '99.0' ) ) );

/* ---- 2. The mirror ---- */
delete_site_option( $V::OPTION_STATE );
$answer = array( 'code' => 200, 'body' => array( 'packages' => array( $A1 => $entry( $A1, '99.0', '' ) ), 'site' => array( 'id' => 7, 'local' => true, 'v3' => array( 'eligible' => true, 'channel' => 'stable', 'channel_at' => null ) ) ) );
External_Updates_API::check_updates( array( $A1 => array( 'item_id' => 1, 'version' => '1.0' ) ) );
$st = $V::get_state();
$chk( 'site.v3 of an update check is mirrored', true === $st['eligible'] && 'stable' === $st['channel'] && $st['time'] > 0 );
$answer['body']['site']['v3'] = array( 'eligible' => true, 'channel' => 'v3', 'channel_at' => '2026-12-08T10:46:35.269Z' );
External_Updates_API::check_updates( array( $A1 => array( 'item_id' => 1, 'version' => '1.0' ) ) );
$st = $V::get_state();
$chk( 'a channel change on the API reaches the mirror', 'v3' === $st['channel'] && '2026-12-08T10:46:35.269Z' === $st['channel_at'] && $V::is_v3() );
$use_token = false;
$chk( 'without a site token the site is never treated as v3', ! $V::is_v3() );
$answer['body']['site']['v3'] = array( 'eligible' => false, 'channel' => 'stable', 'channel_at' => null );
External_Updates_API::check_updates( array( $A1 => array( 'item_id' => 1, 'version' => '1.0' ) ) );
$st = $V::get_state();
$chk( 'a request without the token cannot change the mirror', 'v3' === $st['channel'] );
$use_token = true;
$items( $core_items );
External_Updates_API::check_updates( array( $A1 => array( 'item_id' => 1, 'version' => '1.0' ) ) );
$st = $V::get_state(); $it = $V::get_items();
$chk( 'back to stable on the API (reset, reconnect): mirror follows and the snapshot goes', 'stable' === $st['channel'] && ! $st['eligible'] && ! $it['plugins'] );

/* ---- 3. Check and switch requests ---- */
$check_body = array(
	'eligible' => true, 'channel' => 'stable', 'channel_at' => null, 'can_switch' => false,
	'blockers' => array( array( 'code' => 'v3_active_missing', 'message' => 'Deactivate this plugin first, it has no v3 version yet: <b>Users</b>WP.' ) ),
	'ready' => array( array( 'plugin' => $GD, 'slug' => 'geodirectory', 'item_id' => 9000002, 'name' => 'GeoDirectory', 'installed' => $gd_v, 'active' => true, 'free' => true, 'v3_version' => '3.0.0-beta.1', 'requires_php' => '7.4', 'requires_wp' => '6.5' ) ),
	'missing' => array(
		array( 'plugin' => $UWP, 'slug' => 'userswp', 'item_id' => 9000003, 'name' => '<b>Users</b>WP', 'installed' => $uwp_v, 'active' => true, 'free' => true ),
		array( 'plugin' => $A1, 'slug' => dirname( $A1 ), 'item_id' => 11, 'name' => 'Addon <script>alert(1)</script>', 'installed' => '2.0', 'active' => false, 'free' => false ),
		array( 'plugin' => '../../evil.php', 'slug' => 'evil', 'item_id' => 12, 'name' => 'Evil', 'installed' => '1', 'active' => false ),
		array( 'plugin' => 'not-installed/not-installed.php', 'slug' => 'not-installed', 'item_id' => 13, 'name' => 'Gone', 'installed' => '1', 'active' => false ),
	),
	'unchanged' => array( array( 'plugin' => 'wp-easy-updates/external-updates.php', 'slug' => 'wp-easy-updates', 'item_id' => 9000001, 'name' => 'WP Easy Updates', 'installed' => '2.0.1', 'active' => true, 'free' => true ) ),
	'requirements' => array( array( 'id' => 'php', 'name' => 'PHP', 'required' => '7.4', 'current' => PHP_VERSION, 'pass' => true ), array( 'id' => 'wp', 'name' => 'WordPress', 'required' => '6.5', 'current' => '7.1', 'pass' => true ) ),
);
$hits = array(); $answer = array( 'code' => 200, 'body' => $check_body );
$r = $V::check(); $h = $hits ? $hits[0] : array();
$chk( 'check: POST /v1/connect/v3/check with the Bearer site token', count( $hits ) === 1 && 'https://api.ayecode.io/v1/connect/v3/check' === $h['url'] && 'Bearer ' . $token === $h['args']['headers']['Authorization'] && true === $h['args']['sslverify'] );
$pl = $h ? $h['body']['plugins'] : array();
$chk( 'check: every installed plugin with version and active flag', count( $pl ) === count( $all ) && $pl[ $GD ]['v'] === $gd_v && ( is_plugin_active( $GD ) ? 1 : 0 ) === $pl[ $GD ]['a'] && ! isset( $pl[ $GD ]['id'] ) );
$chk( 'check: the Update ID goes as id where a plugin has one', isset( $pl[ $A1 ]['id'] ) && absint( $all[ $A1 ]['Update ID'] ) === $pl[ $A1 ]['id'] );
$lead = 0; foreach ( $all as $pf => $pd ) { if ( absint( $pd['Update ID'] ) || in_array( dirname( $pf ), $V::core_folders(), true ) || ( ! empty( $pd['Update URL'] ) && External_Updates_API::is_ours( $pd['Update URL'] ) ) ) { $lead++; } }
$order = array_flip( array_keys( $pl ) ); $last = 0; foreach ( array_merge( $addons, array( $GD, $UWP ) ) as $pf ) { $last = max( $last, $order[ $pf ] ); }
$chk( 'check: AyeCode plugins lead the list (the API reads the first 300)', $last < $lead && $lead < count( $pl ), "last at $last of $lead leading, " . count( $pl ) . ' in all' );
$chk( 'check: php and wp versions sent', $h && PHP_VERSION === $h['body']['php'] && get_bloginfo( 'version' ) === $h['body']['wp'] );
$it = $V::get_items(); $st = $V::get_state();
$chk( 'check: state mirrored from the answer', is_array( $r ) && $st['eligible'] && 'stable' === $st['channel'] );
$chk( 'check: snapshot keeps the groups and item ids', isset( $it['plugins'][ $GD ] ) && 9000002 === $it['plugins'][ $GD ]['item_id'] && 'ready' === $it['plugins'][ $GD ]['group'] && 'missing' === $it['plugins'][ $UWP ]['group'] && 'unchanged' === $it['plugins']['wp-easy-updates/external-updates.php']['group'] );
$chk( 'check: rows for unknown paths or plugins not installed are dropped', ! isset( $it['plugins']['../../evil.php'] ) && ! isset( $it['plugins']['not-installed/not-installed.php'] ) && 4 === count( $it['plugins'] ) );
$chk( 'check: still on stable, so the cores are not managed yet', ! isset( $admin->get_packages_for_update( 'plugin' )[ $GD ] ) );
$use_token = false; $hits = array();
$r = $V::check();
$chk( 'check: no token, no request', is_wp_error( $r ) && 'no_token' === $r->get_error_code() && ! $hits );
$use_token = true;

$hits = array(); $answer = array( 'code' => 409, 'body' => array( 'error' => 'v3_active_missing', 'message' => 'Deactivate this plugin first, it has no v3 version yet: UsersWP.' ) + $check_body );
$r = $V::switch_channel(); $h = $hits ? $hits[0] : array();
$chk( 'switch: POST /v1/connect/v3/switch with the same body', $h && 'https://api.ayecode.io/v1/connect/v3/switch' === $h['url'] && isset( $h['body']['plugins'][ $GD ], $h['body']['php'], $h['body']['wp'] ) );
$data = is_wp_error( $r ) ? $r->get_error_data() : array();
$chk( 'switch refused: the API message and the whole check come back', is_wp_error( $r ) && 'api_error' === $r->get_error_code() && false !== strpos( $r->get_error_message(), 'Deactivate this plugin first' ) && 'v3_active_missing' === $data['error'] && isset( $data['ready'], $data['missing'] ) );
$chk( 'switch refused: still stable', ! $V::is_v3() );
$answer = array( 'code' => 200, 'body' => array( 'success' => true, 'changed' => true ) + array_merge( $check_body, array( 'channel' => 'v3', 'channel_at' => '2026-12-08T10:46:35.269Z', 'can_switch' => false, 'blockers' => array() ) ) );
$r = $V::switch_channel();
$chk( 'switch accepted: the mirror is v3', ! is_wp_error( $r ) && $V::is_v3() && '2026-12-08T10:46:35.269Z' === $V::get_state()['channel_at'] );

/* ---- 4. v3 channel: the update transient ---- */
$state( 'v3' ); $items( $core_items );
$pk = $admin->get_packages_for_update( 'plugin' );
$chk( 'v3: the cores become managed packages with the item ids of the check', isset( $pk[ $GD ], $pk[ $UWP ] ) && 9000002 === $pk[ $GD ]['Update ID'] && 9000003 === $pk[ $UWP ]['Update ID'] && External_Updates_API::is_ours( $pk[ $GD ]['Update URL'] ) );
$chk( 'v3: a plugin that runs beside v3 keeps its own source', false !== strpos( $pk['wp-easy-updates/external-updates.php']['Update URL'], 'github.com' ) );
$v3_answer = function ( $url, $body ) use ( $entry, $link, $GD, $UWP, $A1, $A2, $A3, $gd_v, $uwp_v, $all ) {
	if ( false !== strpos( $url, '/v1/connect/v3/check' ) ) { return array( 'code' => 500, 'body' => array() ); }
	if ( false === strpos( $url, '/v1/updates' ) ) { return array( 'code' => 200, 'body' => array() ); }
	$on = array( 'channel' => 'v3' );
	return array( 'code' => 200, 'body' => array( 'packages' => array(
		$GD  => $entry( $GD, '3.0.0-beta.1', $link( 9000002, '3.0.0-beta.1', 'v3' ), $on + array( 'v3_build' => 'v3' ) ),
		$UWP => $entry( $UWP, $uwp_v, '', $on + array( 'v3_build' => 'held' ) ),
		$A1  => $entry( $A1, '3.0.0-beta.1', $link( 1, '3.0.0-beta.1', 'v3' ), $on + array( 'v3_build' => 'v3' ) ),
		$A2  => $entry( $A2, $all[ $A2 ]['Version'], '', $on + array( 'v3_build' => 'held' ) ),
		$A3  => $entry( $A3, '99.0', $link( 3, '99.0' ) ), // no channel: not an answer for a v3 site
	), 'site' => array( 'id' => 7, 'local' => true, 'v3' => array( 'eligible' => true, 'channel' => 'v3', 'channel_at' => '2026-12-08T10:46:35.269Z' ) ) ) );
};
$answer = $v3_answer;
$t = $run(); $s = $sent();
$chk( 'v3: the cores go in the update request with their item ids and versions', isset( $s[ $GD ], $s[ $UWP ] ) && 9000002 === (int) $s[ $GD ]['item_id'] && $gd_v === $s[ $GD ]['version'] && 9000003 === (int) $s[ $UWP ]['item_id'] );
$chk( 'v3: wp-easy-updates itself is not sent to the API', ! isset( $s['wp-easy-updates/external-updates.php'] ) );
$chk( 'v3: the request carries the site token and asks for fresh links', 'Bearer ' . $token === $to( '/v1/updates' )[0]['args']['headers']['Authorization'] && true === $to( '/v1/updates' )[0]['body']['fresh_links'] );
$o = isset( $t->response[ $GD ] ) ? $t->response[ $GD ] : null;
$chk( 'v3 core: our v3 offer replaces the WordPress.org one in response', $o && '3.0.0-beta.1' === $o->new_version && $link( 9000002, '3.0.0-beta.1', 'v3' ) === $o->package && $GD === $o->plugin && 'v3' === $o->v3_build, $o ? $o->package : 'no offer' );
$chk( 'v3 core: the WordPress.org no_update entry is gone', ! isset( $t->no_update[ $GD ] ) );
$chk( 'v3 core: icons arrive as an array', $o && is_array( $o->icons ) && isset( $o->icons['1x'] ) && ! isset( $o->sections ) );
$chk( 'v3 held core: no update row, and the WordPress.org v2 offer is removed', ! isset( $t->response[ $UWP ] ) );
$n = isset( $t->no_update[ $UWP ] ) ? $t->no_update[ $UWP ] : null;
$chk( 'v3 held core: our no_update entry, installed version, no package', $n && $uwp_v === $n->new_version && '' === $n->package && $UWP === $n->plugin && ! isset( $n->id ) );
$chk( 'v3 add-on with a v3 build is offered', isset( $t->response[ $A1 ] ) && '3.0.0-beta.1' === $t->response[ $A1 ]->new_version && false !== strpos( $t->response[ $A1 ]->package, 'ch=v3' ) );
$chk( 'v3 held add-on: no update row', ! isset( $t->response[ $A2 ] ) && ! isset( $t->no_update[ $A2 ] ) );
$chk( 'v3: an entry that does not say it is for the v3 channel is not offered', ! isset( $t->response[ $A3 ] ) );
$chk( 'v3: other plugins keep their WordPress.org entries', isset( $t->response['hello.php'], $t->no_update['akismet/akismet.php'] ) );
$chk( 'v3: one batched request and no per product domain follow-up (those only know version 2)', 1 === count( $to( '/v1/updates' ) ) && 1 === count( $hits ) - count( $to( 'api.github.com' ) ), count( $hits ) . ' requests' );
$chk( 'v3: fresh snapshot, so no check from the update cycle', ! $to( '/v1/connect/v3/check' ) );

// Up to date on v3: our entry takes the no_update place.
$answer = function ( $url, $body ) use ( $entry, $link, $GD, $gd_v ) {
	return array( 'code' => 200, 'body' => array( 'packages' => array( $GD => $entry( $GD, $gd_v, $link( 9000002, $gd_v, 'v3' ), array( 'channel' => 'v3', 'v3_build' => 'v3' ) ) ), 'site' => array( 'id' => 7, 'v3' => array( 'eligible' => true, 'channel' => 'v3', 'channel_at' => '2026-12-08T10:46:35.269Z' ) ) ) );
};
$t = $run();
$chk( 'v3 core, nothing newer: no row, our entry in no_update', ! isset( $t->response[ $GD ] ) && isset( $t->no_update[ $GD ] ) && ! isset( $t->no_update[ $GD ]->id ) && $gd_v === $t->no_update[ $GD ]->new_version );

// API down on a v3 site: nothing is offered for our plugins, not from WordPress.org and not from the product domains.
$answer = array( 'code' => 500, 'body' => array() );
$t = $run();
$chk( 'v3, API down: no WordPress.org v2 offer for the cores', ! isset( $t->response[ $GD ] ) && ! isset( $t->response[ $UWP ] ) && isset( $t->response['hello.php'] ) );
$chk( 'v3, API down: no legacy request to a product domain', 1 === count( $hits ) - count( $to( 'api.github.com' ) ), count( $hits ) . ' requests' );

// An old snapshot is refreshed from the update cycle, and a core the API has only now grouped is picked up at once.
$items( array( $GD => $core_items[ $GD ] ), DAY_IN_SECONDS );
$answer = function ( $url, $body ) use ( $check_body, $v3_answer ) {
	if ( false !== strpos( $url, '/v1/connect/v3/check' ) ) { return array( 'code' => 200, 'body' => array_merge( $check_body, array( 'channel' => 'v3', 'channel_at' => '2026-12-08T10:46:35.269Z' ) ) ); }
	return $v3_answer( $url, $body );
};
$t = $run(); $s = $sent();
$chk( 'v3: a snapshot older than six hours is refreshed with one check', 1 === count( $to( '/v1/connect/v3/check' ) ) && time() - $V::get_items()['time'] < 60 );
$chk( 'v3: a core that was not in the old snapshot is in the same update request', isset( $s[ $UWP ] ) && 9000003 === (int) $s[ $UWP ]['item_id'] );
$t = $run();
$chk( 'v3: not checked again on the next update check', ! $to( '/v1/connect/v3/check' ) );
$items( $core_items );

/* ---- 5. v3 channel: plugins_api ---- */
$answer = $v3_answer; $hits = array();
$api = plugins_api( 'plugin_information', array( 'slug' => 'geodirectory' ) );
$chk( 'v3 core details by folder: answered by the API, not WordPress.org', is_object( $api ) && ! is_wp_error( $api ) && '3.0.0-beta.1' === $api->version && 'geodirectory' === $api->slug && 'v3 changelog' === $api->sections['changelog'] && 1 === count( $hits ) && false !== strpos( $hits[0]['url'], '/v1/updates' ), is_wp_error( $api ) ? $api->get_error_message() : '' );
$chk( 'v3 core details: asked with the item id, as a one-off lookup', 9000002 === (int) $hits[0]['body']['packages'][0]['item_id'] && ! isset( $hits[0]['body']['versions'] ) );
$api = plugins_api( 'plugin_information', array( 'slug' => $GD ) );
$chk( 'v3 core details by plugin file', is_object( $api ) && ! is_wp_error( $api ) && '3.0.0-beta.1' === $api->new_version && $link( 9000002, '3.0.0-beta.1', 'v3' ) === $api->download_link );
$hits = array();
$api = $admin->plugins_api_filter( false, 'plugin_information', (object) array( 'slug' => 'hello-dolly' ) );
$chk( 'v3: plugins_api for an unrelated plugin is not ours', false === $api && ! $hits );
$answer = function ( $url, $body ) use ( $entry ) {
	return array( 'code' => 200, 'body' => array( 'packages' => array( 'not-installed-x' => $entry( 'not-installed-x', '', '', array( 'name' => 'Custom Post Types', 'channel' => 'v3', 'v3_build' => 'held' ) ) ), 'site' => array( 'id' => 7 ) ) );
};
$_REQUEST['update_url'] = 'https://wpgeodirectory.com'; $_REQUEST['item_id'] = 65108;
$api = plugins_api( 'plugin_information', array( 'slug' => 'not-installed-x' ) );
unset( $_REQUEST['update_url'], $_REQUEST['item_id'] );
$chk( 'v3 install of a product with no v3 build: refused with a clear message', is_wp_error( $api ) && 'v3_no_build' === $api->get_error_code() && false !== strpos( $api->get_error_message(), 'Custom Post Types has no v3 version yet' ), is_wp_error( $api ) ? $api->get_error_message() : 'not an error' );

/* ---- 6. v3 channel: the download ---- */
$fresh = $link( 9000002, '3.0.0-beta.1', 'v3' ) . '&fresh=1';
$answer = array( 'code' => 200, 'body' => array( 'package' => $fresh ) ); $hits = array();
$o = apply_filters( 'upgrader_package_options', array( 'package' => $link( 9000002, '3.0.0-beta.1', 'v3' ), 'hook_extra' => array( 'plugin' => $GD ) ) );
$h = $hits ? $hits[0] : array();
$chk( 'v3 core download: a fresh link from /v1/download-link for its item id', $fresh === $o['package'] && $h && 'https://api.ayecode.io/v1/download-link' === $h['url'] && 9000002 === $h['body']['item_id'] && 'Bearer ' . $token === $h['args']['headers']['Authorization'] && ! isset( $h['body']['license'] ) );
$hits = array();
$o = apply_filters( 'upgrader_package_options', array( 'package' => 'https://downloads.wordpress.org/plugin/geodirectory.2.99.0.zip', 'hook_extra' => array( 'plugin' => $GD ) ) );
$chk( 'v3 core download: a WordPress.org package (stale offer) is replaced by the API link', $fresh === $o['package'] && 1 === count( $hits ) );
$answer = array( 'code' => 200, 'body' => array( 'package' => 'https://evil.example/geodirectory.zip' ) );
$o = apply_filters( 'upgrader_package_options', array( 'package' => $link( 9000002, '3.0.0-beta.1', 'v3' ), 'hook_extra' => array( 'plugin' => $GD ) ) );
$chk( 'v3 core download: a link on another host is not used', $link( 9000002, '3.0.0-beta.1', 'v3' ) === $o['package'] );
$o = apply_filters( 'upgrader_package_options', array( 'package' => 'https://downloads.wordpress.org/plugin/geodirectory.2.99.0.zip', 'hook_extra' => array( 'plugin' => $GD ) ) );
$chk( 'v3 core download: with no usable API link the WordPress.org zip is still not installed', '' === $o['package'] );
$answer = array( 'code' => 200, 'body' => array( 'package' => 'https://api.ayecode.io.evil.example/dl/9000002/3.0.0' ) );
$o = apply_filters( 'upgrader_package_options', array( 'package' => $link( 9000002, '3.0.0-beta.1', 'v3' ), 'hook_extra' => array( 'plugin' => $GD ) ) );
$chk( 'v3 core download: a look-alike host is not used', $link( 9000002, '3.0.0-beta.1', 'v3' ) === $o['package'] );
$hits = array();
$o = apply_filters( 'upgrader_package_options', array( 'package' => 'https://downloads.wordpress.org/plugin/hello-dolly.1.7.zip', 'hook_extra' => array( 'plugin' => 'hello.php' ) ) );
$chk( 'v3: other WordPress.org plugins download as always', 'https://downloads.wordpress.org/plugin/hello-dolly.1.7.zip' === $o['package'] && ! $hits );

// The real upgrader, stopped before the download: what core would fetch, and what it shows when refused.
$downloaded = array();
$stop = function ( $r, $package ) use ( &$downloaded ) { $downloaded[] = $package; return new WP_Error( 'wpeu_test_stop', 'stopped by test' ); };
add_filter( 'upgrader_pre_download', $stop, 1, 2 );
$offer = (object) array( 'slug' => $GD, 'plugin' => $GD, 'new_version' => '3.0.0-beta.1', 'package' => $link( 9000002, '3.0.0-beta.1', 'v3' ), 'v3_build' => 'v3', 'channel' => 'v3' );
$tr = function () use ( $GD, &$offer ) { $t = new stdClass(); $t->last_checked = time(); $t->checked = array(); $t->response = array( $offer->plugin => $offer ); return $t; };
add_filter( 'site_transient_update_plugins', $tr );
$answer = array( 'code' => 200, 'body' => array( 'package' => $fresh ) );
$up = new Plugin_Upgrader( new Automatic_Upgrader_Skin() );
$up->upgrade( $GD );
$chk( 'v3 core update: core would download the fresh v3 link', array( $fresh ) === $downloaded, implode( ' ', $downloaded ) );
remove_filter( 'upgrader_pre_download', $stop, 1 );
$refuse = function ( $file, $bulk = false ) use ( &$offer ) {
	$offer = (object) array( 'slug' => $file, 'plugin' => $file, 'new_version' => '99.0', 'package' => '' );
	ob_start();
	if ( $bulk ) { $up = new Plugin_Upgrader( new Bulk_Plugin_Upgrader_Skin() ); $up->bulk_upgrade( array( $file ) ); } else { $up = new Plugin_Upgrader( new Plugin_Upgrader_Skin( array( 'plugin' => $file ) ) ); $up->upgrade( $file ); }
	ob_end_clean();
	return $up->strings['no_package'];
};
$no_build = 'Custom <b>Post</b> Types has no v3 version yet. This site is on the v3 channel, so it will update when one is released.';
$answer = array( 'code' => 409, 'body' => array( 'error' => 'v3_no_build', 'message' => $no_build ) );
$msg = $refuse( $A2 );
$chk( 'v3_no_build on an add-on update: the API message, escaped', false !== strpos( $msg, 'Custom &lt;b&gt;Post&lt;/b&gt; Types has no v3 version yet.' ), $msg );
$chk( 'v3_no_build: nothing about licence keys', false === stripos( $msg, 'licence key' ) );
$msg = $refuse( $UWP, true );
$chk( 'v3_no_build on a core in a bulk update: the same clean message', false !== strpos( $msg, 'has no v3 version yet.' ) && false === stripos( $msg, 'licence key' ), $msg );
$answer = array( 'code' => 403, 'body' => array( 'error' => 'expired', 'message' => 'Your licence has expired.' ) );
$msg = $refuse( $A2 );
$chk( 'v3: a licence refusal on a paid add-on still says where the key goes', false !== strpos( $msg, 'Your licence has expired.' ) && false !== strpos( $msg, 'Licence key' ), $msg );
remove_filter( 'site_transient_update_plugins', $tr );

/* ---- 7. Auto-updates ---- */
$auto = function ( $file, $new, $build = 'v3', $default = true ) { $i = (object) array( 'plugin' => $file, 'new_version' => $new ); if ( $build ) { $i->v3_build = $build; $i->channel = 'v3'; } return apply_filters( 'auto_update_plugin', $default, $i ); };
$chk( 'auto-update: the first v3 build of a v2 plugin is never applied in the background', false === $auto( $GD, '3.0.0-beta.1' ) && false === $auto( $UWP, '3.0.0' ) );
$chk( 'auto-update: refused even when something forces auto-updates on', false === ( function () use ( $auto, $GD ) { add_filter( 'auto_update_plugin', '__return_true', 99 ); $r = $auto( $GD, '3.0.0-beta.1', 'v3', null ); remove_filter( 'auto_update_plugin', '__return_true', 99 ); return $r; } )() );
$chk( 'auto-update: v3 to v3 follows the site setting', ! $V::is_major_jump( '3.0.0-beta.1', '3.0.0-beta.2' ) && ! $V::is_major_jump( '3.0.0', '3.1.4' ) && $V::is_major_jump( '2.8.120', '3.0.0-beta.1' ) && $V::is_major_jump( '0.1.62', '3.0.0' ) && $V::is_major_jump( '4.2', '5.0.0' ) );
$chk( 'auto-update: stable and held entries are left to the site setting', true === $auto( $A1, '99.0', 'stable' ) && null === $auto( $A1, '99.0', '', null ) && true === $auto( 'hello.php', '9.0', '' ) );

/* ---- 8. The card ---- */
wp_set_current_user( $admin_id );
$state( 'stable', false ); $items( array() );
$chk( 'card: not shown when the beta is not allowed for the site', '' === $V::get_card() );
$state( 'stable', false, HOUR_IN_SECONDS );
$card = $V::get_card();
$chk( 'card: an old mirror leaves only a hidden placeholder that asks again', false !== strpos( $card, 'd-none' ) && false !== strpos( $card, 'data-refresh="1"' ) && false === strpos( $card, 'card-body' ) );
$state( 'stable', true );
$card = $V::get_card();
$chk( 'card: shown when eligible, with the title and one button', false !== strpos( $card, 'AyeCode v3 beta' ) && false !== strpos( $card, 'Check this site' ) && 1 === substr_count( $card, '<button' ) && false !== strpos( $card, 'one-way upgrade' ) );
$chk( 'card: carries its nonce and AJAX address, no data-refresh while fresh', false !== strpos( $card, 'data-nonce="' . wp_create_nonce( 'exup-v3' ) . '"' ) && false !== strpos( $card, 'admin-ajax.php' ) && false === strpos( $card, 'data-refresh' ) );
$chk( 'card: no hard-coded colours or inline styles', ! preg_match( '/style=|#[0-9a-f]{3,6}\b|bg-white|bg-light|text-dark/i', $card . $V::view_check( $check_body ) . $V::view_status( $V::get_card_data() ) ) );
$use_token = false;
$chk( 'card: not shown without a site token', '' === $V::get_card() );
$use_token = true;
wp_set_current_user( 0 );
$chk( 'card: not shown to a user who cannot update plugins', '' === $V::get_card() );
wp_set_current_user( $admin_id );
$cores_filter = function () { return array( 'akismet' ); }; // any installed plugin at version 3 or higher stands in for a v3 core
add_filter( 'wp_easy_updates_v3_cores', $cores_filter );
$state( 'stable', false );
$card = $V::get_card();
$chk( 'card: a v3 core on a stable channel shows the warning and offers the flow again', false !== strpos( $card, 'no longer on the v3 beta channel' ) && false !== strpos( $card, 'Akismet' ) && false !== strpos( $card, 'Check this site' ) );
remove_filter( 'wp_easy_updates_v3_cores', $cores_filter );

$html = $V::view_check( $check_body );
$chk( 'check view: the three groups', false !== strpos( $html, 'Will update to v3' ) && false !== strpos( $html, 'No v3 version yet' ) && false !== strpos( $html, 'Requirements' ) && false !== strpos( $html, $gd_v . ' to 3.0.0-beta.1' ) );
$chk( 'check view: API text is escaped', false === strpos( $html, '<script>' ) && false === strpos( $html, '<b>Users' ) && false !== strpos( $html, '&lt;b&gt;Users&lt;/b&gt;WP' ) && false === strpos( $html, 'alert(1)<' ) );
$chk( 'check view: an active plugin with no v3 version gets a Deactivate button, an inactive one does not', 1 === substr_count( $html, 'data-exup-v3-step="deactivate"' ) && false !== strpos( $html, 'data-plugin="' . $UWP . '"' ) && false !== strpos( $html, 'Inactive, nothing to do' ) );
$chk( 'check view: says the features are unavailable until the v3 version arrives as an update', false !== strpos( $html, 'will be unavailable on this site until their v3 version is released' ) && false !== strpos( $html, 'normal update' ) );
$chk( 'check view: blockers shown, the upgrade button disabled and no link to the upgrade screen', false !== strpos( $html, 'Deactivate this plugin first' ) && (bool) preg_match( '/<button type="button" class="btn btn-primary" disabled>Upgrade to version 3</', $html ) && false === strpos( $html, 'ayecode-v3-upgrade' ) && false !== strpos( $html, 'Check again' ) );
$chk( 'check view: the quiet line for unchanged plugins', false !== strpos( $html, 'Not affected: WP Easy Updates.' ) );
$ok_body = array_merge( $check_body, array( 'can_switch' => true, 'blockers' => array(), 'missing' => array( $check_body['missing'][1] ) ) );
$html = $V::view_check( $ok_body );
$chk( 'check view, can switch: the button is a link to the upgrade screen', (bool) preg_match( '/<a class="btn btn-primary" href="[^"]*page=ayecode-v3-upgrade">Upgrade to version 3</', $html ) && false === strpos( $html, 'exup-v3-step-confirm' ) );
$fail_body = array_merge( $ok_body, array( 'can_switch' => false, 'requirements' => array( array( 'id' => 'php', 'name' => 'PHP', 'required' => '9.9', 'current' => PHP_VERSION, 'pass' => false ), $check_body['requirements'][1] ), 'blockers' => array( array( 'code' => 'v3_requirements_failed', 'message' => 'v3 needs PHP 9.9 or newer.' ) ) ) );
$html = $V::view_check( $fail_body );
$chk( 'check view, requirement failed: Fail shown, no upgrade button at all', false !== strpos( $html, '>Fail<' ) && false !== strpos( $html, '>Pass<' ) && false === strpos( $html, 'Upgrade to version 3' ) && false !== strpos( $html, 'v3 needs PHP 9.9 or newer.' ) );
$html = $V::view_check( array_merge( $ok_body, array( 'can_switch' => true, 'requirements' => $fail_body['requirements'] ) ) );
$chk( 'check view: can_switch from the API never overrides a failed requirement', false === strpos( $html, 'Upgrade to version 3' ) );

$local = function () { return '1'; }; $live = function () { return '0'; };
add_filter( 'pre_option_ayecode_connect_local_site', $local );
$chk( 'a site AyeCode Connect flags as local does not look live', ! $V::looks_live() && false === strpos( $U::view_confirm(), 'This looks like a live site.' ) );
remove_filter( 'pre_option_ayecode_connect_local_site', $local );
add_filter( 'pre_option_ayecode_connect_local_site', $live );
$home = function () { return 'https://www.example.org'; };
add_filter( 'pre_option_home', $home );
$chk( 'a production site on a public host looks live, and the confirmation says so', $V::looks_live() && false !== strpos( $U::view_confirm(), 'This looks like a live site.' ) );
$env = getenv( 'WP_ENVIRONMENT_TYPE' );
remove_filter( 'pre_option_home', $home );
foreach ( array( 'http://localhost/v2', 'https://shop.test', 'http://192.168.1.20' ) as $u ) { $hf = function () use ( $u ) { return $u; }; add_filter( 'pre_option_home', $hf ); $chk( 'not live: ' . $u, ! $V::looks_live() ); remove_filter( 'pre_option_home', $hf ); }
remove_filter( 'pre_option_ayecode_connect_local_site', $live );

$state( 'v3' ); $items( $core_items );
$card = $V::get_card();
$chk( 'status panel: on the v3 beta, the date, the waiting plugins, the Updates link', false !== strpos( $card, 'This site is on the v3 beta' ) && false !== strpos( $card, wp_date( get_option( 'date_format' ), strtotime( '2026-12-08T10:46:35.269Z' ) ) ) && false !== strpos( $card, '>UsersWP<' ) && false !== strpos( $card, 'update-core.php' ) );
$chk( 'status panel: no switch and no way back', false === strpos( $card, 'data-exup-v3-step="switch"' ) && false === strpos( $card, 'Check this site' ) && false === strpos( $card, 'exup-v3-confirm-box' ) );

/* ---- 9. AJAX ---- */
add_filter( 'wp_doing_ajax', '__return_true' );
$die = function () { return function () { throw new Exception( 'wp_die' ); }; };
add_filter( 'wp_die_ajax_handler', $die ); add_filter( 'wp_die_handler', $die );
$ajax = function ( $post ) use ( $V ) {
	$_POST = $post; $_REQUEST = $post;
	ob_start();
	try { $V::ajax(); } catch ( Exception $e ) { } // phpcs:ignore
	$out = ob_get_clean(); $_POST = array(); $_REQUEST = array();
	$json = json_decode( $out, true );
	return is_array( $json ) ? $json : array( 'raw' => $out );
};
$ajaxu = function ( $post ) use ( $U ) {
	$_POST = $post; $_REQUEST = $post;
	ob_start();
	try { $U::ajax(); } catch ( Exception $e ) { } // phpcs:ignore
	$out = ob_get_clean(); $_POST = array(); $_REQUEST = array();
	$json = json_decode( $out, true );
	return is_array( $json ) ? $json : array( 'raw' => $out );
};
$nonce = wp_create_nonce( 'exup-v3' ); $nonce_u = wp_create_nonce( 'exup-v3-upgrade' );
$state( 'stable', true ); $hits = array();
$r = $ajaxu( array( 'step' => 'start', 'confirm' => 1 ) );
$chk( 'AJAX upgrade: no nonce, nothing happens', empty( $r['success'] ) && ! $hits && ! $V::is_v3() );
$r = $ajaxu( array( 'step' => 'start', 'confirm' => 1, 'security' => 'wrong' ) );
$chk( 'AJAX upgrade: wrong nonce, nothing happens', empty( $r['success'] ) && ! $hits );
wp_set_current_user( 0 );
$r = $ajaxu( array( 'step' => 'start', 'confirm' => 1, 'security' => $nonce_u ) );
$chk( 'AJAX upgrade: a user who cannot update plugins is refused before anything else', isset( $r['success'] ) && false === $r['success'] && ! $hits );
wp_set_current_user( $admin_id ); $nonce = wp_create_nonce( 'exup-v3' ); $nonce_u = wp_create_nonce( 'exup-v3-upgrade' );
$r = $ajaxu( array( 'step' => 'start', 'security' => $nonce_u ) );
$chk( 'AJAX start: needs the backup confirmation', false === $r['success'] && ! $hits && false !== strpos( $r['data']['message'], 'backup first' ) );
$answer = array( 'code' => 200, 'body' => $check_body );
$r = $ajax( array( 'step' => 'check', 'security' => $nonce ) );
$chk( 'AJAX check: returns the check view', ! empty( $r['success'] ) && false !== strpos( $r['data']['html'], 'Will update to v3' ) && 1 === count( $to( '/v1/connect/v3/check' ) ) );
foreach ( array( 'v3_not_eligible' => 403, 'v3_nothing_ready' => 409, 'v3_requirements_failed' => 409, 'v3_active_missing' => 409 ) as $code => $status ) {
	$answer = array( 'code' => $status, 'body' => array( 'error' => $code, 'message' => 'Refused <i>because</i> ' . $code ) + $check_body );
	$r = $ajaxu( array( 'step' => 'start', 'confirm' => 1, 'security' => $nonce_u ) );
	$chk( "AJAX start refused ($code): its message, escaped, above the refreshed lists", ! empty( $r['success'] ) && false !== strpos( $r['data']['html'], 'Refused &lt;i&gt;because&lt;/i&gt; ' . $code ) && false !== strpos( $r['data']['html'], 'Will update to v3' ) && ! $V::is_v3() );
}
$answer = array( 'code' => 401, 'body' => array( 'error' => 'unauthorized', 'message' => 'no' ) );
$r = $ajaxu( array( 'step' => 'start', 'confirm' => 1, 'security' => $nonce_u ) );
$chk( 'AJAX start, token rejected: says to reconnect', ! empty( $r['success'] ) && false !== strpos( $r['data']['html'], 'connect it again' ) && ! $V::is_v3() );
$fail = function () { return new WP_Error( 'http_request_failed', 'timed out' ); };
add_filter( 'pre_http_request', $fail, 20 );
$r = $ajax( array( 'step' => 'check', 'security' => $nonce ) );
remove_filter( 'pre_http_request', $fail, 20 );
$chk( 'AJAX check, API unreachable: a plain message and a retry button', ! empty( $r['success'] ) && false !== strpos( $r['data']['html'], 'could not be reached' ) && false !== strpos( $r['data']['html'], 'data-exup-v3-step="check"' ) );
delete_option( 'exup_api_down_until' );
$r = $ajax( array( 'step' => 'deactivate', 'plugin' => 'hello.php', 'security' => $nonce ) );
$chk( 'AJAX deactivate: only a plugin the check listed as having no v3 version', false === $r['success'] );
$r = $ajax( array( 'step' => 'nonsense', 'security' => $nonce ) );
$chk( 'AJAX upgrade: unknown step refused', false === $r['success'] );

// The accepted switch: mirror v3, then a forced update check so the offers appear. Core's own request is answered by the mock.
$active_before = get_option( 'active_plugins' );
$real_transient = get_site_transient( 'update_plugins' );
$answer = function ( $url, $body ) use ( $check_body, $v3_answer ) {
	if ( false !== strpos( $url, '/v1/connect/v3/switch' ) ) { return array( 'code' => 200, 'body' => array( 'success' => true, 'changed' => true ) + array_merge( $check_body, array( 'channel' => 'v3', 'channel_at' => '2026-12-08T10:46:35.269Z', 'can_switch' => false, 'blockers' => array() ) ) ); }
	if ( false !== strpos( $url, 'api.wordpress.org' ) ) { return array( 'code' => 200, 'body' => array( 'plugins' => array(), 'no_update' => array(), 'translations' => array() ) ); }
	return $v3_answer( $url, $body );
};
$rf = new ReflectionProperty( 'External_Updates_Admin', 'has_plugin_check_run' ); $rf->setAccessible( true ); $rf->setValue( $admin, false );
$rf = new ReflectionProperty( 'External_Updates_Admin', 'version_info_cache' ); $rf->setAccessible( true ); $rf->setValue( $admin, array() );
$hits = array();
$r = $ajaxu( array( 'step' => 'start', 'confirm' => 1, 'security' => $nonce_u ) );
$chk( 'AJAX start accepted: the queue comes back and the mirror is v3', ! empty( $r['success'] ) && isset( $r['data']['queue'] ) && is_array( $r['data']['queue'] ) && $V::is_v3(), isset( $r['raw'] ) ? substr( $r['raw'], 0, 200 ) : '' );
$t = get_site_transient( 'update_plugins' );
$chk( 'AJAX start accepted: a fresh update check ran and the v3 offer for the core is in the transient', $to( '/v1/updates' ) && isset( $t->response[ $GD ] ) && '3.0.0-beta.1' === $t->response[ $GD ]->new_version && false !== strpos( $t->response[ $GD ]->package, 'ch=v3' ) );
$chk( 'the switch itself changed no plugin', get_option( 'active_plugins' ) === $active_before && get_plugins()[ $GD ]['Version'] === $gd_v );
if ( false === $real_transient ) { delete_site_transient( 'update_plugins' ); } else { remove_all_filters( 'pre_set_site_transient_update_plugins' ); set_site_transient( 'update_plugins', $real_transient ); }
remove_filter( 'wp_doing_ajax', '__return_true' ); remove_filter( 'wp_die_ajax_handler', $die ); remove_filter( 'wp_die_handler', $die );

// Put everything back.
remove_filter( 'pre_http_request', $spy, 10 );
foreach ( array( 'state' => $V::OPTION_STATE, 'items' => $V::OPTION_ITEMS ) as $k => $opt ) { if ( null === $before[ $k ] ) { delete_site_option( $opt ); } else { update_site_option( $opt, $before[ $k ] ); } }
remove_filter( 'pre_option_exup_api_down_until', '__return_zero' );
if ( false === $before['down'] ) { delete_option( 'exup_api_down_until' ); } else { update_option( 'exup_api_down_until', $before['down'], false ); }
wp_set_current_user( 0 );

WP_CLI::line( "\n$p passed, $f failed" );
