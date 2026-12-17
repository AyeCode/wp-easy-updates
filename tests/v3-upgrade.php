<?php
// wp eval-file: checks for the v3 upgrade screen and the stable site's cores (plan/V3-LAUNCH.md, WP Easy Updates 2.0.x):
// WordPress.org's 3.x offers for the cores dropped on a stable site, the API's 2.x offer against WordPress.org's,
// the upgrade screen (page, queue order, one plugin per request, carry on after a failure, retry, active plugins kept
// active) and the refusals of its AJAX steps. All HTTP is answered by a pre_http_request mock; nothing leaves the
// machine. Needs GeoDirectory, UsersWP, GetPaid (invoicing) and BlockStrap installed (the free cores), and at least
// one AyeCode add-on with an "Update ID". It creates three small fake plugins in the plugins folder and removes them.
$p = 0; $f = 0; $chk = function ( $n, $ok, $i = '' ) use ( &$p, &$f ) { WP_CLI::line( ( $ok ? 'ok   ' : 'FAIL ' ) . $n . ( $i ? "  $i" : '' ) ); $ok ? $p++ : $f++; };
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/misc.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-ajax-upgrader-skin.php';

global $wp_filter;
$admin = null;
foreach ( $wp_filter['upgrader_package_options']->callbacks as $prio => $cbs ) { foreach ( $cbs as $cb ) { if ( is_array( $cb['function'] ) && $cb['function'][0] instanceof External_Updates_Admin ) { $admin = $cb['function'][0]; } } }
$V = 'External_Updates_V3'; $U = 'External_Updates_V3_Upgrade';
$chk( 'found the WPEU admin instance and the classes', $admin && class_exists( $V ) && class_exists( $U ) );

$GD = 'geodirectory/geodirectory.php'; $UWP = 'userswp/userswp.php'; $INV = 'invoicing/wpinv.php';
$all = get_plugins();
foreach ( $all as $pf => $pd ) { if ( 0 === strpos( $pf, 'invoicing/' ) ) { $INV = $pf; } }
$BS = ''; foreach ( $all as $pf => $pd ) { if ( 0 === strpos( $pf, 'blockstrap-page-builder-blocks/' ) ) { $BS = $pf; } }
$chk( 'the four cores are installed below version 3', isset( $all[ $GD ], $all[ $UWP ], $all[ $INV ], $all[ $BS ] ) && (int) $all[ $GD ]['Version'] < 3 && (int) $all[ $UWP ]['Version'] < 3 );
$gd_v = $all[ $GD ]['Version']; $uwp_v = $all[ $UWP ]['Version'];
$addons = array();
foreach ( $all as $pf => $pk ) { if ( ! empty( $pk['Update URL'] ) && External_Updates_API::is_ours( $pk['Update URL'] ) && absint( $pk['Update ID'] ) ) { $addons[] = $pf; } }
$A1 = isset( $addons[0] ) ? $addons[0] : '';
$chk( 'found an AyeCode add-on with an Update ID', '' !== $A1 );

// State put back at the end.
$before = array( 'state' => get_site_option( $V::OPTION_STATE, null ), 'items' => get_site_option( $V::OPTION_ITEMS, null ), 'run' => get_site_option( $U::OPTION_RUN, null ), 'down' => get_option( 'exup_api_down_until' ), 'active' => get_option( 'active_plugins' ), 'transient' => get_site_transient( 'update_plugins' ) );
add_filter( 'wp_easy_updates_api_base', function () { return 'https://api.ayecode.io'; } );
$token = str_repeat( 'T', 43 );
add_filter( 'pre_option_ayecode_connect_site_token', function () use ( $token ) { return $token; } );
add_filter( 'pre_option_exup_site_token', '__return_empty_string' );
add_filter( 'pre_option_exup_api_down_until', '__return_zero' );
add_filter( 'pre_option_exup_keys', '__return_empty_array' );
foreach ( array( 'wp_version_check', 'wp_update_plugins', 'wp_update_themes' ) as $core_cb ) { remove_action( 'upgrader_process_complete', $core_cb, 10 ); }
$admin_id = (int) current( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) ) );
wp_set_current_user( $admin_id );

$state = function ( $channel, $eligible = true ) use ( $V ) { update_site_option( $V::OPTION_STATE, array( 'eligible' => $eligible, 'channel' => $channel, 'channel_at' => 'v3' === $channel ? '2026-12-08T10:46:35.269Z' : '', 'time' => time() ) ); };
$items = function ( $plugins ) use ( $V ) { update_site_option( $V::OPTION_ITEMS, array( 'time' => time(), 'plugins' => $plugins ) ); };

// HTTP mock: records every request, answers per path (a callable gets the url, the body and the request args).
$hits = array(); $answer = array( 'code' => 200, 'body' => array() );
$spy = function ( $pre, $args, $url ) use ( &$hits, &$answer ) {
	$body = is_string( $args['body'] ) ? json_decode( $args['body'], true ) : $args['body'];
	$hits[] = array( 'url' => $url, 'args' => $args, 'body' => $body );
	$a = is_callable( $answer ) ? call_user_func( $answer, $url, $body, $args ) : $answer;
	if ( isset( $a['file'] ) ) { // a download: the bytes go into the file the caller asked for
		file_put_contents( $args['filename'], file_get_contents( $a['file'] ) );
		return array( 'response' => array( 'code' => 200, 'message' => 'OK' ), 'body' => '', 'headers' => array(), 'cookies' => array(), 'filename' => $args['filename'] );
	}
	return array( 'response' => array( 'code' => $a['code'], 'message' => '' ), 'body' => wp_json_encode( $a['body'] ), 'headers' => array(), 'cookies' => array() );
};
add_filter( 'pre_http_request', $spy, 10, 3 );
$ayecode = function () use ( &$hits ) { return array_filter( $hits, function ( $h ) { return false !== strpos( $h['url'], 'api.ayecode.io' ); } ); };
$to = function ( $part ) use ( &$hits ) { return array_values( array_filter( $hits, function ( $h ) use ( $part ) { return false !== strpos( $h['url'], $part ); } ) ); };

$reset = function () use ( $admin ) { foreach ( array( 'has_plugin_check_run' => true, 'version_info_cache' => array(), 'core_info' => null ) as $prop => $val ) { $r = new ReflectionProperty( 'External_Updates_Admin', $prop ); $r->setAccessible( true ); $r->setValue( $admin, $val ); } };
$wporg = function ( $slug, $file, $v ) { return (object) array( 'id' => 'w.org/plugins/' . $slug, 'slug' => $slug, 'plugin' => $file, 'new_version' => $v, 'url' => 'https://wordpress.org/plugins/' . $slug . '/', 'package' => 'https://downloads.wordpress.org/plugin/' . $slug . '.' . $v . '.zip' ); };
// A fresh update check through the real filter, with the given WordPress.org offers (plugin file => version).
$run = function ( $offers ) use ( $admin, $reset, $wporg, &$hits, $GD, $UWP, $INV, $BS ) {
	$hits = array(); $reset();
	$slugs = array( $GD => 'geodirectory', $UWP => 'userswp', $INV => 'invoicing', $BS => 'blockstrap-page-builder-blocks', 'hello.php' => 'hello-dolly' );
	$t = new stdClass(); $t->last_checked = 1; $t->checked = array(); $t->response = array(); $t->no_update = array( 'akismet/akismet.php' => $wporg( 'akismet', 'akismet/akismet.php', '5.3.3' ) );
	foreach ( $offers as $file => $v ) { $t->response[ $file ] = $wporg( $slugs[ $file ], $file, $v ); }
	return apply_filters( 'pre_set_site_transient_update_plugins', $t );
};
$link = function ( $id, $v ) { return 'https://api.ayecode.io/dl/' . $id . '/' . $v . '?exp=9999999999&sid=7&k=&b=0&sig=abc'; };
$entry = function ( $slug, $v, $package ) { return array( 'new_version' => $v, 'stable_version' => '', 'name' => 'Name of ' . $slug, 'slug' => $slug, 'url' => '', 'package' => $package, 'download_link' => $package, 'sections' => serialize( array( 'description' => 'D' ) ), 'banners' => serialize( array( 'high' => '', 'low' => '' ) ), 'icons' => serialize( array( '1x' => 'https://example.com/i.png' ) ), 'tested' => '7.1.2', 'license' => 'free' ); };
// What the API answers to an update request for the cores: file => version ('' for an empty entry).
$api = function ( $cores ) use ( &$answer, $entry, $link, $GD, $UWP, $INV, $BS ) {
	$ids = array( $GD => 9000002, $UWP => 9000003, $INV => 9000004, $BS => 9000005 );
	$packages = array();
	foreach ( $cores as $file => $v ) { $packages[ $file ] = $entry( $file, $v, '' === $v ? '' : $link( $ids[ $file ], $v ) ); }
	$answer = array( 'code' => 200, 'body' => array( 'packages' => $packages, 'site' => array( 'id' => 7, 'v3' => array( 'eligible' => false, 'channel' => 'stable', 'channel_at' => null ) ) ) );
};

/* ---- 0. The API core request is off by default (no 2.x core builds there yet) ---- */
$state( 'stable' ); $items( array() );
$api( array( $GD => '2.9.9' ) );
$t = $run( array( $GD => '2.9.0' ) );
$core_asked = array_filter( $ayecode(), function ( $h ) { return false !== strpos( wp_json_encode( $h['body'] ), '9000002' ); } );
$chk( 'stable, default: no core request to the API, WordPress.org offer kept', ! $core_asked && '2.9.0' === $t->response[ $GD ]->new_version, count( $core_asked ) . ' requests' );
add_filter( 'wp_easy_updates_api_core_fixes', '__return_true' ); // the rest of the core offer tests run with it on

/* ---- 1. Stable site: WordPress.org's 3.x offers for the cores stay, but are never auto-updated ---- */
$state( 'stable' ); $items( array() );
$api( array() );
$t = $run( array( $GD => '3.0.0', $UWP => '2.9.1', $INV => '3.1.0', 'hello.php' => '3.4.0' ) );
$chk( 'stable: a 3.x offer for a core stays (it is only kept from auto-updates)', isset( $t->response[ $GD ], $t->response[ $INV ] ) && '3.0.0' === $t->response[ $GD ]->new_version );
$chk( 'stable: a 2.x offer for a core stays', isset( $t->response[ $UWP ] ) && '2.9.1' === $t->response[ $UWP ]->new_version );
$chk( 'stable: a 3.x offer for a plugin that is not a core is untouched, so are no_update entries', isset( $t->response['hello.php'] ) && '3.4.0' === $t->response['hello.php']->new_version && isset( $t->no_update['akismet/akismet.php'] ) );
$au = function ( $file, $new, $default = true ) { return apply_filters( 'auto_update_plugin', $default, (object) array( 'plugin' => $file, 'new_version' => $new, 'package' => 'https://downloads.wordpress.org/plugin/x.zip', 'id' => 'w.org/plugins/x' ) ); };
$chk( 'stable: a 3.x core offer is never auto-updated, a pre-release of 3 neither', false === $au( $GD, '3.0.0' ) && false === $au( $INV, '3.1.0' ) && false === $au( $GD, '3.0.0-beta.2' ) );
$chk( 'stable: refused even when something forces auto-updates on', ( function () use ( $au, $GD ) { add_filter( 'auto_update_plugin', '__return_true', 99 ); $r = $au( $GD, '3.0.0' ); remove_filter( 'auto_update_plugin', '__return_true', 99 ); return false === $r; } )() );
$chk( 'stable: a 2.x core offer and a 3.x offer for any other plugin follow the site setting', true === $au( $GD, '2.99.0' ) && null === $au( $GD, '2.99.0', null ) && true === $au( 'hello.php', '3.4.0' ) && true === $au( $A1, '99.0' ) );
add_filter( 'pre_option_ayecode_connect_site_token', '__return_empty_string', 20 );
$chk( 'no Connect token: a 3.x core offer is still never auto-updated', false === $au( $GD, '3.0.0' ) );
ob_start(); $V::update_message( array( 'Version' => $gd_v ), (object) array( 'new_version' => '3.0.0' ) ); $m = ob_get_clean();
$chk( 'no Connect token: the warning shows, without the upgrade screen link', false !== strpos( $m, 'major update' ) && false === strpos( $m, 'ayecode-v3-upgrade' ) );
remove_filter( 'pre_option_ayecode_connect_site_token', '__return_empty_string', 20 );
wp_set_current_user( $admin_id );
ob_start(); $V::update_message( array( 'Version' => $gd_v ), (object) array( 'new_version' => '3.0.0' ) ); $m = ob_get_clean();
$chk( 'connected: the warning links to the upgrade screen', false !== strpos( $m, 'major update' ) && false !== strpos( $m, 'page=ayecode-v3-upgrade' ) );
ob_start(); $V::update_message( array( 'Version' => $gd_v ), (object) array( 'new_version' => '2.99.0' ) ); $V::update_message( array( 'Version' => '3.0.0' ), (object) array( 'new_version' => '3.1.0' ) ); $m = ob_get_clean();
$chk( 'no warning inside 2.x or inside 3.x', '' === $m );
add_filter( 'wp_easy_updates_v3_update_message', '__return_false' );
ob_start(); $V::update_message( array( 'Version' => $gd_v ), (object) array( 'new_version' => '3.0.0' ) ); $m = ob_get_clean();
remove_filter( 'wp_easy_updates_v3_update_message', '__return_false' );
$chk( 'the warning can be turned off (for the cores\' own helper)', '' === $m );
remove_all_actions( 'in_plugin_update_message-' . $GD );
$V::register_update_messages();
$chk( 'stable: the warning is hooked under each core', has_action( 'in_plugin_update_message-' . $GD ) && has_action( 'in_plugin_update_message-' . $BS ) );
$state( 'v3' );
remove_all_actions( 'in_plugin_update_message-' . $GD );
$V::register_update_messages();
$chk( 'v3 site: no stable warning is hooked', ! has_action( 'in_plugin_update_message-' . $GD ) && array() === $V::stable_cores() );
$state( 'stable' );
$ids = wp_list_pluck( $V::stable_cores(), 'item_id' ); ksort( $ids );
$want = array( $GD => 9000002, $UWP => 9000003, $INV => 9000004, $BS => 9000005 ); ksort( $want );
$chk( 'stable: stable_cores() lists the four cores with their API item ids', $want === $ids, wp_json_encode( $ids ) );
$cores_filter = function () { return array( 'geodirectory' ); };
add_filter( 'wp_easy_updates_v3_cores', $cores_filter );
$chk( 'stable: the core list filter is honoured', array( $GD ) === array_keys( $V::stable_cores() ) );
remove_filter( 'wp_easy_updates_v3_cores', $cores_filter );

/* ---- 2. Stable site: the API's 2.x offer against WordPress.org's ---- */
$api( array( $GD => '2.99.5', $UWP => '2.9.1', $INV => '', $BS => '3.0.0-beta.1' ) );
$t = $run( array( $GD => '2.99.0', $UWP => '2.9.1', $INV => '2.99.0', $BS => '3.0.0' ) );
$core_reqs = function () use ( $to, $GD ) { return array_values( array_filter( $to( '/v1/updates' ), function ( $h ) use ( $GD ) { return in_array( $GD, array_column( $h['body']['packages'], 'slug' ), true ); } ) ); };
$reqs = $core_reqs(); $sent = array(); foreach ( $reqs ? $reqs[0]['body']['packages'] : array() as $pk ) { $sent[ $pk['slug'] ] = $pk; }
$chk( 'the cores are asked about in one request, with their free item ids and installed versions', 1 === count( $reqs ) && 9000002 === (int) $sent[ $GD ]['item_id'] && $gd_v === $sent[ $GD ]['version'] && 9000003 === (int) $sent[ $UWP ]['item_id'] && 9000004 === (int) $sent[ $INV ]['item_id'] && 9000005 === (int) $sent[ $BS ]['item_id'] );
$chk( 'the cores request does not replace the versions the site has on record', ! isset( $reqs[0]['body']['versions'] ) && 'Bearer ' . $token === $reqs[0]['args']['headers']['Authorization'] );
$o = isset( $t->response[ $GD ] ) ? $t->response[ $GD ] : null;
$chk( 'API 2.99.5 is newer than the kept WordPress.org 2.99.0: the API offer is used', $o && '2.99.5' === $o->new_version && $link( 9000002, '2.99.5' ) === $o->package && $GD === $o->plugin && 'geodirectory' === $o->slug && ! isset( $o->sections ) && is_array( $o->icons ) );
$chk( 'the WordPress.org no_update entry of that core is gone', ! isset( $t->no_update[ $GD ] ) );
$chk( 'API version equal to the WordPress.org one: WordPress.org stays', isset( $t->response[ $UWP ] ) && 'w.org/plugins/userswp' === $t->response[ $UWP ]->id );
$chk( 'an API entry with no version or package changes nothing', isset( $t->response[ $INV ] ) && 'w.org/plugins/invoicing' === $t->response[ $INV ]->id && '2.99.0' === $t->response[ $INV ]->new_version );
$chk( 'a 3.x API answer is never used on a stable site: the WordPress.org 3.x offer stays as it was', isset( $t->response[ $BS ] ) && '3.0.0' === $t->response[ $BS ]->new_version && 'w.org/plugins/blockstrap-page-builder-blocks' === $t->response[ $BS ]->id );
$api( array( $GD => '2.5.0', $UWP => '2.9.0' ) );
$t = $run( array( $GD => '2.99.0', $UWP => '2.9.1' ) );
$chk( 'API older than WordPress.org: WordPress.org stays', 'w.org/plugins/geodirectory' === $t->response[ $GD ]->id && 'w.org/plugins/userswp' === $t->response[ $UWP ]->id );
$api( array( $GD => '2.99.0' ) );
$t = $run( array( $GD => '3.0.0' ) );
$chk( 'WordPress.org moved to 3.x: a newer API 2.x fix is offered in place of the 3.x offer', isset( $t->response[ $GD ] ) && '2.99.0' === $t->response[ $GD ]->new_version && false !== strpos( $t->response[ $GD ]->package, 'api.ayecode.io' ) );
$api( array( $GD => $gd_v ) );
$t = $run( array() );
$chk( 'API version equal to the installed one: no offer', ! isset( $t->response[ $GD ] ) );
$api( array( $GD => '2.99.0' ) );
$t = $run( array() );
$chk( 'no WordPress.org offer at all: the API one is offered', isset( $t->response[ $GD ] ) && '2.99.0' === $t->response[ $GD ]->new_version );
$answer = array( 'code' => 200, 'body' => array() );
$t = $run( array( $GD => '2.99.0', $UWP => '3.0.0' ) );
$chk( 'an empty API answer changes nothing: both WordPress.org offers kept', 'w.org/plugins/geodirectory' === $t->response[ $GD ]->id && 'w.org/plugins/userswp' === $t->response[ $UWP ]->id, implode( ', ', array_keys( $t->response ) ) );
$answer = array( 'code' => 200, 'body' => array( 'packages' => array(), 'site' => array( 'id' => 7 ) ) );
$t = $run( array( $GD => '2.99.0' ) );
$chk( 'an answer with no packages changes nothing', 'w.org/plugins/geodirectory' === $t->response[ $GD ]->id );
$answer = array( 'code' => 500, 'body' => array() );
$t = $run( array( $GD => '2.99.0', $UWP => '3.0.0' ) );
$chk( 'API down: both WordPress.org offers kept, and no error', 'w.org/plugins/geodirectory' === $t->response[ $GD ]->id && 'w.org/plugins/userswp' === $t->response[ $UWP ]->id );
delete_option( 'exup_api_down_until' );
$api( array( $GD => '2.99.5' ) );
$bad = $entry( $GD, '2.99.5', 'https://evil.example/geodirectory.zip' );
$answer = array( 'code' => 200, 'body' => array( 'packages' => array( $GD => $bad ), 'site' => array( 'id' => 7 ) ) );
$t = $run( array( $GD => '2.99.0' ) );
$chk( 'an API entry whose package is not on the API host is not used', 'w.org/plugins/geodirectory' === $t->response[ $GD ]->id );
$api( array( $GD => '2.99.5' ) );
$o = $run( array() ); $hits = array();
$t = $run( array( $GD => '2.99.0' ) ); $t2 = $admin->check_for_updates( $t, 'plugin' );
$chk( 'asked once per request: a second pass of the filter reuses the answer', 1 === count( $core_reqs() ) && isset( $t2->response[ $GD ] ) && '2.99.5' === $t2->response[ $GD ]->new_version, count( $core_reqs() ) . ' requests' );
// A site that turns out to be on v3 (the answer says so) is not given the stable offers.
$answer = array( 'code' => 200, 'body' => array( 'packages' => array( $GD => $entry( $GD, '2.99.5', $link( 9000002, '2.99.5' ) ) ), 'site' => array( 'id' => 7, 'v3' => array( 'eligible' => true, 'channel' => 'v3', 'channel_at' => '2026-12-08T10:46:35.269Z' ) ) ) );
$t = $run( array( $GD => '2.99.0' ) );
$chk( 'a site the API says is on v3 gets none of the stable core offers', ! isset( $t->response[ $GD ] ) || 'w.org/plugins/geodirectory' === $t->response[ $GD ]->id );
$state( 'stable' );

// The download of such an offer: a fresh link, like any API package.
$fresh = $link( 9000002, '2.99.5' ) . '&fresh=1';
$answer = array( 'code' => 200, 'body' => array( 'package' => $fresh ) ); $hits = array();
$o = apply_filters( 'upgrader_package_options', array( 'package' => $link( 9000002, '2.99.5' ), 'hook_extra' => array( 'plugin' => $GD ) ) );
$h = $hits ? $hits[0] : array();
$chk( 'stable core 2.x offer from the API: a fresh link from /v1/download-link for its item id', $fresh === $o['package'] && $h && 'https://api.ayecode.io/v1/download-link' === $h['url'] && 9000002 === $h['body']['item_id'] );
$hits = array();
$o = apply_filters( 'upgrader_package_options', array( 'package' => 'https://downloads.wordpress.org/plugin/geodirectory.2.99.0.zip', 'hook_extra' => array( 'plugin' => $GD ) ) );
$chk( 'stable core WordPress.org package: left alone, no API call', 'https://downloads.wordpress.org/plugin/geodirectory.2.99.0.zip' === $o['package'] && ! $hits );

/* ---- 3. The upgrade screen: page, access and menu ---- */
$chk( 'the page slug is ayecode-v3-upgrade, the address is the admin page', 'ayecode-v3-upgrade' === $V::UPGRADE_PAGE && admin_url( 'admin.php?page=ayecode-v3-upgrade' ) === $V::upgrade_url() );
global $submenu; $submenu = isset( $submenu ) ? $submenu : array();
$U::register_menu();
$reg = false; foreach ( isset( $submenu['options.php'] ) ? $submenu['options.php'] : array() as $row ) { if ( 'ayecode-v3-upgrade' === $row[2] ) { $reg = $row; } }
$chk( 'the page is registered under the hidden options.php parent with the update_plugins capability and no menu title', $reg && 'update_plugins' === $reg[1] && '' === $reg[0] );
$chk( 'the card links to the page, not to a switch', false !== strpos( $V::view_check( array( 'can_switch' => true, 'ready' => array(), 'missing' => array(), 'unchanged' => array(), 'requirements' => array() ) ), $V::upgrade_url() ) );

$check_ok = array(
	'eligible' => true, 'channel' => 'stable', 'channel_at' => null, 'can_switch' => true, 'blockers' => array(),
	'ready' => array(
		array( 'plugin' => $A1, 'slug' => dirname( $A1 ), 'item_id' => 11, 'name' => 'An <b>add-on</b>', 'installed' => $all[ $A1 ]['Version'], 'active' => true, 'free' => false, 'v3_version' => '3.0.0-beta.1' ),
		array( 'plugin' => $GD, 'slug' => 'geodirectory', 'item_id' => 9000002, 'name' => 'GeoDirectory', 'installed' => $gd_v, 'active' => true, 'free' => true, 'v3_version' => '3.0.0-beta.1' ),
		array( 'plugin' => $UWP, 'slug' => 'userswp', 'item_id' => 9000003, 'name' => 'UsersWP', 'installed' => $uwp_v, 'active' => false, 'free' => true, 'v3_version' => '3.0.0-beta.1' ),
	),
	'missing' => array(), 'unchanged' => array( array( 'plugin' => 'wp-easy-updates/external-updates.php', 'slug' => 'wp-easy-updates', 'item_id' => 9000001, 'name' => 'WP Easy Updates', 'installed' => '2.0.1', 'active' => true, 'free' => true ) ),
	'requirements' => array( array( 'id' => 'php', 'name' => 'PHP', 'required' => '7.4', 'current' => PHP_VERSION, 'pass' => true ), array( 'id' => 'wp', 'name' => 'WordPress', 'required' => '6.5', 'current' => '7.1', 'pass' => true ) ),
);
$page = function () use ( $U ) { ob_start(); $U::render_page(); return ob_get_clean(); };
$answer = array( 'code' => 200, 'body' => $check_ok ); $hits = array();
$html = $page();
$chk( 'page: one check request, then the lists, the backup tick and one button', 1 === count( $to( '/v1/connect/v3/check' ) ) && false !== strpos( $html, 'Will update to v3' ) && false !== strpos( $html, 'WP Easy Updates' ) && false !== strpos( $html, 'Requirements' ) && 1 === substr_count( $html, 'form-check-input exup-v3-backup"' ) && 1 === substr_count( $html, 'exup-v3-go' ) );
$chk( 'page: the button is disabled until the box is ticked (the script enables it), and the box says why', (bool) preg_match( '/class="btn btn-danger exup-v3-go" data-can="1" disabled>Upgrade to version 3</', $html ) && false !== strpos( $html, 'I have a backup of this site' ) && false !== strpos( $html, 'cannot be undone' ) );
$chk( 'page: Bootstrap wrapper, nonce and ajax address, API text escaped', false !== strpos( $html, 'class="bsui"' ) && false !== strpos( $html, 'data-nonce="' . wp_create_nonce( 'exup-v3-upgrade' ) . '"' ) && false !== strpos( $html, 'admin-ajax.php' ) && false === strpos( $html, '<b>add-on' ) && false !== strpos( $html, 'An add-on' ) );
$chk( 'page: no inline styles and no hard-coded colours', ! preg_match( '/style=|#[0-9a-f]{3,6}\b|bg-white|bg-light|text-dark/i', $html ) );
$chk( 'page: the script is queued', wp_script_is( 'exup-v3-upgrade', 'enqueued' ) );
$blocked = array_merge( $check_ok, array( 'can_switch' => false, 'blockers' => array( array( 'code' => 'v3_active_missing', 'message' => 'Deactivate this plugin first: Custom Post Types.' ) ), 'missing' => array( array( 'plugin' => $A1, 'slug' => 'x', 'item_id' => 11, 'name' => 'Custom Post Types', 'installed' => '2.3', 'active' => true, 'free' => false ) ) ) );
$answer = array( 'code' => 200, 'body' => $blocked );
$html = $page();
$chk( 'page, blocked by an active plugin: the API words, a Deactivate button, no backup tick, the button stays disabled', false !== strpos( $html, 'Deactivate this plugin first: Custom Post Types.' ) && false !== strpos( $html, 'data-exup-v3-step="deactivate"' ) && false === strpos( $html, 'form-check-input exup-v3-backup"' ) && (bool) preg_match( '/exup-v3-go" data-can="0" disabled/', $html ) );
$failed_req = array_merge( $check_ok, array( 'can_switch' => false, 'requirements' => array( array( 'id' => 'php', 'name' => 'PHP', 'required' => '9.9', 'current' => PHP_VERSION, 'pass' => false ) ) ) );
$answer = array( 'code' => 200, 'body' => $failed_req );
$html = $page();
$chk( 'page, requirement failed: Fail shown and the button cannot be used', false !== strpos( $html, '>Fail<' ) && (bool) preg_match( '/exup-v3-go" data-can="0" disabled/', $html ) );
$answer = array( 'code' => 200, 'body' => array_merge( $check_ok, array( 'can_switch' => true ), array( 'requirements' => $failed_req['requirements'] ) ) );
$html = $page();
$chk( 'page: can_switch from the API never overrides a failed requirement', (bool) preg_match( '/exup-v3-go" data-can="0" disabled/', $html ) );
$answer = array( 'code' => 500, 'body' => array() );
$html = $page(); delete_option( 'exup_api_down_until' );
$chk( 'page, API unreachable: a plain message and a link to try again, no button to upgrade', false !== strpos( $html, 'could not be reached' ) && false === strpos( $html, 'exup-v3-go' ) && false !== strpos( $html, 'href="' . $V::upgrade_url() . '">Check again' ) && false === strpos( $html, 'data-exup-v3-step' ) );
add_filter( 'pre_option_ayecode_connect_site_token', '__return_empty_string', 20 );
$hits = array(); $html = $page();
remove_filter( 'pre_option_ayecode_connect_site_token', '__return_empty_string', 20 );
$chk( 'page, not connected: says so, asks nothing', false !== strpos( $html, 'not connected to AyeCode Connect' ) && ! $hits );
$die = function () { return function ( $m ) { throw new Exception( 'wp_die' ); }; };
add_filter( 'wp_die_handler', $die ); add_filter( 'wp_die_ajax_handler', $die ); add_filter( 'wp_doing_ajax', '__return_true' );
wp_set_current_user( 0 ); $hits = array();
$out = ''; ob_start(); try { $U::render_page(); } catch ( Exception $e ) { $out = 'died'; } ob_end_clean();
$chk( 'page: a user who cannot update plugins gets nothing and no request is made', 'died' === $out && ! $hits );
wp_set_current_user( $admin_id );

/* ---- 4. The upgrade screen: queue, one plugin per request, carry on, retry ---- */
// Three fake plugins: a core (a folder the core list is told about), an add-on that fails to download and an add-on that works.
$dir = WP_PLUGIN_DIR; $tmp = get_temp_dir() . 'exup-upgrade-test-' . wp_generate_password( 6, false ) . '/'; wp_mkdir_p( $tmp );
$fake = array(
	'exup-test-core'   => array( 'id' => 99000001, 'name' => 'Exup Test Core' ),
	'exup-test-bad'    => array( 'id' => 99000002, 'name' => 'Exup Test Bad Addon' ),
	'exup-test-addon'  => array( 'id' => 99000003, 'name' => 'Exup Test Addon' ),
);
$header = function ( $slug, $name, $id, $version ) { return "<?php\n/**\n * Plugin Name: $name\n * Version: $version\n * Update URL: https://wpgeodirectory.com/\n * Update ID: $id\n */\n"; };
$zips = array();
foreach ( $fake as $slug => $d ) {
	wp_mkdir_p( "$dir/$slug" ); file_put_contents( "$dir/$slug/$slug.php", $header( $slug, $d['name'], $d['id'], '2.0.0' ) );
	$zip = new ZipArchive(); $zips[ $slug ] = $tmp . $slug . '.zip'; $zip->open( $zips[ $slug ], ZipArchive::CREATE );
	$zip->addFromString( "$slug/$slug.php", $header( $slug, $d['name'], $d['id'], '3.0.0' ) ); $zip->close();
}
wp_clean_plugins_cache( true );
$cores_filter = function ( $c ) { $c[] = 'exup-test-core'; return $c; };
add_filter( 'wp_easy_updates_v3_cores', $cores_filter );
$FC = 'exup-test-core/exup-test-core.php'; $FB = 'exup-test-bad/exup-test-bad.php'; $FA = 'exup-test-addon/exup-test-addon.php';
update_option( 'active_plugins', array_values( array_unique( array_merge( (array) get_option( 'active_plugins' ), array( $FC, $FA ) ) ) ) ); // the bad add-on stays inactive

// Pending order: cores first (in the core list's order), then the add-ons in the order the check gave them.
$row = function ( $file, $slug, $id, $name ) { return array( 'plugin' => $file, 'slug' => $slug, 'item_id' => $id, 'name' => $name, 'installed' => '2.0.0', 'active' => true, 'free' => false, 'v3_version' => '3.0.0' ); };
$ready = array( $row( $FB, 'exup-test-bad', 99000002, 'Exup Test Bad Addon' ), $row( $FA, 'exup-test-addon', 99000003, 'Exup Test Addon' ), $row( $FC, 'exup-test-core', 99000001, 'Exup Test Core' ) );
$body_ready = array( 'eligible' => true, 'channel' => 'stable', 'channel_at' => null, 'can_switch' => true, 'blockers' => array(), 'ready' => $ready, 'missing' => array(), 'unchanged' => array(), 'requirements' => $check_ok['requirements'] );
$V::store_result( $body_ready ); $state( 'v3' );
$order = array_keys( $V::pending_upgrades() );
$chk( 'queue order: the core first, then the add-ons as the check gave them', array( $FC, $FB, $FA ) === $order, implode( ', ', $order ) );
$items( array( $GD => array( 'plugin' => $GD, 'item_id' => 9000002, 'name' => 'GeoDirectory', 'installed' => $gd_v, 'v3_version' => '3.0.0', 'active' => true, 'group' => 'ready' ), $UWP => array( 'plugin' => $UWP, 'item_id' => 9000003, 'name' => 'UsersWP', 'installed' => '3.0.0', 'v3_version' => '3.0.0', 'active' => true, 'group' => 'ready' ), $A1 => array( 'plugin' => $A1, 'item_id' => 11, 'name' => 'Add', 'installed' => $all[ $A1 ]['Version'], 'v3_version' => '3.0.0', 'active' => true, 'group' => 'ready' ), $FA => array( 'plugin' => $FA, 'item_id' => 99000003, 'name' => 'Exup Test Addon', 'installed' => '2.0.0', 'v3_version' => '3.0.0', 'active' => true, 'group' => 'ready' ), $FC => array( 'plugin' => $FC, 'item_id' => 99000001, 'name' => 'Exup Test Core', 'installed' => '2.0.0', 'v3_version' => '3.0.0', 'active' => true, 'group' => 'ready' ), 'hello.php' => array( 'plugin' => 'hello.php', 'item_id' => 5, 'name' => 'Missing', 'installed' => '1.0', 'v3_version' => '', 'active' => false, 'group' => 'missing' ) ) );
$order = array_keys( $V::pending_upgrades() );
$chk( 'queue order: the real cores keep the core list order, then the add-ons; a plugin with no v3 build is left out', array( $GD, $UWP, $FC, $A1, $FA ) === $order, implode( ', ', $order ) );

// The bookkeeping, without any update: a failure is recorded and the run carries on.
$run_data = $U::new_run( array( $FC => array( 'name' => 'C', 'installed' => '2', 'v3_version' => '3' ), $FB => array( 'name' => 'B', 'installed' => '2', 'v3_version' => '3' ), $FA => array( 'name' => 'A', 'installed' => '2', 'v3_version' => '3' ) ) );
$chk( 'run: starts with everything pending, in order', array( $FC, $FB, $FA ) === array_column( $U::queue_list( $run_data ), 'plugin' ) );
$run_data = $U::record( $run_data, $FC, true );
$run_data = $U::record( $run_data, $FB, false, 'Download failed' );
$sum = $U::summary( $run_data );
$chk( 'run: a failure is recorded with its error and the others are still pending', array( 'C' ) === $sum['updated'] && array( 'B' => 'Download failed' ) === $sum['failed'] && array( 'A' ) === $sum['pending'] );
$run_data = $U::record( $run_data, $FA, true ); $sum = $U::summary( $run_data );
$chk( 'run: after the rest, two updated, one failed, nothing pending', array( 'C', 'A' ) === $sum['updated'] && 1 === count( $sum['failed'] ) && ! $sum['pending'] );
$chk( 'run: a name the run does not know is ignored', $U::record( $run_data, 'nope/nope.php', true ) === $run_data );

// The real thing. The mock plays the API: a switch that moves the site to v3, an update answer with a v3 build of each fake
// plugin, a download link per item and the zips (the bad add-on's download is refused).
delete_site_option( $V::OPTION_STATE ); delete_site_option( $V::OPTION_ITEMS ); delete_site_option( $U::OPTION_RUN );
$bad_ok = false;
$answer = function ( $url, $body, $args ) use ( $body_ready, $entry, $link, $fake, $zips, &$bad_ok, $FC, $FB, $FA ) {
	if ( false !== strpos( $url, '/v1/connect/v3/switch' ) ) { return array( 'code' => 200, 'body' => array( 'success' => true, 'changed' => true ) + array_merge( $body_ready, array( 'channel' => 'v3', 'channel_at' => '2026-12-08T10:46:35.269Z', 'can_switch' => false ) ) ); }
	if ( false !== strpos( $url, 'api.wordpress.org' ) ) { return array( 'code' => 200, 'body' => array( 'plugins' => array(), 'no_update' => array(), 'translations' => array() ) ); }
	if ( false !== strpos( $url, '/v1/updates' ) ) {
		$pk = array();
		foreach ( array( $FC => 'exup-test-core', $FB => 'exup-test-bad', $FA => 'exup-test-addon' ) as $file => $slug ) { $pk[ $file ] = $entry( $file, '3.0.0', $link( $fake[ $slug ]['id'], '3.0.0' ) ); $pk[ $file ]['channel'] = 'v3'; $pk[ $file ]['v3_build'] = 'v3'; }
		return array( 'code' => 200, 'body' => array( 'packages' => $pk, 'site' => array( 'id' => 7, 'v3' => array( 'eligible' => true, 'channel' => 'v3', 'channel_at' => '2026-12-08T10:46:35.269Z' ) ) ) );
	}
	if ( false !== strpos( $url, '/v1/download-link' ) ) { return array( 'code' => 200, 'body' => array( 'package' => $link( $body['item_id'], '3.0.0' ) . '&fresh=1' ) ); }
	if ( false !== strpos( $url, 'api.ayecode.io/dl/' ) ) {
		foreach ( $fake as $slug => $d ) { if ( false !== strpos( $url, '/dl/' . $d['id'] . '/' ) ) { return 'exup-test-bad' === $slug && ! $bad_ok ? array( 'code' => 403, 'body' => array( 'error' => 'expired' ) ) : array( 'file' => $zips[ $slug ] ); } }
	}
	return array( 'code' => 404, 'body' => array() );
};
$ajaxu = function ( $post ) use ( $U ) {
	$_POST = $post; $_REQUEST = $post;
	ob_start();
	try { $U::ajax(); } catch ( Exception $e ) { } // phpcs:ignore
	$out = ob_get_clean(); $_POST = array(); $_REQUEST = array();
	$json = json_decode( $out, true );
	return is_array( $json ) ? $json : array( 'raw' => $out );
};
$nu = wp_create_nonce( 'exup-v3-upgrade' );
$reset();
$r = $ajaxu( array( 'step' => 'start', 'confirm' => 1, 'security' => $nu ) );
$queue = ! empty( $r['success'] ) && isset( $r['data']['queue'] ) ? array_column( $r['data']['queue'], 'plugin' ) : array();
$chk( 'start: switches the site and returns the queue, the core first', $V::is_v3() && array( $FC, $FB, $FA ) === $queue, isset( $r['raw'] ) ? substr( $r['raw'], 0, 300 ) : implode( ', ', $queue ) );
$chk( 'start: the switch was one request and the update data was refreshed', 1 === count( $to( '/v1/connect/v3/switch' ) ) && $to( '/v1/updates' ) );
$tr = get_site_transient( 'update_plugins' );
$chk( 'start: the v3 packages are known (offers in the update data)', isset( $tr->response[ $FC ], $tr->response[ $FB ], $tr->response[ $FA ] ) && '3.0.0' === $tr->response[ $FC ]->new_version );
$chk( 'start: nothing was installed yet', '2.0.0' === get_plugins()[ $FC ]['Version'] && '2.0.0' === get_plugins()[ $FA ]['Version'] );
$active_before = get_option( 'active_plugins' ); $hits = array();

$r1 = $ajaxu( array( 'step' => 'update', 'plugin' => $FC, 'security' => $nu ) );
wp_clean_plugins_cache( false );
$chk( 'update: the core is updated by itself in its own request', ! empty( $r1['success'] ) && 'done' === $r1['data']['status'] && '3.0.0' === get_plugins()[ $FC ]['Version'] && '2.0.0' === get_plugins()[ $FA ]['Version'], isset( $r1['raw'] ) ? substr( $r1['raw'], 0, 300 ) : wp_json_encode( $r1 ) );
$chk( 'update: it used a fresh link from /v1/download-link', count( $to( '/v1/download-link' ) ) >= 1 && 99000001 === $to( '/v1/download-link' )[0]['body']['item_id'] );
$chk( 'update: an active plugin is still active afterwards', is_plugin_active( $FC ) );
$r2 = $ajaxu( array( 'step' => 'update', 'plugin' => $FB, 'security' => $nu ) );
$chk( 'update: a download that fails is reported with its error and nothing is installed', ! empty( $r2['success'] ) && 'failed' === $r2['data']['status'] && '' !== $r2['data']['message'] && '2.0.0' === get_plugins()[ $FB ]['Version'], wp_json_encode( $r2 ) );
$chk( 'update: a failed plugin that was inactive stays inactive', ! is_plugin_active( $FB ) );
$r3 = $ajaxu( array( 'step' => 'update', 'plugin' => $FA, 'security' => $nu ) );
wp_clean_plugins_cache( false );
$chk( 'update: the next plugin is still updated after a failure, and stays active', ! empty( $r3['success'] ) && 'done' === $r3['data']['status'] && '3.0.0' === get_plugins()[ $FA ]['Version'] && is_plugin_active( $FA ) );
$sum = $r3['data']['summary'];
$chk( 'update: the report counts the run', array( 'Exup Test Core', 'Exup Test Addon' ) === $sum['updated'] && 1 === count( $sum['failed'] ) && isset( $sum['failed']['Exup Test Bad Addon'] ) && ! $sum['pending'] );
$r4 = $ajaxu( array( 'step' => 'update', 'plugin' => $FC, 'security' => $nu ) ); $hits_after = count( $to( 'api.ayecode.io/dl/' ) );
$chk( 'update: asking again for one that is done only reports it, nothing is downloaded again', 'done' === $r4['data']['status'] && $hits_after === count( $to( 'api.ayecode.io/dl/' ) ) );
$bad_ok = true;
$r5 = $ajaxu( array( 'step' => 'retry', 'security' => $nu ) );
$chk( 'retry: only the failed plugin is queued again', ! empty( $r5['success'] ) && array( $FB ) === array_column( $r5['data']['queue'], 'plugin' ) );
$r6 = $ajaxu( array( 'step' => 'update', 'plugin' => $FB, 'security' => $nu ) );
wp_clean_plugins_cache( false );
$chk( 'retry: the plugin that failed now updates, and the run has nothing failed or pending', 'done' === $r6['data']['status'] && '3.0.0' === get_plugins()[ $FB ]['Version'] && ! $r6['data']['summary']['failed'] && ! $r6['data']['summary']['pending'] && 3 === count( $r6['data']['summary']['updated'] ) );
$chk( 'a plugin already at its v3 version is no longer pending', ! isset( $V::pending_upgrades()[ $FC ] ) && ! isset( $V::pending_upgrades()[ $FB ] ) && ! isset( $V::pending_upgrades()[ $FA ] ) );
$now_active = (array) get_option( 'active_plugins' ); $was_active = (array) $active_before; sort( $now_active ); sort( $was_active );
$chk( 'the update steps changed no other plugin and left the same plugins active', $now_active === $was_active, implode( ', ', array_diff( $was_active, $now_active ) ) . ' | ' . implode( ', ', array_diff( $now_active, $was_active ) ) );

/* ---- 5. Refusals: nonce, capability, the queue ---- */
$run_snapshot = get_site_option( $U::OPTION_RUN ); $hits = array();
$steps = array( 'start' => array( 'confirm' => 1 ), 'update' => array( 'plugin' => $FC ), 'retry' => array(), 'deactivate' => array( 'plugin' => $FB ) );
foreach ( $steps as $step => $extra ) {
	$r = $ajaxu( array( 'step' => $step ) + $extra );
	$chk( "refused, no nonce ($step)", empty( $r['success'] ) );
	$r = $ajaxu( array( 'step' => $step, 'security' => 'wrong' ) + $extra );
	$chk( "refused, wrong nonce ($step)", empty( $r['success'] ) );
	$r = $ajaxu( array( 'step' => $step, 'security' => wp_create_nonce( 'exup-v3' ) ) + $extra );
	$chk( "refused, the card's nonce is not this screen's ($step)", empty( $r['success'] ) );
}
wp_set_current_user( 0 );
foreach ( $steps as $step => $extra ) { $r = $ajaxu( array( 'step' => $step, 'security' => $nu ) + $extra ); $chk( "refused, nobody logged in ($step)", isset( $r['success'] ) && false === $r['success'] ); }
$sub = wp_insert_user( array( 'user_login' => 'exup_sub_' . wp_generate_password( 5, false ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
wp_set_current_user( $sub ); $nsub = wp_create_nonce( 'exup-v3-upgrade' );
foreach ( $steps as $step => $extra ) { $r = $ajaxu( array( 'step' => $step, 'security' => $nsub ) + $extra ); $chk( "refused, a user who cannot update plugins, even with a valid nonce ($step)", isset( $r['success'] ) && false === $r['success'] ); }
$out = ''; ob_start(); try { $U::render_page(); } catch ( Exception $e ) { $out = 'died'; } ob_end_clean();
$chk( 'refused: the page for a user who cannot update plugins', 'died' === $out );
require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user( $sub );
wp_set_current_user( $admin_id ); $nu = wp_create_nonce( 'exup-v3-upgrade' );
$chk( 'refusals: no request to the API and the run untouched', ! $ayecode() && get_site_option( $U::OPTION_RUN ) === $run_snapshot, implode( ', ', array_column( $ayecode(), 'url' ) ) );
$r = $ajaxu( array( 'step' => 'update', 'plugin' => 'hello.php', 'security' => $nu ) );
$chk( 'update: a plugin that is not in the run is refused', false === $r['success'] && ! $ayecode() );
$r = $ajaxu( array( 'step' => 'update', 'plugin' => '../../evil.php', 'security' => $nu ) );
$chk( 'update: a path outside the plugins is refused', false === $r['success'] && ! $ayecode() );
$r = $ajaxu( array( 'step' => 'update', 'plugin' => $GD, 'security' => $nu ) );
$chk( 'update: a ready core that this run did not queue is refused too', false === $r['success'] && $gd_v === get_plugins()[ $GD ]['Version'] );
$state( 'stable' );
$r = $ajaxu( array( 'step' => 'update', 'plugin' => $FC, 'security' => $nu ) );
$chk( 'update: refused on a site that is not on the v3 channel', false === $r['success'] );
$state( 'v3' );
$r = $ajaxu( array( 'step' => 'start', 'security' => $nu ) );
$chk( 'start: needs the backup tick', false === $r['success'] && false !== strpos( $r['data']['message'], 'backup first' ) && ! $ayecode() );
$r = $ajaxu( array( 'step' => 'nonsense', 'security' => $nu ) );
$chk( 'an unknown step is refused', false === $r['success'] );
$state( 'v3' );

// A plugin already at its v3 version counts as done (a retry after the answer was lost), and one that was removed is a failure.
$u = $U::update_plugin( $FC, '3.0.0' );
$chk( 'update_plugin: already at the promised version is done, no download', $u['ok'] && '3.0.0' === $u['version'] );
$u = $U::update_plugin( 'exup-test-gone/exup-test-gone.php', '3.0.0' );
$chk( 'update_plugin: a plugin that is not installed is a failure with a message', ! $u['ok'] && '' !== $u['message'] );

/* ---- Clean up ---- */
remove_filter( 'wp_easy_updates_v3_cores', $cores_filter );
remove_filter( 'wp_die_handler', $die ); remove_filter( 'wp_die_ajax_handler', $die ); remove_filter( 'wp_doing_ajax', '__return_true' );
remove_filter( 'pre_http_request', $spy, 10 );
remove_filter( 'wp_easy_updates_api_core_fixes', '__return_true' );
update_option( 'active_plugins', $before['active'] );
foreach ( array_keys( $fake ) as $slug ) { if ( is_dir( "$dir/$slug" ) ) { $fs = new WP_Filesystem_Direct( null ); $fs->delete( "$dir/$slug", true ); } }
$fs = new WP_Filesystem_Direct( null ); $fs->delete( $tmp, true );
wp_clean_plugins_cache( true );
foreach ( array( 'state' => $V::OPTION_STATE, 'items' => $V::OPTION_ITEMS, 'run' => $U::OPTION_RUN ) as $k => $opt ) { if ( null === $before[ $k ] ) { delete_site_option( $opt ); } else { update_site_option( $opt, $before[ $k ] ); } }
remove_all_filters( 'pre_option_exup_api_down_until' );
if ( false === $before['down'] ) { delete_option( 'exup_api_down_until' ); } else { update_option( 'exup_api_down_until', $before['down'], false ); }
if ( false === $before['transient'] ) { delete_site_transient( 'update_plugins' ); } else { set_site_transient( 'update_plugins', $before['transient'] ); }
wp_set_current_user( 0 );
$left = array_filter( array_keys( $fake ), function ( $s ) use ( $dir ) { return is_dir( "$dir/$s" ); } );
$chk( 'clean up: the fake plugins are gone', ! $left );

WP_CLI::line( "\n$p passed, $f failed" );
