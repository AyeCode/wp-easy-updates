<?php
/**
 * WP Easy Updates: the AyeCode v3 beta channel.
 *
 * The v3 generation of an AyeCode product keeps the slug and folder of v2, so it arrives as an in-place update. A
 * site opts in once, from the card this class renders, and the API (which knows the site by its AyeCode Connect site
 * token) then answers the update check with v3 builds. The channel lives on the API; this class keeps a mirror of it
 * and a snapshot of the site's AyeCode plugins from the last check.
 *
 * Nothing here runs for a site on the stable channel except keeping the mirror and, where the beta is allowed for
 * the site, showing the card.
 *
 * @since 2.0.2
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class External_Updates_V3 {

	/** The mirrored channel state: eligible, channel, channel_at, time. */
	const OPTION_STATE = 'exup_v3_state';

	/** The site's AyeCode plugins as the last check grouped them: time, plugins (file => group, item_id, name ...). */
	const OPTION_ITEMS = 'exup_v3_items';

	/** The AyeCode plugins WordPress.org hosts (folder => item id), as the API last listed them for this v3 site. */
	const OPTION_WPORG = 'exup_v3_wporg';

	const NONCE = 'exup-v3';

	/** The page slug of AyeCode Connect's settings screen. */
	const CONNECT_PAGE = 'ayecode-connect';

	/**
	 * The "Update URL" given to plugins that have no update headers (the free cores, hosted on WordPress.org) while
	 * the site is on the v3 channel. It only has to be an AyeCode address, so the package goes through the API like
	 * any other AyeCode product; nothing is ever requested from it.
	 */
	const SOURCE = 'https://wpgeodirectory.com/';

	/** The page slug of the upgrade screen. AyeCode Connect links to it, so it must not change. */
	const UPGRADE_PAGE = 'ayecode-v3-upgrade';

	/**
	 * The item ids of the free cores in the API (folder => id). They have no "Update ID" header, WordPress.org hosts
	 * them, and the API answers for them from these ids.
	 */
	const CORE_IDS = array(
		'geodirectory'                   => 9000002,
		'userswp'                        => 9000003,
		'invoicing'                      => 9000004,
		'blockstrap-page-builder-blocks' => 9000005,
	);

	/**
	 * The item ids of the free themes in the API (folder => id), as CORE_IDS is for the cores. WordPress.org hosts
	 * them and they carry no "Update ID" header, so a copy installed from there is known by its folder.
	 */
	const THEME_IDS = array(
		'blockstrap' => 9000006,
	);

	/** The mirror is refreshed from the card when it is older than this (seconds). */
	const STATE_TTL = 600;

	/** The plugin snapshot is refreshed from the update check when it is older than this (seconds). */
	const ITEMS_TTL = 21600;

	/* ---------------- state ---------------- */

	/**
	 * The channel belongs to the whole install: plugins are shared by every site of a network. On multisite the
	 * main site is the one that holds it, so only requests made there (with its token) may change the mirror.
	 *
	 * @return bool
	 */
	public static function syncs_here() {
		return ! is_multisite() || is_main_site();
	}

	/**
	 * Who may run the flow: the same people who may update plugins (network admins on multisite).
	 *
	 * @return bool
	 */
	public static function can_manage() {
		return current_user_can( is_multisite() ? 'manage_network_plugins' : 'update_plugins' );
	}

	/**
	 * The mirrored state.
	 *
	 * @return array eligible (bool), channel (stable|v3), channel_at (string), time (int, when it was last confirmed)
	 */
	public static function get_state() {
		$state = get_site_option( self::OPTION_STATE, array() );
		$state = is_array( $state ) ? $state : array();

		return array(
			'eligible'   => ! empty( $state['eligible'] ),
			'channel'    => isset( $state['channel'] ) && 'v3' === $state['channel'] ? 'v3' : 'stable',
			'channel_at' => isset( $state['channel_at'] ) && is_string( $state['channel_at'] ) ? $state['channel_at'] : '',
			'time'       => isset( $state['time'] ) ? (int) $state['time'] : 0,
		);
	}

	/**
	 * Mirror the state the API sent (`site.v3` of an update check, or the top level of a check or switch).
	 *
	 * @param mixed $v3 array with eligible, channel, channel_at
	 */
	public static function set_state( $v3 ) {
		if ( ! is_array( $v3 ) || ! isset( $v3['channel'] ) || ! self::syncs_here() ) {
			return;
		}

		$old = self::get_state();
		$new = array(
			'eligible'   => ! empty( $v3['eligible'] ),
			'channel'    => 'v3' === $v3['channel'] ? 'v3' : 'stable',
			'channel_at' => isset( $v3['channel_at'] ) && is_string( $v3['channel_at'] ) ? sanitize_text_field( $v3['channel_at'] ) : '',
			'time'       => time(),
		);

		// A v3 site's answer lists the AyeCode plugins WordPress.org hosts: kept apart, written only when it changes.
		if ( 'v3' === $new['channel'] && isset( $v3['wporg'] ) && is_array( $v3['wporg'] ) ) {
			$wporg = array();
			foreach ( $v3['wporg'] as $folder => $item_id ) {
				if ( is_string( $folder ) && preg_match( '/^[a-z0-9_-]+$/', $folder ) && absint( $item_id ) ) {
					$wporg[ $folder ] = absint( $item_id );
				}
			}
			if ( $wporg !== get_site_option( self::OPTION_WPORG, array() ) ) {
				update_site_option( self::OPTION_WPORG, $wporg );
			}
		}

		$changed = $old['eligible'] !== $new['eligible'] || $old['channel'] !== $new['channel'] || $old['channel_at'] !== $new['channel_at'];
		if ( ! $changed && $new['time'] - $old['time'] < self::STATE_TTL ) {
			return; // nothing new: no write on every update check
		}

		update_site_option( self::OPTION_STATE, $new );

		// Back on stable (a support reset, or the site was disconnected): the snapshot belongs to the v3 channel.
		if ( 'v3' === $old['channel'] && 'v3' !== $new['channel'] ) {
			delete_site_option( self::OPTION_ITEMS );
			delete_site_option( self::OPTION_WPORG );
		}
	}

	/**
	 * True if this site is on the v3 channel. The channel is tied to the site token, so without a token (the site was
	 * disconnected) the mirror means nothing and the site is treated as stable.
	 *
	 * @return bool
	 */
	public static function is_v3() {
		$state = self::get_state();

		return 'v3' === $state['channel'] && '' !== External_Updates_API::request_token();
	}

	/* ---------------- check and switch ---------------- */

	/**
	 * The body of a check or switch request: every installed plugin with its version, whether it is active and its
	 * "Update ID" where it has one, plus the PHP and WordPress versions.
	 *
	 * @return array
	 */
	public static function site_body() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$elsewhere = self::active_on_network();
		$cores     = self::core_folders();
		$first     = array();
		$active    = array();
		$rest      = array();

		foreach ( get_plugins() as $file => $data ) {
			$row = array(
				'v' => isset( $data['Version'] ) ? (string) $data['Version'] : '',
				'a' => ( is_plugin_active( $file ) || isset( $elsewhere[ $file ] ) ) ? 1 : 0,
			);
			if ( ! empty( $data['Update ID'] ) && absint( $data['Update ID'] ) ) {
				$row['id'] = absint( $data['Update ID'] );
			}

			// The API reads the first 300 plugins only, so the ones that matter lead: AyeCode's, then active ones.
			if ( isset( $row['id'] ) || in_array( dirname( $file ), $cores, true ) || ( ! empty( $data['Update URL'] ) && External_Updates_API::is_ours( $data['Update URL'] ) ) ) {
				$first[ $file ] = $row;
			} elseif ( $row['a'] ) {
				$active[ $file ] = $row;
			} else {
				$rest[ $file ] = $row;
			}
		}

		return array(
			'plugins' => (object) ( $first + $active + $rest ),
			'php'     => PHP_VERSION,
			'wp'      => get_bloginfo( 'version' ),
		);
	}

	/**
	 * Plugins that are active on another site of the network (multisite only): they count as active for the check,
	 * because the plugin files are shared. The first 200 sites are read.
	 *
	 * @return array plugin file => true
	 */
	public static function active_on_network() {
		$active = array();

		if ( ! is_multisite() ) {
			return $active;
		}

		foreach ( get_sites( array( 'number' => 200, 'fields' => 'ids' ) ) as $blog_id ) {
			foreach ( (array) get_blog_option( $blog_id, 'active_plugins', array() ) as $file ) {
				if ( is_string( $file ) ) {
					$active[ $file ] = true;
				}
			}
		}

		return $active;
	}

	/**
	 * Ask the API how this site stands: what would update to v3, what has no v3 version yet, the requirements.
	 * Changes nothing on the API. The answer is mirrored (state and plugin snapshot).
	 *
	 * @return array|WP_Error the API's check body
	 */
	public static function check() {
		if ( '' === External_Updates_API::request_token() ) {
			return new WP_Error( 'no_token', __( 'This site is not connected to AyeCode Connect.', 'external-updates' ) );
		}

		$data = External_Updates_API::v3_check( self::site_body() );

		if ( ! is_wp_error( $data ) ) {
			self::store_result( $data );
		}

		return $data;
	}

	/**
	 * Move this site to the v3 channel. One way. Only the channel changes: the v3 versions then come as updates.
	 * A refusal is a WP_Error whose data is the API's body (error, message and the whole check).
	 *
	 * @return array|WP_Error the API's switch body
	 */
	public static function switch_channel() {
		if ( '' === External_Updates_API::request_token() ) {
			return new WP_Error( 'no_token', __( 'This site is not connected to AyeCode Connect.', 'external-updates' ) );
		}

		$data = External_Updates_API::v3_switch( self::site_body() );

		if ( ! is_wp_error( $data ) ) {
			self::store_result( $data );
		} elseif ( is_array( $data->get_error_data() ) ) {
			self::store_result( $data->get_error_data() ); // a refusal carries the check, so the lists stay current
		}

		return $data;
	}

	/**
	 * Mirror a check or switch body: the state, and the plugin groups as the snapshot.
	 *
	 * @param array $data
	 */
	public static function store_result( $data ) {
		if ( ! is_array( $data ) || ! self::syncs_here() ) {
			return;
		}

		if ( isset( $data['channel'] ) ) {
			self::set_state( $data );
		}

		if ( ! isset( $data['ready'] ) || ! is_array( $data['ready'] ) || ! isset( $data['missing'] ) || ! is_array( $data['missing'] ) ) {
			return;
		}

		$installed = get_plugins();
		$plugins   = array();

		foreach ( array( 'ready', 'missing', 'unchanged' ) as $group ) {
			if ( empty( $data[ $group ] ) || ! is_array( $data[ $group ] ) ) {
				continue;
			}
			foreach ( $data[ $group ] as $row ) {
				$row = self::clean_row( $row );
				if ( ! $row || ! isset( $installed[ $row['plugin'] ] ) ) {
					continue; // only plugins that are really installed here
				}
				$row['group']              = $group;
				$plugins[ $row['plugin'] ] = $row;
			}
		}

		update_site_option( self::OPTION_ITEMS, array( 'time' => time(), 'plugins' => $plugins ) );
	}

	/**
	 * One plugin row of a check body, with every value typed and cleaned.
	 *
	 * @param mixed $row
	 * @return array|false
	 */
	public static function clean_row( $row ) {
		if ( ! is_array( $row ) || empty( $row['plugin'] ) || ! is_string( $row['plugin'] ) || 0 !== validate_file( $row['plugin'] ) ) {
			return false;
		}

		$text = function ( $key ) use ( $row ) {
			return isset( $row[ $key ] ) && is_scalar( $row[ $key ] ) ? sanitize_text_field( (string) $row[ $key ] ) : '';
		};

		return array(
			'plugin'     => $row['plugin'],
			'item_id'    => isset( $row['item_id'] ) ? absint( $row['item_id'] ) : 0,
			'name'       => '' !== $text( 'name' ) ? $text( 'name' ) : $row['plugin'],
			'installed'  => $text( 'installed' ),
			'v3_version' => $text( 'v3_version' ),
			'active'     => ! empty( $row['active'] ),
		);
	}

	/**
	 * The snapshot of the last check.
	 *
	 * @return array time (int), plugins (file => row with group)
	 */
	public static function get_items() {
		$items = get_site_option( self::OPTION_ITEMS, array() );

		return array(
			'time'    => isset( $items['time'] ) ? (int) $items['time'] : 0,
			'plugins' => isset( $items['plugins'] ) && is_array( $items['plugins'] ) ? $items['plugins'] : array(),
		);
	}

	/**
	 * Run the check again from the update cycle of a v3 site when the snapshot is old, so a plugin installed since
	 * (or a core the API has only now learned about) is picked up. One small request, at most every six hours.
	 */
	public static function maybe_refresh_items() {
		if ( ! self::is_v3() || ! self::syncs_here() || External_Updates_API::is_down() ) {
			return;
		}

		$items = self::get_items();
		if ( time() - $items['time'] < self::ITEMS_TTL ) {
			return;
		}

		if ( is_wp_error( self::check() ) ) {
			// Not again on every page load: the next try is an hour away.
			$items['time'] = time() - self::ITEMS_TTL + HOUR_IN_SECONDS;
			update_site_option( self::OPTION_ITEMS, $items );
		}
	}

	/* ---------------- update pipeline ---------------- */

	/**
	 * On a v3 site, add the AyeCode plugins that have no update headers (the free cores, and free add-ons hosted on
	 * WordPress.org) to the packages WP Easy Updates manages, with the item id the check gave for them. From then
	 * on they are asked about, offered and downloaded through the API like any add-on, and WordPress.org's offer
	 * for them is dropped. A plugin with no v3 build yet is included too: the API holds it (no offer), and answers
	 * with its v3 build the day there is one.
	 *
	 * @param array $packages plugin file => plugin data, the packages with an "Update URL"
	 * @param array $all      plugin file => plugin data, every installed plugin
	 * @return array
	 */
	public static function add_packages( $packages, $all ) {
		if ( ! self::is_v3() ) {
			return $packages;
		}

		$items = self::get_items();

		foreach ( $items['plugins'] as $file => $item ) {
			if ( isset( $packages[ $file ] ) || ! isset( $all[ $file ] ) || empty( $item['item_id'] ) ) {
				continue;
			}
			if ( ! isset( $item['group'] ) || ! in_array( $item['group'], array( 'ready', 'missing' ), true ) ) {
				continue; // "unchanged" plugins keep their own update source
			}

			$package               = $all[ $file ];
			$package['version']    = isset( $package['Version'] ) ? $package['Version'] : '';
			$package['Update URL'] = self::SOURCE;
			$package['Update ID']  = absint( $item['item_id'] );
			$package['exup_v3']    = true;
			$packages[ $file ]     = $package;
		}

		return $packages;
	}

	/**
	 * The AyeCode plugins WordPress.org hosts (folder => item id): the API's list for this v3 site, and the cores.
	 *
	 * @return array
	 */
	public static function wporg_plugins() {
		$wporg = get_site_option( self::OPTION_WPORG, array() );

		return ( is_array( $wporg ) ? $wporg : array() ) + self::CORE_IDS;
	}

	/**
	 * v3 channel: the API id of a free core, free add-on or theme that is asked for by name, so it is installed from the API and
	 * never from WordPress.org, whose copy is the version 2 line. Only for one that is not installed: an installed one
	 * is already managed through add_packages() or add_theme_packages().
	 *
	 * @param string $slug The folder name WordPress asks for, e.g. geodirectory or blockstrap.
	 * @param string $type plugin|theme
	 * @return int The item id, 0 when the site is not on v3 or the name is not one of ours.
	 */
	public static function install_id( $slug, $type ) {
		if ( ! is_string( $slug ) || ! self::is_v3() ) {
			return 0;
		}

		// Plugins: the API's list of the AyeCode plugins WordPress.org hosts (cores and free add-ons), with the cores
		// built in for before the first answer arrives.
		$ids = 'theme' === $type ? self::THEME_IDS : self::wporg_plugins();

		return isset( $ids[ $slug ] ) ? (int) $ids[ $slug ] : 0;
	}

	/**
	 * Shown when a free core or theme on a v3 site cannot be installed because the API did not answer.
	 *
	 * @return string
	 */
	public static function install_unreachable_message() {
		return __( 'This site is on the AyeCode v3 beta, so this is only installed from the AyeCode update server, which could not be reached. Please try again later.', 'external-updates' );
	}

	/**
	 * v3 channel: the free AyeCode themes (THEME_IDS) are managed through the API, as add_packages() does for the
	 * cores. A theme that already carries update headers keeps them.
	 *
	 * @param array $packages theme folder => theme data, the themes that update through WP Easy Updates
	 * @param array $all      theme folder => theme data, every installed theme
	 * @return array
	 */
	public static function add_theme_packages( $packages, $all ) {
		if ( ! self::is_v3() ) {
			return $packages;
		}

		foreach ( self::THEME_IDS as $folder => $item_id ) {
			if ( isset( $packages[ $folder ] ) || ! isset( $all[ $folder ] ) ) {
				continue;
			}

			$package               = $all[ $folder ];
			$package['version']    = isset( $package['Version'] ) ? $package['Version'] : '';
			$package['Update URL'] = self::SOURCE;
			$package['Update ID']  = $item_id;
			$package['exup_v3']    = true;
			$packages[ $folder ]   = $package;
		}

		return $packages;
	}

	/**
	 * Defence in depth on an update answer. A v3 build is only believed when this site's own mirror says v3, and on
	 * a v3 site an entry is only believed when it says which build it is. Anything else is taken out (stable site)
	 * or held (v3 site), so a confused answer can neither put v3 on a stable site nor v2 on a v3 one.
	 *
	 * @param object $entries slug => entry object, as check_updates() builds it
	 * @return object
	 */
	public static function guard_entries( $entries ) {
		$v3 = self::is_v3();

		foreach ( get_object_vars( $entries ) as $slug => $info ) {
			if ( ! is_object( $info ) ) {
				continue;
			}

			$channel = isset( $info->channel ) && is_string( $info->channel ) ? $info->channel : '';
			$build   = isset( $info->v3_build ) && is_string( $info->v3_build ) ? $info->v3_build : '';

			if ( ! $v3 ) {
				if ( '' !== $channel || '' !== $build ) {
					unset( $entries->{$slug} );
				}
				continue;
			}

			if ( 'v3' !== $channel || ! in_array( $build, array( 'v3', 'held', 'stable' ), true ) ) {
				$info->v3_build      = 'held';
				$info->package       = '';
				$info->download_link = '';
			}
		}

		return $entries;
	}

	/**
	 * True if an update entry for an AyeCode package may be offered on this v3 site: the v3 build, or the stable
	 * build of a product that runs beside v3. A held entry (no v3 build yet) never is.
	 *
	 * @param object $info
	 * @return bool
	 */
	public static function can_offer( $info ) {
		return is_object( $info ) && isset( $info->v3_build ) && in_array( $info->v3_build, array( 'v3', 'stable' ), true );
	}

	/**
	 * The `no_update` entry for a plugin WordPress.org also knows, so ours replaces WordPress.org's there too.
	 *
	 * @param string $file    The plugin file.
	 * @param object $info    The API's entry.
	 * @param string $version The installed version.
	 * @return object
	 */
	public static function no_update_entry( $file, $info, $version ) {
		$entry = is_object( $info ) ? clone $info : new stdClass();

		unset( $entry->sections );
		$entry->plugin = $file;
		if ( empty( $entry->slug ) ) {
			$entry->slug = $file;
		}
		if ( empty( $entry->new_version ) || ! self::can_offer( $entry ) ) {
			$entry->new_version = $version;
		}
		if ( ! self::can_offer( $entry ) ) {
			$entry->package       = '';
			$entry->download_link = '';
		}

		return $entry;
	}

	/**
	 * The plugin file behind a WordPress.org style slug (the folder), for the plugins add_packages() added: their
	 * details popup can be opened with either.
	 *
	 * @param string $slug     What plugins_api was asked for.
	 * @param array  $packages get_packages_for_update( 'plugin' )
	 * @return string the plugin file, or the slug as it was
	 */
	public static function plugin_for_slug( $slug, $packages ) {
		if ( ! is_string( $slug ) || isset( $packages[ $slug ] ) || false !== strpos( $slug, '/' ) ) {
			return $slug;
		}

		foreach ( $packages as $file => $package ) {
			if ( ! empty( $package['exup_v3'] ) && dirname( $file ) === $slug ) {
				return $file;
			}
		}

		return $slug;
	}

	/**
	 * Shown where an install is refused because the product has no v3 build yet.
	 *
	 * @param string $name The product name.
	 * @return string
	 */
	public static function no_build_message( $name ) {
		/* translators: %s: plugin name */
		return sprintf( __( '%s has no v3 version yet. This site is on the v3 beta, so it can be installed when one is released.', 'external-updates' ), $name );
	}

	/**
	 * True if an update would take a plugin across a major version: from below 3 to a v3 build, or to any higher
	 * major than the one installed.
	 *
	 * @param string $installed
	 * @param string $new
	 * @return bool
	 */
	public static function is_major_jump( $installed, $new ) {
		return (int) $installed < 3 || (int) $installed < (int) $new;
	}

	/**
	 * Background auto-updates never take a plugin from version 2 to version 3: that update migrates data and cannot
	 * be undone, so it is always a deliberate click. This covers the first v3 build of any plugin on the v3 channel,
	 * and a 3.x offer for a core from anywhere (WordPress.org included) on a site that is not on it, with or without
	 * AyeCode Connect. A manual update is only warned about (update_message()), never blocked. Once a plugin is on
	 * v3, later v3 updates follow the site's own auto-update setting.
	 *
	 * @param bool|null $update Whether to update.
	 * @param object    $item   The update offer.
	 * @return bool|null
	 */
	public static function auto_update_plugin( $update, $item ) {
		if ( ! is_object( $item ) || empty( $item->plugin ) || ! is_string( $item->plugin ) ) {
			return $update;
		}

		$v3_offer   = isset( $item->v3_build ) && 'v3' === $item->v3_build;
		$core_offer = in_array( dirname( $item->plugin ), self::core_folders(), true );
		if ( ! $v3_offer && ! $core_offer ) {
			return $update;
		}

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugins   = get_plugins();
		$installed = isset( $plugins[ $item->plugin ]['Version'] ) ? (string) $plugins[ $item->plugin ]['Version'] : '';
		$new       = isset( $item->new_version ) && is_scalar( $item->new_version ) ? (string) $item->new_version : '';

		if ( $v3_offer ) {
			return self::is_major_jump( $installed, $new ) ? false : $update;
		}

		return self::crosses_to_v3( $installed, $new ) ? false : $update;
	}

	/**
	 * True if an update takes a plugin from below version 3 to version 3 or higher.
	 *
	 * @param string $installed
	 * @param string $new
	 * @return bool
	 */
	public static function crosses_to_v3( $installed, $new ) {
		return '' !== $installed && (int) $installed < 3 && (int) $new >= 3;
	}

	/* ---------------- stable site: the cores ---------------- */

	/**
	 * True if an update offer comes from WordPress.org: its package is on downloads.wordpress.org or its id is a
	 * w.org one.
	 *
	 * @param object|array $offer An entry of the update transient's `response`.
	 * @return bool
	 */
	public static function is_wporg_offer( $offer ) {
		$offer = (array) $offer;
		$host  = isset( $offer['package'] ) && is_string( $offer['package'] ) ? strtolower( (string) wp_parse_url( $offer['package'], PHP_URL_HOST ) ) : '';
		$id    = isset( $offer['id'] ) && is_string( $offer['id'] ) ? $offer['id'] : '';

		return 'downloads.wordpress.org' === $host || 0 === strpos( $id, 'w.org/' );
	}

	/**
	 * The AyeCode cores installed here below version 3, on a site that is not on the v3 channel. A 3.x offer for one
	 * of them is never auto-updated and is warned about on the Plugins screen, and 2.x fixes can come from the API.
	 *
	 * @return array plugin file => package array for the API (slug, item_id, version, beta, license)
	 */
	public static function stable_cores() {
		if ( self::is_v3() ) {
			return array();
		}

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$folders = self::core_folders();
		$found   = array();

		foreach ( get_plugins() as $file => $data ) {
			$folder = dirname( $file );
			if ( '.' === $folder || ! isset( self::CORE_IDS[ $folder ] ) || ! in_array( $folder, $folders, true ) ) {
				continue;
			}
			$version = isset( $data['Version'] ) ? (string) $data['Version'] : '';
			if ( (int) $version >= 3 ) {
				continue; // a v3 core is the channel's business (installed_v3_cores())
			}
			$found[ $file ] = array(
				'slug'    => $file,
				'item_id' => self::CORE_IDS[ $folder ],
				'version' => $version,
				'beta'    => false,
				'license' => '',
			);
		}

		return $found;
	}

	/**
	 * The API's item id of a core on a stable site, for a plugin file; 0 for anything else.
	 *
	 * @param string $file
	 * @return int
	 */
	public static function stable_core_id( $file ) {
		$cores = is_string( $file ) ? self::stable_cores() : array();

		return isset( $cores[ $file ] ) ? $cores[ $file ]['item_id'] : 0;
	}

	/**
	 * Stable site: where the API has a 2.x build of a core that is newer than the installed one, offer it in place of
	 * WordPress.org's offer when that is older, or when it is a 3.x one (the 2.x fix is the safe update; the 3.x offer
	 * comes back once the fix is installed). Anything else leaves the transient as it was, so an empty, held, 3.x or
	 * older answer changes nothing.
	 *
	 * @param object       $transient The update_plugins transient data.
	 * @param object|false $entries   The API's answer for the cores (slug => entry object), as check_updates() returns it.
	 * @return object
	 */
	public static function choose_core_offers( $transient, $entries ) {
		if ( ! is_object( $transient ) || ! is_object( $entries ) || self::is_v3() ) {
			return $transient;
		}

		foreach ( self::stable_cores() as $file => $core ) {
			$info = isset( $entries->{$file} ) ? $entries->{$file} : null;
			if ( ! is_object( $info ) || empty( $info->new_version ) || ! is_scalar( $info->new_version ) || empty( $info->package ) || ! External_Updates_API::is_api_package( $info->package ) ) {
				continue;
			}

			$new = (string) $info->new_version;
			if ( (int) $new >= 3 || version_compare( $new, $core['version'], '<=' ) ) {
				continue; // only 2.x fixes come this way, and only newer ones
			}

			$kept = isset( $transient->response[ $file ] ) ? (array) $transient->response[ $file ] : array();
			if ( isset( $kept['new_version'] ) && is_scalar( $kept['new_version'] ) && (int) $kept['new_version'] < 3 && version_compare( $new, (string) $kept['new_version'], '<=' ) ) {
				continue; // WordPress.org's 2.x offer is as new or newer
			}

			foreach ( array( 'icons', 'banners' ) as $field ) {
				if ( isset( $info->{$field} ) ) {
					$info->{$field} = External_Updates_Admin::safe_unserialize( $info->{$field} );
				}
			}
			unset( $info->sections );
			$info->plugin = $file;
			if ( empty( $info->slug ) || $info->slug === $file ) {
				$info->slug = dirname( $file );
			}

			if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
				$transient->response = array();
			}
			$transient->response[ $file ] = $info;
			if ( isset( $transient->no_update[ $file ] ) ) {
				unset( $transient->no_update[ $file ] );
			}
		}

		return $transient;
	}

	/**
	 * Hook the warning under each core's row on the Plugins screen. Runs on load-plugins.php.
	 */
	public static function register_update_messages() {
		foreach ( array_keys( self::stable_cores() ) as $file ) {
			add_action( 'in_plugin_update_message-' . $file, array( __CLASS__, 'update_message' ), 10, 2 );
		}
	}

	/**
	 * Stable site: under a 3.x offer for a core that is below version 3, say that it is a major update that changes
	 * data and is not installed automatically, and lead to the upgrade screen when the site can use it.
	 *
	 * @param array  $plugin_data The plugin's data.
	 * @param object $response    The update offer.
	 */
	public static function update_message( $plugin_data, $response ) {
		$installed = isset( $plugin_data['Version'] ) ? (string) $plugin_data['Version'] : '';
		$new       = is_object( $response ) && isset( $response->new_version ) && is_scalar( $response->new_version ) ? (string) $response->new_version : '';

		if ( ! (bool) apply_filters( 'wp_easy_updates_v3_update_message', true, $plugin_data, $response ) || ! self::crosses_to_v3( $installed, $new ) ) {
			return;
		}

		echo '<br><strong>' . esc_html__( 'Version 3 is a major update: it changes the data of this site and cannot be undone. Take a backup first. It is never installed by automatic updates.', 'external-updates' ) . '</strong>';

		if ( '' !== External_Updates_API::request_token() && self::can_manage() ) {
			echo ' ' . esc_html__( 'Your other AyeCode plugins have to move to version 3 with it:', 'external-updates' ) . ' <a href="' . esc_url( self::upgrade_url() ) . '">' . esc_html__( 'use the upgrade screen', 'external-updates' ) . '</a>.';
		}
	}

	/* ---------------- the card ---------------- */

	/**
	 * The folders of the AyeCode core plugins.
	 *
	 * @return array
	 */
	public static function core_folders() {
		return (array) apply_filters( 'wp_easy_updates_v3_cores', array( 'geodirectory', 'userswp', 'invoicing', 'blockstrap-page-builder-blocks' ) );
	}

	/**
	 * Names of the AyeCode cores installed at version 3 or higher. On a site whose channel is stable that means the
	 * channel was lost (it returns to stable when a site is disconnected and connected again).
	 *
	 * @return array
	 */
	public static function installed_v3_cores() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$cores = self::core_folders();
		$found = array();

		foreach ( get_plugins() as $file => $data ) {
			if ( in_array( dirname( $file ), $cores, true ) && isset( $data['Version'] ) && (int) $data['Version'] >= 3 ) {
				$found[] = isset( $data['Name'] ) ? $data['Name'] : $file;
			}
		}

		return $found;
	}

	/**
	 * The plugins the last check said have a v3 build and that are still on an older version here, cores first (they
	 * migrate the data the add-ons then use), then the add-ons in the order the check gave them.
	 *
	 * @return array plugin file => snapshot row
	 */
	public static function pending_upgrades() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$items     = self::get_items();
		$installed = get_plugins();
		$cores     = array();
		$rest      = array();
		$folders   = array_values( self::core_folders() );

		foreach ( $items['plugins'] as $file => $item ) {
			if ( ! isset( $item['group'] ) || 'ready' !== $item['group'] || ! isset( $installed[ $file ] ) || empty( $item['v3_version'] ) ) {
				continue;
			}
			if ( version_compare( (string) $installed[ $file ]['Version'], (string) $item['v3_version'], '>=' ) ) {
				continue; // already there
			}

			$at = array_search( dirname( $file ), $folders, true );
			if ( false !== $at ) {
				$cores[ $at ][ $file ] = $item;
			} else {
				$rest[ $file ] = $item;
			}
		}

		ksort( $cores );
		$out = array();
		foreach ( $cores as $group ) {
			$out += $group;
		}

		return $out + $rest;
	}

	/**
	 * True unless this looks like a local, development or staging site.
	 *
	 * @return bool
	 */
	public static function looks_live() {
		if ( get_option( 'ayecode_connect_local_site' ) ) {
			return false; // how AyeCode Connect and the API flag a site they cannot reach from outside
		}
		if ( function_exists( 'wp_get_environment_type' ) && 'production' !== wp_get_environment_type() ) {
			return false;
		}

		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( '' === $host || 'localhost' === $host || filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP ) || preg_match( '/\.(local|localhost|test|example|invalid)$/', $host ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Everything the card shows, without markup, so another screen can draw it its own way.
	 *
	 * @return array visible (bool), view (intro|status), state, stale (bool), lost_cores (array), waiting (array of
	 *               names), pending (names still to update to v3), upgrade_url, updates_url, live (bool)
	 */
	public static function get_card_data() {
		$state = self::get_state();
		$token = '' !== External_Updates_API::request_token();
		$on_v3 = $token && 'v3' === $state['channel'];
		$lost  = $token && ! $on_v3 ? self::installed_v3_cores() : array();

		$waiting = array();
		if ( $on_v3 ) {
			$items = self::get_items();
			foreach ( $items['plugins'] as $item ) {
				if ( isset( $item['group'], $item['name'] ) && 'missing' === $item['group'] ) {
					$waiting[] = $item['name'];
				}
			}
		}

		return array(
			'visible'     => $token && self::can_manage() && self::syncs_here() && ( $state['eligible'] || $on_v3 || ! empty( $lost ) ),
			'view'        => $on_v3 ? 'status' : 'intro',
			'state'       => $state,
			'stale'       => time() - $state['time'] > self::STATE_TTL,
			'lost_cores'  => $lost,
			'waiting'     => $waiting,
			'pending'     => $on_v3 ? wp_list_pluck( self::pending_upgrades(), 'name' ) : array(),
			'upgrade_url' => self::upgrade_url(),
			'updates_url' => is_multisite() ? network_admin_url( 'update-core.php' ) : admin_url( 'update-core.php' ),
			'live'        => self::looks_live(),
		);
	}

	/**
	 * The AyeCode Connect on this site: 3 (built on the AyeCode Settings Framework), 2 (its own settings screen),
	 * or 0 when there is none.
	 *
	 * @return int
	 */
	public static function connect_generation() {
		if ( class_exists( 'AyeCode\\Connect\\Plugin' ) || ( defined( 'AYECODE_CONNECT_VERSION' ) && (int) AYECODE_CONNECT_VERSION >= 3 ) ) {
			return 3;
		}

		return ( defined( 'AYECODE_CONNECT_VERSION' ) || class_exists( 'AyeCode_Connect_Settings' ) ) ? 2 : 0;
	}

	/**
	 * Put the card on the settings screen of the AyeCode Connect that is present. Both screens draw the same card
	 * from the same data and send its steps to the same AJAX action; only the way the markup reaches the screen
	 * differs. Runs on plugins_loaded, when it is known which Connect there is.
	 */
	public static function register_screen() {
		if ( 3 === self::connect_generation() ) {
			// Connect 3: a section of its own on the framework screen, and the script that screen does not load.
			add_filter( 'ayecode_settings_framework_sections_' . self::CONNECT_PAGE, array( __CLASS__, 'add_section' ), 20, 3 );
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_for_framework' ) );
		} else {
			// Connect 2: printed inside the connected branch of its settings screen.
			add_action( 'ayecode_connect_settings_sections', array( __CLASS__, 'render_card' ) );
		}
	}

	/**
	 * Connect 2: print the card. Takes no arguments of its own, so it can be hooked to any other screen that loads
	 * Bootstrap 5 / AyeCode UI inside a `.bsui` wrapper.
	 */
	public static function render_card() {
		echo self::get_card(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts
	}

	/**
	 * Connect 3: add the card as a section of the AyeCode Settings Framework screen. It is a `custom_page` section
	 * (plain markup, no fields), so the framework has nothing of it to save into Connect's own option: the state
	 * stays with WP Easy Updates.
	 *
	 * @param array  $sections    The screen's sections.
	 * @param string $option_name The option the screen saves its fields in (not used: the card has no fields).
	 * @param string $page_slug   The screen's page slug.
	 * @return array
	 */
	public static function add_section( $sections, $option_name = '', $page_slug = '' ) {
		if ( ! is_array( $sections ) ) {
			return $sections;
		}

		$card = self::get_card( 'framework' );

		if ( '' !== $card ) {
			$sections[] = array(
				'id'           => 'exup_v3',
				'name'         => __( 'v3 beta', 'external-updates' ),
				'page_title'   => __( 'AyeCode v3 beta', 'external-updates' ),
				'icon'         => 'fa-solid fa-flask',
				'type'         => 'custom_page',
				'searchable'   => array( 'v3', 'beta', 'version 3', 'channel' ),
				'content_html' => $card,
			);
		}

		return $sections;
	}

	/**
	 * Connect 3: load the card's script on the Connect screen. When the mirror is old it also tells the script to
	 * confirm it with the API in the background, and to reload if the card has become available since.
	 *
	 * @param string $hook The admin page hook.
	 */
	public static function enqueue_for_framework( $hook = '' ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only decides whether a script is loaded.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		if ( self::CONNECT_PAGE !== $page || '' === External_Updates_API::request_token() || ! self::can_manage() || ! self::syncs_here() ) {
			return;
		}

		$data = self::get_card_data();

		self::enqueue_script();
		wp_add_inline_script(
			'exup-v3',
			'window.exupV3 = ' . wp_json_encode(
				array(
					'ajax'    => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( self::NONCE ),
					'refresh' => ! $data['visible'] && $data['stale'],
				)
			) . ';',
			'before'
		);
	}

	/**
	 * The card's script.
	 */
	protected static function enqueue_script() {
		wp_enqueue_script( 'exup-v3', plugin_dir_url( __FILE__ ) . 'js/external-updates-v3' . ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? '' : '.min' ) . '.js', array( 'jquery' ), WP_EASY_UPDATES_VERSION, true );
	}

	/**
	 * The card's markup. On Connect 2's screen, when there is nothing to show yet, only a hidden placeholder that
	 * asks the API once (at most every ten minutes) whether the beta has been allowed for this site since the last
	 * update check, so the card appears without waiting for the next one. (On Connect 3's screen the script does
	 * that without a placeholder, see enqueue_for_framework().)
	 *
	 * @param string $screen 'connect' for Connect 2's own screen, 'framework' for an AyeCode Settings Framework one.
	 * @return string
	 */
	public static function get_card( $screen = 'connect' ) {
		if ( '' === External_Updates_API::request_token() || ! self::can_manage() || ! self::syncs_here() ) {
			return '';
		}

		$data      = self::get_card_data();
		$framework = 'framework' === $screen;

		if ( ! $framework ) {
			self::enqueue_script();
		}

		$attrs = ' data-ajax="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" data-nonce="' . esc_attr( wp_create_nonce( self::NONCE ) ) . '" data-screen="' . esc_attr( $framework ? 'framework' : 'connect' ) . '" data-error="' . esc_attr__( 'Something went wrong, please try again.', 'external-updates' ) . '"';
		if ( $data['stale'] ) {
			$attrs .= ' data-refresh="1"';
		}

		if ( ! $data['visible'] ) {
			return $data['stale'] && ! $framework ? '<div class="exup-v3 d-none"' . $attrs . '></div>' : '';
		}

		// Connect 2 centres half width blocks on its screen; the framework gives the section its own full width pane.
		$html  = '<div class="exup-v3 card mw-100 p-0 ' . ( $framework ? 'm-0' : 'w-50 mx-auto mt-4 text-left text-start' ) . '"' . $attrs . '>';
		$html .= '<div class="card-body">';
		$html .= '<h2 class="h5 card-title mb-3">' . esc_html__( 'AyeCode v3 beta', 'external-updates' ) . '</h2>';
		$html .= '<div class="exup-v3-error alert alert-danger d-none" role="alert"></div>';
		$html .= '<div class="exup-v3-body">' . ( 'status' === $data['view'] ? self::view_status( $data ) : self::view_intro( $data ) ) . '</div>';
		$html .= '</div></div>';

		return $html;
	}

	/**
	 * A button that runs a step of the flow.
	 *
	 * @param string $step  check|switch|deactivate
	 * @param string $label
	 * @param string $class Bootstrap button classes.
	 * @param string $attrs Extra attributes, already escaped.
	 * @return string
	 */
	public static function button( $step, $label, $class = 'btn btn-primary', $attrs = '' ) {
		return '<button type="button" class="' . esc_attr( $class ) . '" data-exup-v3-step="' . esc_attr( $step ) . '"' . ( $attrs ? ' ' . $attrs : '' ) . '>' . esc_html( $label ) . '</button>';
	}

	/**
	 * State 1: what the beta is, and the button that starts the check.
	 *
	 * @param array $data get_card_data()
	 * @return string
	 */
	public static function view_intro( $data ) {
		$html = '';

		if ( ! empty( $data['lost_cores'] ) ) {
			$html .= '<div class="alert alert-warning" role="alert">';
			/* translators: %s: comma separated plugin names */
			$html .= esc_html( sprintf( __( 'This site runs a v3 version of %s but is no longer on the v3 beta channel, so it will not be offered v3 updates. That happens when a site is disconnected from AyeCode Connect and connected again. Check this site to put it back on the v3 beta.', 'external-updates' ), implode( ', ', $data['lost_cores'] ) ) );
			$html .= '</div>';
		}

		$html .= '<p>' . esc_html__( 'Version 3 is the next generation of GeoDirectory, UsersWP, GetPaid and BlockStrap, and you can try it on this site before it is released.', 'external-updates' ) . '</p>';
		$html .= '<p>' . esc_html__( 'It is a one-way upgrade meant for testing: once a site has moved to v3 it cannot go back to version 2.', 'external-updates' ) . '</p>';
		$html .= '<p class="mb-0">' . self::button( 'check', __( 'Check this site', 'external-updates' ) ) . '</p>';

		return $html;
	}

	/**
	 * State 4: the site is on the v3 beta. There is no way back, so there is no switch.
	 *
	 * @param array $data get_card_data()
	 * @return string
	 */
	public static function view_status( $data ) {
		$time = ! empty( $data['state']['channel_at'] ) ? strtotime( $data['state']['channel_at'] ) : 0;

		$html  = '<div class="alert alert-success" role="alert"><strong>' . esc_html__( 'This site is on the v3 beta', 'external-updates' ) . '</strong>';
		if ( $time ) {
			/* translators: %s: date */
			$html .= '<span class="d-block">' . esc_html( sprintf( __( 'Switched on %s.', 'external-updates' ), wp_date( get_option( 'date_format' ), $time ) ) ) . '</span>';
		}
		$html .= '</div>';

		$html .= '<p>' . esc_html__( 'The v3 versions of your plugins arrive as normal updates. The first update of each plugin to v3 is never installed automatically: you start it yourself.', 'external-updates' ) . '</p>';

		if ( ! empty( $data['waiting'] ) ) {
			$html .= '<p class="mb-1">' . esc_html__( 'Waiting for a v3 version (each one updates as soon as its v3 version is released, keep it deactivated until then):', 'external-updates' ) . '</p>';
			$html .= '<ul class="list-unstyled mb-4">';
			foreach ( $data['waiting'] as $name ) {
				$html .= '<li class="border-bottom py-2">' . esc_html( $name ) . '</li>';
			}
			$html .= '</ul>';
		}

		if ( ! empty( $data['pending'] ) ) {
			$html .= '<div class="alert alert-warning" role="alert"><strong>' . esc_html__( 'The upgrade is not finished', 'external-updates' ) . '</strong>';
			/* translators: %s: comma separated plugin names */
			$html .= '<span class="d-block">' . esc_html( sprintf( __( 'These plugins are still on version 2: %s.', 'external-updates' ), implode( ', ', $data['pending'] ) ) ) . '</span>';
			$html .= '<a class="btn btn-primary mt-2" href="' . esc_url( $data['upgrade_url'] ) . '">' . esc_html__( 'Finish the upgrade', 'external-updates' ) . '</a></div>';
		}

		$html .= '<p class="mb-0">';
		$html .= '<a class="btn btn-primary" href="' . esc_url( $data['updates_url'] ) . '">' . esc_html__( 'Go to Updates', 'external-updates' ) . '</a> ';
		$html .= self::button( 'check', __( 'Check again', 'external-updates' ), 'btn btn-outline-primary' );
		$html .= '</p>';

		return $html;
	}

	/**
	 * The lists of a check body (what will update, what has no v3 version yet, the requirements, the blockers), drawn
	 * for the card and for the upgrade screen alike.
	 *
	 * @param array  $check The API's check body (also what a refused switch carries).
	 * @param string $error A message to show above the result (a refusal).
	 * @return array html, can_switch (bool, the API allows it and nothing here contradicts it), failed (bool, a
	 *               requirement fails), ready (rows), active (rows that block the switch)
	 */
	public static function check_lists( $check, $error = '' ) {
		$rows = array( 'ready' => array(), 'missing' => array(), 'unchanged' => array() );
		foreach ( array_keys( $rows ) as $group ) {
			if ( ! empty( $check[ $group ] ) && is_array( $check[ $group ] ) ) {
				$rows[ $group ] = array_values( array_filter( array_map( array( __CLASS__, 'clean_row' ), $check[ $group ] ) ) );
			}
		}

		$active   = array();
		$inactive = array();
		foreach ( $rows['missing'] as $row ) {
			if ( $row['active'] ) {
				$active[] = $row;
			} else {
				$inactive[] = $row;
			}
		}

		$requirements = array();
		$failed       = false;
		if ( ! empty( $check['requirements'] ) && is_array( $check['requirements'] ) ) {
			foreach ( $check['requirements'] as $req ) {
				if ( ! is_array( $req ) ) {
					continue;
				}
				$req = array(
					'name'     => isset( $req['name'] ) && is_scalar( $req['name'] ) ? (string) $req['name'] : '',
					'required' => isset( $req['required'] ) && is_scalar( $req['required'] ) ? (string) $req['required'] : '',
					'current'  => isset( $req['current'] ) && is_scalar( $req['current'] ) ? (string) $req['current'] : '',
					'pass'     => ! empty( $req['pass'] ),
				);
				$failed         = $failed || ! $req['pass'];
				$requirements[] = $req;
			}
		}

		$can_switch = ! empty( $check['can_switch'] ) && ! $failed && empty( $active );
		// Plain rows that take their colours from the screen, so they read the same in light and dark colour modes.
		$item       = 'd-flex justify-content-between align-items-center border-bottom py-2';
		$html       = '';

		if ( '' !== $error ) {
			$html .= '<div class="alert alert-danger" role="alert">' . esc_html( $error ) . '</div>';
		}

		// Will update to v3.
		$html .= '<h3 class="h6">' . esc_html__( 'Will update to v3', 'external-updates' ) . '</h3>';
		if ( $rows['ready'] ) {
			$html .= '<ul class="list-unstyled mb-4">';
			foreach ( $rows['ready'] as $row ) {
				/* translators: 1: installed version, 2: v3 version */
				$versions = '' !== $row['installed'] ? sprintf( __( '%1$s to %2$s', 'external-updates' ), $row['installed'], $row['v3_version'] ) : $row['v3_version'];
				$html    .= '<li class="' . $item . '"><span class="mr-auto me-auto">' . esc_html( $row['name'] ) . '</span><span class="text-muted">' . esc_html( $versions ) . '</span></li>';
			}
			$html .= '</ul>';
		} else {
			$html .= '<p class="text-muted">' . esc_html__( 'None of the AyeCode plugins on this site has a v3 version yet.', 'external-updates' ) . '</p>';
		}

		// No v3 version yet.
		if ( $active || $inactive ) {
			$html .= '<h3 class="h6">' . esc_html__( 'No v3 version yet', 'external-updates' ) . '</h3>';
			$html .= '<p>' . esc_html__( 'These plugins do not work with v3 yet. Their features will be unavailable on this site until their v3 version is released, which will then arrive as a normal update.', 'external-updates' );
			if ( $active ) {
				$html .= ' <strong>' . esc_html__( 'Deactivate the active ones to continue.', 'external-updates' ) . '</strong>';
			}
			$html .= '</p><ul class="list-unstyled mb-4">';
			foreach ( $active as $row ) {
				$html .= '<li class="' . $item . '"><span class="mr-auto me-auto">' . esc_html( $row['name'] ) . ' <span class="badge bg-danger badge-danger">' . esc_html__( 'Active', 'external-updates' ) . '</span></span>';
				if ( is_multisite() ) {
					$html .= '<a class="btn btn-sm btn-outline-primary" href="' . esc_url( network_admin_url( 'plugins.php' ) ) . '">' . esc_html__( 'Deactivate on every site', 'external-updates' ) . '</a>';
				} elseif ( current_user_can( 'deactivate_plugin', $row['plugin'] ) ) {
					$html .= self::button( 'deactivate', __( 'Deactivate', 'external-updates' ), 'btn btn-sm btn-outline-primary', 'data-plugin="' . esc_attr( $row['plugin'] ) . '"' );
				}
				$html .= '</li>';
			}
			foreach ( $inactive as $row ) {
				$html .= '<li class="' . $item . '"><span class="mr-auto me-auto">' . esc_html( $row['name'] ) . '</span><span class="text-muted">' . esc_html__( 'Inactive, nothing to do', 'external-updates' ) . '</span></li>';
			}
			$html .= '</ul>';
		}

		// Requirements.
		if ( $requirements ) {
			$html .= '<h3 class="h6">' . esc_html__( 'Requirements', 'external-updates' ) . '</h3><ul class="list-unstyled mb-4">';
			foreach ( $requirements as $req ) {
				if ( '' === $req['required'] ) {
					$needs = __( 'no minimum version', 'external-updates' );
				} else {
					/* translators: %s: version number */
					$needs = sprintf( __( '%s or newer', 'external-updates' ), $req['required'] );
				}
				/* translators: %s: version number */
				$runs  = '' !== $req['current'] ? sprintf( __( 'this site runs %s', 'external-updates' ), $req['current'] ) : __( 'version of this site unknown', 'external-updates' );
				$html .= '<li class="' . $item . '"><span class="mr-auto me-auto">' . esc_html( $req['name'] . ': ' . $needs ) . ' <small class="text-muted">(' . esc_html( $runs ) . ')</small></span>';
				$html .= $req['pass']
					? '<span class="badge bg-success badge-success">' . esc_html__( 'Pass', 'external-updates' ) . '</span>'
					: '<span class="badge bg-danger badge-danger">' . esc_html__( 'Fail', 'external-updates' ) . '</span>';
				$html .= '</li>';
			}
			$html .= '</ul>';
		}

		if ( $rows['unchanged'] ) {
			/* translators: %s: comma separated plugin names */
			$html .= '<p class="small text-muted">' . esc_html( sprintf( __( 'Not affected: %s.', 'external-updates' ), implode( ', ', wp_list_pluck( $rows['unchanged'], 'name' ) ) ) ) . '</p>';
		}

		// Why the switch is not possible yet, in the API's words.
		if ( ! empty( $check['blockers'] ) && is_array( $check['blockers'] ) ) {
			$html .= '<div class="alert alert-warning" role="alert">';
			foreach ( $check['blockers'] as $blocker ) {
				if ( is_array( $blocker ) && isset( $blocker['message'] ) && is_scalar( $blocker['message'] ) ) {
					$html .= '<div>' . esc_html( (string) $blocker['message'] ) . '</div>';
				}
			}
			$html .= '</div>';
		}

		return array(
			'html'       => $html,
			'can_switch' => $can_switch,
			'failed'     => $failed,
			'ready'      => $rows['ready'],
			'active'     => $active,
		);
	}

	/**
	 * State 2: the result of the check. Moving on is the upgrade screen's job: the button here only leads to it.
	 *
	 * @param array  $check The API's check body.
	 * @param string $error A message to show above the result.
	 * @return string
	 */
	public static function view_check( $check, $error = '' ) {
		$lists = self::check_lists( $check, $error );
		$html  = '<div class="exup-v3-step-check">' . $lists['html'];

		$html .= '<p class="mb-0">' . self::button( 'check', __( 'Check again', 'external-updates' ), 'btn btn-outline-primary' ) . ' ';
		if ( ! $lists['failed'] ) {
			// A failed requirement is a hard stop: there is nothing to continue to.
			if ( $lists['can_switch'] ) {
				$html .= '<a class="btn btn-primary" href="' . esc_url( self::upgrade_url() ) . '">' . esc_html__( 'Upgrade to version 3', 'external-updates' ) . '</a>';
			} else {
				$html .= '<button type="button" class="btn btn-primary" disabled>' . esc_html__( 'Upgrade to version 3', 'external-updates' ) . '</button>';
			}
		}
		$html .= '</p></div>';

		return $html;
	}

	/**
	 * The address of the upgrade screen: the network admin on multisite.
	 *
	 * @return string
	 */
	public static function upgrade_url() {
		return add_query_arg( 'page', self::UPGRADE_PAGE, is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) );
	}

	/**
	 * The body after a request that failed before the API gave a result.
	 *
	 * @param WP_Error $error
	 * @param string   $retry_url Where "Check again" leads, when it is a page load (the upgrade screen); empty for the card's own step.
	 * @return string
	 */
	public static function view_error( $error, $retry_url = '' ) {
		if ( 'api_unauthorized' === $error->get_error_code() ) {
			$message = __( 'The update server did not recognise this site. Disconnect it from AyeCode Connect and connect it again.', 'external-updates' );
		} elseif ( in_array( $error->get_error_code(), array( 'api_error', 'no_token' ), true ) ) {
			$message = $error->get_error_message(); // the API's own words
		} else {
			$message = __( 'The update server could not be reached. Please try again in a few minutes.', 'external-updates' );
		}

		$again = '' !== $retry_url
			? '<a class="btn btn-outline-primary" href="' . esc_url( $retry_url ) . '">' . esc_html__( 'Check again', 'external-updates' ) . '</a>'
			: self::button( 'check', __( 'Check again', 'external-updates' ), 'btn btn-outline-primary' );

		return '<div class="alert alert-danger" role="alert">' . esc_html( $message ) . '</div><p class="mb-0">' . $again . '</p>';
	}

	/* ---------------- AJAX ---------------- */

	/**
	 * The card's AJAX steps: state (refresh the mirror), check, deactivate (a plugin with no v3 version). The switch is made by the upgrade screen.
	 * Every step needs the nonce and the right to update plugins (a network admin on multisite, on the main site).
	 */
	public static function ajax() {
		if ( ! self::can_manage() || ! self::syncs_here() ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'external-updates' ) ), 403 );
		}

		check_ajax_referer( self::NONCE, 'security' );

		$step = isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : '';

		if ( 'state' === $step ) {
			$state = self::get_state();
			if ( time() - $state['time'] > self::STATE_TTL ) {
				$check = self::check();
				if ( is_wp_error( $check ) ) {
					// Asked and got no answer: not again for ten minutes.
					$state['time'] = time();
					update_site_option( self::OPTION_STATE, $state );
				}
			}
			$screen = isset( $_POST['screen'] ) && 'framework' === sanitize_key( wp_unslash( $_POST['screen'] ) ) ? 'framework' : 'connect';
			wp_send_json_success( array( 'card' => self::get_card( $screen ) ) );
		}

		if ( 'deactivate' === $step ) {
			$file = isset( $_POST['plugin'] ) ? sanitize_text_field( wp_unslash( $_POST['plugin'] ) ) : '';

			if ( ! self::deactivate_missing( $file ) ) {
				wp_send_json_error( array( 'message' => __( 'This plugin cannot be deactivated from here. Deactivate it on the Plugins screen, then check again.', 'external-updates' ) ) );
			}

			$step = 'check';
		}

		if ( 'check' === $step ) {
			$check = self::check();

			if ( is_wp_error( $check ) ) {
				wp_send_json_success( array( 'html' => self::view_error( $check ) ) );
			}

			wp_send_json_success( array( 'html' => self::is_v3() ? self::view_status( self::get_card_data() ) : self::view_check( $check ) ) );
		}

		wp_send_json_error( array( 'message' => __( 'Unknown request.', 'external-updates' ) ), 400 );
	}

	/**
	 * Deactivate a plugin that has no v3 version yet. Only a plugin the last check listed as such, and only for
	 * someone who may deactivate it (never on multisite: the plugin may be active on any site of the network).
	 *
	 * @param string $file The plugin file.
	 * @return bool true if it was deactivated
	 */
	public static function deactivate_missing( $file ) {
		$plugins = get_plugins();
		$items   = self::get_items();

		if ( is_multisite() || ! is_string( $file ) || ! isset( $plugins[ $file ] ) || ! isset( $items['plugins'][ $file ]['group'] ) || 'missing' !== $items['plugins'][ $file ]['group'] || ! current_user_can( 'deactivate_plugin', $file ) ) {
			return false;
		}

		deactivate_plugins( $file );

		return true;
	}

	/**
	 * Throw away the cached update offers and check again now.
	 */
	public static function force_update_check() {
		if ( ! function_exists( 'wp_clean_plugins_cache' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! function_exists( 'wp_update_plugins' ) ) {
			require_once ABSPATH . WPINC . '/update.php';
		}

		wp_clean_plugins_cache( true );
		wp_update_plugins();
	}
}
