<?php
// wp eval-file: the v3 beta channel end to end against a LOCAL copy of the API (never production). It moves a
// synthetic site row to the v3 channel and reads the real answers back through the update pipeline. Nothing is
// downloaded or installed, and the site's plugins are not changed: plugins that would block the switch are only
// hidden from this process's view of the active list.
//
// Needs, and stops with a message when they are missing:
//  - the local Worker on http://127.0.0.1:8787 (api-worker: npx wrangler dev -c .wrangler/local-test.jsonc --port 8787 --persist-to .wrangler/state)
//  - a temporary mu-plugin that filters wp_easy_updates_api_base to it and supplies a test token through
//    pre_option_ayecode_connect_site_token
//  - in the local D1: a sites row whose site_token_hash is the sha256 of that token, with v3_beta = 1 and channel
//    'stable', and a free products row with slug 'geodirectory' that has a v3 build (v3_version, r2_key_v3)
// Afterwards: delete those rows and the mu-plugin. This script removes the options it wrote.
$p = 0; $f = 0; $chk = function ( $n, $ok, $i = '' ) use ( &$p, &$f ) { WP_CLI::line( ( $ok ? 'ok   ' : 'FAIL ' ) . $n . ( $i ? "  $i" : '' ) ); $ok ? $p++ : $f++; };
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
require_once ABSPATH . 'wp-admin/includes/plugin-install.php';

$V    = 'External_Updates_V3';
$base = External_Updates_API::base();
if ( ! preg_match( '#^http://(127\.0\.0\.1|localhost)(:\d+)?$#', $base ) ) {
	WP_CLI::error( 'The API base is ' . $base . ', not a local Worker. Nothing was done.' );
}
if ( null !== get_site_option( $V::OPTION_STATE, null ) && 'v3' === $V::get_state()['channel'] ) {
	WP_CLI::error( 'This site already mirrors the v3 channel. Nothing was done.' );
}

global $wp_filter;
$admin = null;
foreach ( $wp_filter['upgrader_package_options']->callbacks as $prio => $cbs ) { foreach ( $cbs as $cb ) { if ( is_array( $cb['function'] ) && $cb['function'][0] instanceof External_Updates_Admin ) { $admin = $cb['function'][0]; } } }
$GD = 'geodirectory/geodirectory.php'; $UWP = 'userswp/userswp.php';
$all = get_plugins(); $gd_v = $all[ $GD ]['Version'];
$active_before = get_option( 'active_plugins' );
$down_before   = get_option( 'exup_api_down_until' );
add_filter( 'pre_option_exup_api_down_until', '__return_zero' );
add_filter( 'pre_option_exup_keys', '__return_empty_array' );
foreach ( array( 'wp_version_check', 'wp_update_plugins', 'wp_update_themes' ) as $core_cb ) { remove_action( 'upgrader_process_complete', $core_cb, 10 ); }

// Every request this process makes, to prove none goes anywhere but the local Worker (and GitHub for third parties).
$urls = array();
$log = function ( $pre, $args, $url ) use ( &$urls ) { $urls[] = $url; return $pre; };
add_filter( 'pre_http_request', $log, 5, 3 );

/* ---- 1. Check: a stable, eligible site ---- */
$r = $V::check();
if ( is_wp_error( $r ) ) {
	WP_CLI::error( 'The check failed: ' . $r->get_error_message() . '. Is the Worker running and the site row in place?' );
}
$ready = wp_list_pluck( $r['ready'], 'item_id', 'plugin' );
$chk( 'check: eligible and on stable', true === $r['eligible'] && 'stable' === $r['channel'] );
$chk( 'check: GeoDirectory is ready with an item id from the API', isset( $ready[ $GD ] ) && $ready[ $GD ] > 0, isset( $ready[ $GD ] ) ? (string) $ready[ $GD ] : 'not ready' );
$gd_item = isset( $ready[ $GD ] ) ? (int) $ready[ $GD ] : 0;
$missing_active = array_filter( $r['missing'], function ( $m ) { return ! empty( $m['active'] ); } );
$chk( 'check: the active add-ons with no v3 build are listed as missing', count( $missing_active ) > 0, count( $r['missing'] ) . ' missing, ' . count( $missing_active ) . ' active' );
$chk( 'check: blocked by v3_active_missing, so it cannot switch', false === $r['can_switch'] && in_array( 'v3_active_missing', wp_list_pluck( $r['blockers'], 'code' ), true ) );
$chk( 'check: WP Easy Updates itself is unchanged', in_array( 'wp-easy-updates/external-updates.php', wp_list_pluck( $r['unchanged'], 'plugin' ), true ) );
$chk( 'check: both requirements pass', 2 === count( $r['requirements'] ) && $r['requirements'][0]['pass'] && $r['requirements'][1]['pass'] );
$chk( 'check: mirrored', $V::get_state()['eligible'] && ! $V::is_v3() && isset( $V::get_items()['plugins'][ $GD ] ) );
wp_set_current_user( (int) current( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) ) ) );
$card = $V::get_card();
$chk( 'the card shows for this site', false !== strpos( $card, 'Check this site' ) );
$html = $V::view_check( $r );
$chk( 'check view drawn from the real answer: upgrade button disabled, Deactivate buttons', (bool) preg_match( '/<button type="button" class="btn btn-primary" disabled>Upgrade to version 3</', $html ) && substr_count( $html, 'data-exup-v3-step="deactivate"' ) === count( $missing_active ) );

/* ---- 2. Switch refused while add-ons with no v3 build are active ---- */
$s = $V::switch_channel();
$d = is_wp_error( $s ) ? $s->get_error_data() : array();
$chk( 'switch refused: 409 v3_active_missing with the check body', is_wp_error( $s ) && isset( $d['error'], $d['ready'] ) && 'v3_active_missing' === $d['error'], is_wp_error( $s ) ? $s->get_error_message() : 'not refused' );
$chk( 'switch refused: still stable', ! $V::is_v3() );

/* ---- 3. Stable update check against the real API: nothing v3 ---- */
$reset = function () use ( $admin ) { foreach ( array( 'has_plugin_check_run' => true, 'version_info_cache' => array() ) as $prop => $val ) { $rp = new ReflectionProperty( 'External_Updates_Admin', $prop ); $rp->setAccessible( true ); $rp->setValue( $admin, $val ); } };
$wporg = function ( $slug, $file ) { return (object) array( 'id' => 'w.org/plugins/' . $slug, 'slug' => $slug, 'plugin' => $file, 'new_version' => '2.99.0', 'package' => 'https://downloads.wordpress.org/plugin/' . $slug . '.2.99.0.zip' ); };
$run = function () use ( $reset, $wporg, $GD, $UWP ) {
	$reset();
	$t = new stdClass(); $t->last_checked = 1; $t->checked = array(); $t->no_update = array();
	$t->response = array( $GD => $wporg( 'geodirectory', $GD ), $UWP => $wporg( 'userswp', $UWP ) );
	return apply_filters( 'pre_set_site_transient_update_plugins', $t );
};
$t = $run();
$v3_offers = array_filter( (array) $t->response, function ( $o ) { return is_object( $o ) && ( isset( $o->v3_build ) || ( isset( $o->package ) && false !== strpos( (string) $o->package, 'ch=v3' ) ) ); } );
$chk( 'stable: WordPress.org still owns the cores, no v3 offer anywhere', 'w.org/plugins/geodirectory' === $t->response[ $GD ]->id && isset( $t->response[ $UWP ] ) && ! $v3_offers );

/* ---- 4. Switch: the blocking add-ons hidden from this process only ---- */
$keep = array( $GD, 'wp-easy-updates/external-updates.php', 'ayecode-connect/ayecode-connect.php' );
$hide = function ( $active ) use ( $keep ) { return array_values( array_intersect( (array) $active, $keep ) ); };
add_filter( 'option_active_plugins', $hide );
$r = $V::check();
$chk( 'check with the add-ons inactive: can switch', ! is_wp_error( $r ) && true === $r['can_switch'] && ! $r['blockers'], is_wp_error( $r ) ? $r->get_error_message() : wp_json_encode( $r['blockers'] ) );
$html = is_wp_error( $r ) ? '' : $V::view_check( $r );
$chk( 'check view: the upgrade button links to the upgrade screen', (bool) preg_match( '/<a class="btn btn-primary" href="[^"]*page=ayecode-v3-upgrade">Upgrade to version 3</', $html ) );
$s = $V::switch_channel();
$chk( 'switch: accepted and changed', ! is_wp_error( $s ) && ! empty( $s['success'] ) && true === $s['changed'] && 'v3' === $s['channel'], is_wp_error( $s ) ? $s->get_error_message() : '' );
$st = $V::get_state();
$chk( 'switch: the mirror is v3 with the date', $V::is_v3() && '' !== $st['channel_at'] );
$s2 = $V::switch_channel();
$chk( 'switch again: idempotent, changed false, same date', ! is_wp_error( $s2 ) && false === $s2['changed'] && $s2['channel_at'] === $st['channel_at'] );
remove_filter( 'option_active_plugins', $hide );

/* ---- 5. v3 update check against the real API ---- */
$urls = array();
$t = $run();
$o = isset( $t->response[ $GD ] ) ? $t->response[ $GD ] : null;
$chk( 'v3: the core is offered its v3 build by the API', $o && '3.0.0-beta.1' === $o->new_version && 'v3' === $o->v3_build && 'v3' === $o->channel, $o ? $o->new_version : 'no offer' );
$q = array(); if ( $o ) { parse_str( (string) wp_parse_url( $o->package, PHP_URL_QUERY ), $q ); }
$chk( 'v3: its package is a signed API link for the v3 build', $o && External_Updates_API::is_api_package( $o->package ) && 0 === strpos( $o->package, $base . '/dl/' . $gd_item . '/3.0.0-beta.1?' ) && isset( $q['ch'], $q['sig'], $q['sid'] ) && 'v3' === $q['ch'], $o ? $o->package : '' );
$chk( 'v3: the WordPress.org entries for the core are gone', $o && ! isset( $o->id ) && ! isset( $t->no_update[ $GD ] ) );
$chk( 'v3: a core with no v3 build is held, and its WordPress.org v2 offer removed', ! isset( $t->response[ $UWP ] ) && isset( $t->no_update[ $UWP ] ) && '' === $t->no_update[ $UWP ]->package && 'held' === $t->no_update[ $UWP ]->v3_build );
$offered = array_keys( (array) $t->response );
$addon_offers = array_filter( $offered, function ( $file ) use ( $admin ) { $pk = $admin->get_packages_for_update( 'plugin' ); return isset( $pk[ $file ] ) && External_Updates_API::is_ours( $pk[ $file ]['Update URL'] ) && empty( $pk[ $file ]['exup_v3'] ); } );
$chk( 'v3: every add-on with no v3 build is held (no update rows)', ! $addon_offers, implode( ' ', $addon_offers ) );
$foreign = array_filter( $urls, function ( $u ) use ( $base ) { return 0 !== strpos( $u, $base . '/' ) && false === strpos( $u, 'api.github.com' ); } );
$chk( 'v3: no request went to a product domain or anywhere but the local API', ! $foreign, implode( ' ', array_unique( $foreign ) ) );

/* ---- 6. Download links and details, asked for but never fetched ---- */
$fresh = apply_filters( 'upgrader_package_options', array( 'package' => $o ? $o->package : '', 'hook_extra' => array( 'plugin' => $GD ) ) );
$q = array(); parse_str( (string) wp_parse_url( $fresh['package'], PHP_URL_QUERY ), $q );
$chk( 'download: /v1/download-link gives the core a fresh v3 link', 0 === strpos( $fresh['package'], $base . '/dl/' . $gd_item . '/3.0.0-beta.1?' ) && isset( $q['ch'] ) && 'v3' === $q['ch'], $fresh['package'] );
$stale = apply_filters( 'upgrader_package_options', array( 'package' => 'https://downloads.wordpress.org/plugin/geodirectory.2.99.0.zip', 'hook_extra' => array( 'plugin' => $GD ) ) );
$chk( 'download: a WordPress.org package for the core is swapped for the v3 link', 0 === strpos( $stale['package'], $base . '/dl/' . $gd_item . '/3.0.0-beta.1?' ) );
$held = '';
foreach ( $admin->get_packages_for_update( 'plugin' ) as $file => $pk ) { if ( empty( $pk['exup_v3'] ) && External_Updates_API::is_ours( $pk['Update URL'] ) && absint( $pk['Update ID'] ) ) { $held = $file; break; } }
$offer = (object) array( 'slug' => $held, 'plugin' => $held, 'new_version' => '99.0', 'package' => '' );
$tr = function () use ( &$offer ) { $t = new stdClass(); $t->last_checked = time(); $t->checked = array(); $t->response = array( $offer->plugin => $offer ); return $t; };
add_filter( 'site_transient_update_plugins', $tr );
ob_start(); $up = new Plugin_Upgrader( new Plugin_Upgrader_Skin( array( 'plugin' => $held ) ) ); $up->upgrade( $held ); ob_end_clean();
$msg = $up->strings['no_package'];
$chk( 'download refused for a held add-on: the API\'s 409 v3_no_build message, nothing about licence keys', false !== strpos( $msg, 'has no v3 version yet' ) && false === stripos( $msg, 'licence key' ), $msg );
$offer = (object) array( 'slug' => $UWP, 'plugin' => $UWP, 'new_version' => '99.0', 'package' => 'https://downloads.wordpress.org/plugin/userswp.2.99.0.zip' );
$got = array();
$stop = function ( $res, $package ) use ( &$got ) { $got[] = $package; return $res; };
add_filter( 'upgrader_pre_download', $stop, 1, 2 );
ob_start(); $up = new Plugin_Upgrader( new Plugin_Upgrader_Skin( array( 'plugin' => $UWP ) ) ); $up->upgrade( $UWP ); ob_end_clean();
remove_filter( 'upgrader_pre_download', $stop, 1 );
remove_filter( 'site_transient_update_plugins', $tr );
$chk( 'a held core with a stale WordPress.org offer: nothing is downloaded, same clean message', array( '' ) === $got && false !== strpos( $up->strings['no_package'], 'has no v3 version yet' ), implode( ' ', $got ) . ' | ' . $up->strings['no_package'] );
$api = plugins_api( 'plugin_information', array( 'slug' => 'geodirectory' ) );
$chk( 'details popup for the core comes from the API with the v3 changelog', is_object( $api ) && ! is_wp_error( $api ) && '3.0.0-beta.1' === $api->version && false !== strpos( $api->sections['changelog'], 'E2E v3 changelog' ), is_wp_error( $api ) ? $api->get_error_message() : '' );
$chk( 'auto-update: the v3 offer for the core is excluded from background updates', $o && false === apply_filters( 'auto_update_plugin', true, $o ) );
$card = $V::get_card();
$chk( 'the card is now the status panel', false !== strpos( $card, 'This site is on the v3 beta' ) && false === strpos( $card, 'Check this site' ) );

/* ---- 7. Nothing on the site changed ---- */
$chk( 'no plugin was installed, updated, activated or deactivated', get_option( 'active_plugins' ) === $active_before && get_plugins()[ $GD ]['Version'] === $gd_v );

// Remove this run's options. The site row stays on v3 in the local database until its row is deleted.
remove_filter( 'pre_http_request', $log, 5 );
delete_site_option( $V::OPTION_STATE ); delete_site_option( $V::OPTION_ITEMS );
remove_filter( 'pre_option_exup_api_down_until', '__return_zero' );
if ( false === $down_before ) { delete_option( 'exup_api_down_until' ); } else { update_option( 'exup_api_down_until', $down_before, false ); }

WP_CLI::line( "\n$p passed, $f failed" );
