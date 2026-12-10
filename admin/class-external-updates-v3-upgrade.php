<?php
/**
 * WP Easy Updates: the upgrade screen of the AyeCode v3 channel.
 *
 * One page does what the v3 beta card used to spread over three steps: it shows what the API says about this site
 * (what will update to v3, what must be deactivated first, the PHP and WordPress requirements), asks for a backup
 * tick, switches the site to the v3 channel and then updates the plugins that have a v3 version, one per AJAX request
 * so no single request can time out. The cores go first (they migrate the data the add-ons then use), then the
 * add-ons. A plugin that fails does not stop the others: the page ends with a report and a button to retry the ones
 * that failed.
 *
 * The page slug is `ayecode-v3-upgrade`. AyeCode Connect links to it, so it must not change.
 *
 * @since 2.0.2
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class External_Updates_V3_Upgrade {

	/** The AJAX action of the screen. */
	const AJAX = 'exup_v3_upgrade';

	const NONCE = 'exup-v3-upgrade';

	/** The run in progress or the last one: queue (plugin file => name, from, to, status, message), time. */
	const OPTION_RUN = 'exup_v3_upgrade_run';

	/* ---------------- access ---------------- */

	/**
	 * Who may use the screen: the people who may update plugins (network admins on multisite), on the site that holds
	 * the channel.
	 *
	 * @return bool
	 */
	public static function can_manage() {
		return External_Updates_V3::can_manage() && External_Updates_V3::syncs_here();
	}

	/* ---------------- the page ---------------- */

	/**
	 * Register the page. It has no menu entry: it is reached from the card, from AyeCode Connect and from the update
	 * notices. On multisite it lives in the network admin.
	 */
	public static function register_menu() {
		if ( is_multisite() !== is_network_admin() ) {
			return;
		}

		$hook = add_submenu_page(
			'options.php',
			__( 'Upgrade to version 3', 'external-updates' ),
			'',
			is_multisite() ? 'manage_network_plugins' : 'update_plugins',
			External_Updates_V3::UPGRADE_PAGE,
			array( __CLASS__, 'render_page' )
		);

		// The page is drawn with AyeCode UI (Bootstrap) classes, and AyeCode UI only loads its styles on the screens
		// it is told about. Without this the page is unstyled and its hidden sections (d-none) show.
		if ( $hook ) {
			add_filter(
				'aui_screen_ids',
				function ( $ids ) use ( $hook ) {
					$ids   = (array) $ids;
					$ids[] = $hook;
					$ids[] = $hook . '-network';
					return $ids;
				}
			);
		}
	}

	/**
	 * Print the page.
	 */
	public static function render_page() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'external-updates' ), '', array( 'response' => 403 ) );
		}

		self::enqueue_script();

		$attrs = ' data-ajax="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" data-nonce="' . esc_attr( wp_create_nonce( self::NONCE ) ) . '"';
		$attrs .= ' data-error="' . esc_attr__( 'Something went wrong, please try again.', 'external-updates' ) . '"';
		$attrs .= ' data-plugins-url="' . esc_url( is_multisite() ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' ) ) . '"';

		echo '<div class="wrap"><div class="bsui"><div class="exup-v3-upgrade mw-100 pt-3"' . $attrs . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts
		echo '<h1 class="h3 mb-3">' . esc_html__( 'Upgrade to version 3', 'external-updates' ) . '</h1>';
		echo '<div class="exup-v3-error alert alert-danger d-none" role="alert"></div>';
		echo self::view_page(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts
		echo '<div class="exup-v3-progress d-none"><h2 class="h5">' . esc_html__( 'Updating', 'external-updates' ) . '</h2><ul class="list-unstyled mb-4 exup-v3-progress-list"></ul></div>';
		echo '<div class="exup-v3-report d-none"></div>';
		echo '</div></div></div>';
	}

	/**
	 * The script of the page.
	 */
	protected static function enqueue_script() {
		wp_enqueue_script( 'exup-v3-upgrade', plugin_dir_url( __FILE__ ) . 'js/external-updates-v3-upgrade' . ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? '' : '.min' ) . '.js', array( 'jquery' ), WP_EASY_UPDATES_VERSION, true );
		wp_localize_script(
			'exup-v3-upgrade',
			'exupV3Upgrade',
			array(
				'i18n' => array(
					'waiting'   => __( 'Waiting', 'external-updates' ),
					'updating'  => __( 'Updating', 'external-updates' ),
					'updated'   => __( 'Updated', 'external-updates' ),
					'failed'    => __( 'Failed', 'external-updates' ),
					'noAnswer'  => __( 'The site did not answer. Check the Plugins screen to see if it was updated, then retry.', 'external-updates' ),
					'nothing'   => __( 'There was nothing to update.', 'external-updates' ),
					'doneTitle' => __( 'Upgrade report', 'external-updates' ),
					'okTitle'   => __( 'Updated', 'external-updates' ),
					'badTitle'  => __( 'Failed', 'external-updates' ),
					'retry'     => __( 'Retry failed', 'external-updates' ),
					'plugins'   => __( 'Go to Plugins', 'external-updates' ),
				),
			)
		);
	}

	/**
	 * Everything above the progress list: the check, the backup tick and the button. Asks the API.
	 *
	 * @return string
	 */
	public static function view_page() {
		if ( '' === External_Updates_API::request_token() ) {
			return '<div class="alert alert-warning" role="alert">' . esc_html__( 'This site is not connected to AyeCode Connect, so it cannot be upgraded from here. Connect it first.', 'external-updates' ) . '</div>';
		}

		$check = External_Updates_V3::check();

		if ( is_wp_error( $check ) ) {
			return External_Updates_V3::view_error( $check, External_Updates_V3::upgrade_url() );
		}

		return self::view_check( $check );
	}

	/**
	 * The start state: the lists of the check, the backup tick and the button.
	 *
	 * @param array  $check The API's check body.
	 * @param string $error A message to show above the lists (a refusal).
	 * @return string
	 */
	public static function view_check( $check, $error = '' ) {
		$on_v3   = External_Updates_V3::is_v3();
		$pending = $on_v3 ? External_Updates_V3::pending_upgrades() : array();
		$html    = '<div class="exup-v3-start">';

		if ( $on_v3 ) {
			// Switched already (here, or by an older version of this plugin): what is left is the updating.
			$can    = ! empty( $pending );
			$html  .= '<div class="alert alert-success" role="alert"><strong>' . esc_html__( 'This site is on the v3 channel', 'external-updates' ) . '</strong></div>';
			$html  .= '<h3 class="h6">' . esc_html__( 'Will update to v3', 'external-updates' ) . '</h3>';
			if ( $pending ) {
				$html .= '<ul class="list-unstyled mb-4">';
				foreach ( $pending as $item ) {
					/* translators: 1: installed version, 2: v3 version */
					$versions = sprintf( __( '%1$s to %2$s', 'external-updates' ), $item['installed'], $item['v3_version'] );
					$html    .= '<li class="d-flex justify-content-between align-items-center border-bottom py-2"><span class="mr-auto me-auto">' . esc_html( $item['name'] ) . '</span><span class="text-muted">' . esc_html( $versions ) . '</span></li>';
				}
				$html .= '</ul>';
			} else {
				$html .= '<p class="text-muted">' . esc_html__( 'Every AyeCode plugin on this site that has a v3 version is up to date.', 'external-updates' ) . '</p>';
			}
		} else {
			$lists = External_Updates_V3::check_lists( $check, $error );
			$can   = $lists['can_switch'];
			$html .= '<p>' . esc_html__( 'Version 3 is the next generation of GeoDirectory, UsersWP, GetPaid and BlockStrap. The plugins below will be updated to it now, the core plugins first.', 'external-updates' ) . '</p>';
			$html .= $lists['html'];
		}

		if ( $can ) {
			$html .= self::view_confirm();
		}

		$html .= '<p class="mb-0">' . '<a class="btn btn-outline-primary" href="' . esc_url( External_Updates_V3::upgrade_url() ) . '">' . esc_html__( 'Check again', 'external-updates' ) . '</a> ';
		$html .= '<button type="button" class="btn btn-danger exup-v3-go" data-can="' . ( $can ? '1' : '0' ) . '" disabled>' . esc_html__( 'Upgrade to version 3', 'external-updates' ) . '</button></p>';
		$html .= '</div>';

		return $html;
	}

	/**
	 * The warning and the backup tick.
	 *
	 * @return string
	 */
	public static function view_confirm() {
		$html  = '<div class="alert alert-danger" role="alert">';
		$html .= '<strong>' . esc_html__( 'This cannot be undone.', 'external-updates' ) . '</strong> ';
		$html .= esc_html__( 'Version 3 changes the data of this site, and a v3 plugin cannot be taken back to version 2. Restoring a backup is the only way back.', 'external-updates' );
		if ( External_Updates_V3::looks_live() ) {
			$html .= '<span class="d-block mt-2"><strong>' . esc_html__( 'This looks like a live site.', 'external-updates' ) . '</strong> ' . esc_html__( 'Version 3 is still in beta and is meant for test and staging sites.', 'external-updates' ) . '</span>';
		}
		$html .= '</div>';
		$html .= '<div class="form-check mb-3">';
		$html .= '<input type="checkbox" class="form-check-input exup-v3-backup" id="exup-v3-backup">';
		$html .= '<label class="form-check-label" for="exup-v3-backup">' . esc_html__( 'I have a backup of this site', 'external-updates' ) . '</label>';
		$html .= '</div>';

		return $html;
	}

	/* ---------------- the run ---------------- */

	/**
	 * The run in progress or the last one.
	 *
	 * @return array queue (plugin file => name, from, to, status pending|done|failed, message), time
	 */
	public static function get_run() {
		$run = get_site_option( self::OPTION_RUN, array() );

		return array(
			'queue' => isset( $run['queue'] ) && is_array( $run['queue'] ) ? $run['queue'] : array(),
			'time'  => isset( $run['time'] ) ? (int) $run['time'] : 0,
		);
	}

	/**
	 * @param array $run As get_run().
	 */
	protected static function save_run( $run ) {
		$run['time'] = time();
		update_site_option( self::OPTION_RUN, $run );
	}

	/**
	 * Start a run: the plugins to update, in the order they are updated in (cores first), all pending.
	 *
	 * @param array $pending External_Updates_V3::pending_upgrades()
	 * @return array the run
	 */
	public static function new_run( $pending ) {
		$run = array( 'queue' => array(), 'time' => time() );

		foreach ( $pending as $file => $item ) {
			$run['queue'][ $file ] = array(
				'name'    => $item['name'],
				'from'    => $item['installed'],
				'to'      => $item['v3_version'],
				'status'  => 'pending',
				'message' => '',
			);
		}

		self::save_run( $run );

		return $run;
	}

	/**
	 * What the page needs to draw a queue: the plugin files still to do, in order.
	 *
	 * @param array  $run    As get_run().
	 * @param string $status Only the items in this status.
	 * @return array list of arrays with plugin, name, from, to
	 */
	public static function queue_list( $run, $status = 'pending' ) {
		$list = array();

		foreach ( $run['queue'] as $file => $item ) {
			if ( $item['status'] === $status ) {
				$list[] = array( 'plugin' => $file, 'name' => $item['name'], 'from' => $item['from'], 'to' => $item['to'] );
			}
		}

		return $list;
	}

	/**
	 * Count a run.
	 *
	 * @param array $run As get_run().
	 * @return array updated (names), failed (name => message), pending (names)
	 */
	public static function summary( $run ) {
		$out = array( 'updated' => array(), 'failed' => array(), 'pending' => array() );

		foreach ( $run['queue'] as $item ) {
			if ( 'done' === $item['status'] ) {
				$out['updated'][] = $item['name'];
			} elseif ( 'failed' === $item['status'] ) {
				$out['failed'][ $item['name'] ] = $item['message'];
			} else {
				$out['pending'][] = $item['name'];
			}
		}

		return $out;
	}

	/**
	 * Record how one plugin of the run went. A failure never stops the run: the next plugin is simply asked for.
	 *
	 * @param array  $run     As get_run().
	 * @param string $file    The plugin file.
	 * @param bool   $ok
	 * @param string $message The error, for a failure.
	 * @return array the run
	 */
	public static function record( $run, $file, $ok, $message = '' ) {
		if ( isset( $run['queue'][ $file ] ) ) {
			$run['queue'][ $file ]['status']  = $ok ? 'done' : 'failed';
			$run['queue'][ $file ]['message'] = $ok ? '' : $message;
		}

		return $run;
	}

	/**
	 * Update one plugin with WordPress's own upgrader and a quiet skin, and keep it active if it was.
	 *
	 * @param string $file The plugin file.
	 * @param string $to   The version the check promised (a plugin already at it counts as done).
	 * @return array ok (bool), message (string), version (string, the installed one afterwards)
	 */
	public static function update_plugin( $file, $to = '' ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . WPINC . '/update.php';

		wp_raise_memory_limit( 'admin' );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a host may forbid it
		}

		$version_of = function () use ( $file ) {
			wp_clean_plugins_cache( false );
			$plugins = get_plugins();

			return isset( $plugins[ $file ]['Version'] ) ? (string) $plugins[ $file ]['Version'] : '';
		};

		$have = $version_of();
		if ( '' === $have ) {
			return array( 'ok' => false, 'message' => __( 'This plugin is not installed any more.', 'external-updates' ), 'version' => '' );
		}
		if ( '' !== $to && version_compare( $have, $to, '>=' ) ) {
			return array( 'ok' => true, 'message' => '', 'version' => $have ); // already there (a retry after a lost answer)
		}

		$was_active = is_plugin_active( $file );
		$network    = is_multisite() && is_plugin_active_for_network( $file );

		// The update has to be offered: the switch asked for a fresh update check, but the offer may have gone since.
		$offers = get_site_transient( 'update_plugins' );
		if ( empty( $offers->response[ $file ] ) ) {
			External_Updates_V3::force_update_check();
			$offers = get_site_transient( 'update_plugins' );
		}
		if ( empty( $offers->response[ $file ] ) || empty( $offers->response[ $file ]->package ) ) {
			return array( 'ok' => false, 'message' => __( 'The update server did not offer a version 3 download for this plugin. Please try again in a few minutes.', 'external-updates' ), 'version' => $have );
		}

		require_once ABSPATH . 'wp-admin/includes/class-wp-ajax-upgrader-skin.php';
		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$result   = $upgrader->upgrade( $file );

		$message = '';
		if ( is_wp_error( $skin->result ) ) {
			$message = $skin->result->get_error_message();
		} elseif ( $skin->get_errors()->has_errors() ) {
			$message = $skin->get_error_messages();
		} elseif ( is_wp_error( $result ) ) {
			$message = $result->get_error_message();
		} elseif ( false === $result ) {
			$message = __( 'Unable to connect to the filesystem. Please confirm your credentials or update this plugin from the Plugins screen.', 'external-updates' );
		} elseif ( ! $result ) {
			$message = __( 'The plugin could not be updated.', 'external-updates' );
		}

		$now = $version_of();

		if ( '' !== $message ) {
			return array( 'ok' => false, 'message' => trim( wp_strip_all_tags( $message ) ), 'version' => $now );
		}

		// WordPress puts an active plugin back after its update. If it did not, do it here, so the site is not left without it.
		if ( $was_active && ! is_plugin_active( $file ) ) {
			$activated = activate_plugin( $file, '', $network, true );
			if ( is_wp_error( $activated ) ) {
				return array( 'ok' => false, 'message' => sprintf( /* translators: %s: error */ __( 'Updated, but it could not be activated again: %s', 'external-updates' ), wp_strip_all_tags( $activated->get_error_message() ) ), 'version' => $now );
			}
		}

		return array( 'ok' => true, 'message' => '', 'version' => $now );
	}

	/* ---------------- AJAX ---------------- */

	/**
	 * The AJAX steps of the screen: start (switch the site and queue the updates), update (one plugin of the queue),
	 * retry (queue the failed ones again), deactivate (a plugin with no v3 version). Every step needs the right to
	 * update plugins (a network admin on multisite, on the main site) and the nonce.
	 */
	public static function ajax() {
		if ( ! self::can_manage() ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'external-updates' ) ), 403 );
		}

		check_ajax_referer( self::NONCE, 'security' );

		$step = isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : '';

		if ( 'deactivate' === $step ) {
			$file = isset( $_POST['plugin'] ) ? sanitize_text_field( wp_unslash( $_POST['plugin'] ) ) : '';

			if ( ! External_Updates_V3::deactivate_missing( $file ) ) {
				wp_send_json_error( array( 'message' => __( 'This plugin cannot be deactivated from here. Deactivate it on the Plugins screen, then check again.', 'external-updates' ) ) );
			}

			wp_send_json_success( array( 'reload' => true ) );
		}

		if ( 'start' === $step ) {
			if ( empty( $_POST['confirm'] ) ) {
				wp_send_json_error( array( 'message' => __( 'Confirm that you have a backup first.', 'external-updates' ) ) );
			}

			if ( ! External_Updates_V3::is_v3() ) {
				$result = External_Updates_V3::switch_channel();

				if ( is_wp_error( $result ) ) {
					$body = $result->get_error_data();
					// A refusal (not eligible, nothing ready, requirements, an active plugin with no v3 version) comes
					// with the whole check, so the lists are drawn again under its message.
					if ( 'api_error' === $result->get_error_code() && is_array( $body ) && isset( $body['ready'] ) ) {
						wp_send_json_success( array( 'html' => self::view_check( $body, $result->get_error_message() ) ) );
					}
					wp_send_json_success( array( 'html' => External_Updates_V3::view_error( $result, External_Updates_V3::upgrade_url() ) ) );
				}

				if ( ! External_Updates_V3::is_v3() ) {
					wp_send_json_success( array( 'html' => External_Updates_V3::view_error( new WP_Error( 'api_bad_answer', 'Unexpected answer' ), External_Updates_V3::upgrade_url() ) ) );
				}
			}

			// The channel has changed: a fresh update check makes the v3 builds known before anything is downloaded.
			External_Updates_V3::force_update_check();

			$run = self::new_run( External_Updates_V3::pending_upgrades() );

			wp_send_json_success( array( 'queue' => self::queue_list( $run ) ) );
		}

		if ( 'update' === $step ) {
			$file = isset( $_POST['plugin'] ) ? sanitize_text_field( wp_unslash( $_POST['plugin'] ) ) : '';
			$run  = self::get_run();

			// Only a plugin this site's own run queued, and only on the v3 channel: nothing the browser names is trusted.
			if ( ! External_Updates_V3::is_v3() || ! isset( $run['queue'][ $file ] ) ) {
				wp_send_json_error( array( 'message' => __( 'This plugin is not part of the upgrade.', 'external-updates' ) ), 400 );
			}

			if ( 'done' !== $run['queue'][ $file ]['status'] ) {
				$outcome = self::update_plugin( $file, $run['queue'][ $file ]['to'] );
				$run     = self::record( $run, $file, $outcome['ok'], $outcome['message'] );
				self::save_run( $run );
			}

			wp_send_json_success(
				array(
					'plugin'  => $file,
					'name'    => $run['queue'][ $file ]['name'],
					'status'  => $run['queue'][ $file ]['status'],
					'message' => $run['queue'][ $file ]['message'],
					'summary' => self::summary( $run ),
				)
			);
		}

		if ( 'retry' === $step ) {
			$run = self::get_run();

			foreach ( $run['queue'] as $file => $item ) {
				if ( 'failed' === $item['status'] ) {
					$run['queue'][ $file ]['status']  = 'pending';
					$run['queue'][ $file ]['message'] = '';
				}
			}
			self::save_run( $run );

			wp_send_json_success( array( 'queue' => self::queue_list( $run ) ) );
		}

		wp_send_json_error( array( 'message' => __( 'Unknown request.', 'external-updates' ) ), 400 );
	}
}
