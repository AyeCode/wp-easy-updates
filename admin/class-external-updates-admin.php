<?php
/**
 * The admin-specific functionality of the plugin.
 *
 * @link       http://ayecode.io/
 * @since      1.0.0
 *
 * @package    External_Updates
 * @subpackage External_Updates/admin
 */

/**
 * The admin-specific functionality of the plugin.
 *
 * Defines the plugin name, version, and two examples hooks for how to
 * enqueue the admin-specific stylesheet and JavaScript.
 *
 * @package    External_Updates
 * @subpackage External_Updates/admin
 * @author     Stiofan O'Connor <info@ayecode.io>
 */
class External_Updates_Admin {

	/**
	 * The ID of this plugin.
	 *
	 * @since    1.0.0
	 * @access   private
	 * @var      string $plugin_name The ID of this plugin.
	 */
	private $plugin_name;

	/**
	 * The version of this plugin.
	 *
	 * @since    1.0.0
	 * @access   private
	 * @var      string $version The current version of this plugin.
	 */
	private $version;

	/**
	 * Flag if plugin update check has run.
	 *
	 * @since    1.0.0
	 * @access   private
	 * @var      bool $has_plugin_check_run If plugin check has run.
	 */
	private $has_plugin_check_run;

	/**
	 * The store and item id of an add-on being installed from an AyeCode extensions screen (settings framework), for
	 * the plugins_api/themes_api lookup that install makes. Null otherwise.
	 *
	 * @var array|null
	 */
	private $extension_install = null;

	/**
	 * Version info fetched in this request, per type, replayed on later filter runs.
	 *
	 * @var array
	 */
	private $version_info_cache = array();

	/**
	 * The API's answer for the cores of a stable site, asked for once per request: null if not asked yet, false if
	 * there was no answer.
	 *
	 * @var object|false|null
	 */
	private $core_info = null;

	/**
	 * Flag if theme update check has run.
	 *
	 * @since    1.0.5
	 * @access   private
	 * @var      bool $has_plugin_check_run If theme check has run.
	 */
	private $has_theme_check_run;

	/**
	 * Set if we are inside the upgrader class.
	 *
	 * @var bool
	 */
	private static $_upgrade = FALSE;

	/**
	 * API package links handed out by plugins_api / themes_api in this request, so an install can ask for a fresh one.
	 *
	 * @var array package url => array( item_id, license )
	 */
	private $install_packages = array();

	/**
	 * Why the API refused a download link for the item being updated now (its own message, e.g. not activated for
	 * this domain, expired). Set by fresh_package_options() and shown by update_errors() in place of the generic text.
	 *
	 * @var string
	 */
	private $package_error = '';

	/**
	 * True when $package_error is the whole story and nothing about licence keys should follow it: a plugin held on
	 * the v3 channel, or a v3 channel plugin with no licence at all (the free cores).
	 *
	 * @since 2.0.2
	 * @var bool
	 */
	private $package_error_plain = false;

	/**
	 * Core's no_package string per upgrader, before update_errors() adds to it, so a bulk update can show each
	 * item's own reason.
	 *
	 * @var array spl_object_hash => string
	 */
	private $no_package_base = array();

	/**
	 * Initialize the class and set its properties.
	 *
	 * @since    1.0.0
	 *
	 * @param      string $plugin_name The name of this plugin.
	 * @param      string $version     The version of this plugin.
	 */
	public function __construct( $plugin_name, $version ) {
		$this->plugin_name          = $plugin_name;
		$this->version              = $version;
		$this->has_plugin_check_run = false;
		$this->has_theme_check_run  = false;
	}

	/**
	 * Register the stylesheets for the amin area.
	 *
	 * @since    1.0.0
	 */
	public function enqueue_styles() {
		/**
		 * This function is provided for demonstration purposes only.
		 *
		 * An instance of this class should be passed to the run() function
		 * defined in External_Updates_Loader as all of the hooks are defined
		 * in that particular class.
		 *
		 * The External_Updates_Loader will then create the relationship
		 * between the defined hooks and the functions defined in this
		 * class.
		 */
		wp_enqueue_style( $this->plugin_name, plugin_dir_url( __FILE__ ) . 'css/external-updates-admin.css', array(), $this->version, 'all' );
	}

	/**
	 * Register the JavaScript for the admin area.
	 *
	 * @since    1.0.0
	 */
	public function enqueue_scripts() {
		$suffix = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? '' : '.min';

		/**
		 * This function is provided for demonstration purposes only.
		 *
		 * An instance of this class should be passed to the run() function
		 * defined in External_Updates_Loader as all of the hooks are defined
		 * in that particular class.
		 *
		 * The External_Updates_Loader will then create the relationship
		 * between the defined hooks and the functions defined in this
		 * class.
		 */
		wp_enqueue_script( $this->plugin_name, plugin_dir_url( __FILE__ ) . 'js/external-updates-admin' . $suffix . '.js', array( 'jquery' ), $this->version, false );
	}

	/**
	 * Get the saved licence keys.
	 *
	 * @since 1.0.1
	 * @param bool $network If network settings should be used.
	 * @return array The array of licence information.
	 */
	public function get_keys( $network = false ) {
		if ( is_network_admin() ) {
			$network = true;
		}

		if ( $network ) {
			$keys = get_site_option( 'exup_keys', array() );
		} else {
			$keys = get_option( 'exup_keys', array() );
		}

		return is_array( $keys ) ? $keys : array();
	}

	/**
	 * Sanitize a comma separated list of EDD item IDs.
	 *
	 * @since 1.1.24
	 * @param string|array $item_ids The item IDs.
	 * @return array The array of positive integer item IDs.
	 */
	public function sanitize_item_ids( $item_ids ) {
		if ( ! is_array( $item_ids ) ) {
			$item_ids = explode( ',', (string) $item_ids );
		}

		return array_values( array_filter( array_map( 'sanitize_text_field', $item_ids ) ) );
	}

	/**
	 * Sanitize a membership licence domain so it can only ever be a plain host name.
	 *
	 * @since 1.1.24
	 * @param string $domain The domain name.
	 * @return string The domain or empty string if not valid.
	 */
	public function sanitize_membership_domain( $domain ) {
		$domain = strtolower( trim( sanitize_text_field( (string) $domain ) ) );

		// Membership keys only exist on AyeCode's own stores; anything else (paths, ports, IPs) is refused.
		if ( ! preg_match( '/^[a-z0-9.-]+$/', $domain ) || ! External_Updates_API::is_ours( 'https://' . $domain ) ) {
			return '';
		}

		return $domain;
	}

	/**
	 * Handel ajax actions for licence activation.
	 *
	 * @since 1.0
	 */
	public function ajax_handler() {
		global $wpdb;

		// security checks
		if ( ! current_user_can( is_multisite() ? 'manage_network_plugins' : 'update_plugins' ) ) {
			wp_die();
		}

		check_ajax_referer( 'exup-ajax-security', 'security' );

		if ( isset( $_POST['exup_action'] ) && $_POST['exup_action'] == 'activate_key' ) {
			$key     = isset( $_POST['exup_key'] ) ? sanitize_text_field( $_POST['exup_key'] ) : '';
			$package = '';

			if ( isset( $_POST['exup_plugin'] ) && $_POST['exup_plugin'] ) {
				$package = sanitize_text_field( $_POST['exup_plugin'] );
				$type    = 'plugin';
			} elseif ( isset( $_POST['exup_theme'] ) && $_POST['exup_theme'] ) {
				$package = sanitize_text_field( $_POST['exup_theme'] );
				$type    = 'theme';
			}

			if ( $key && $package ) {
				$activate = $this->activate_licence( $package, $key, $type );

				echo wp_json_encode( $activate );
			}
		} elseif ( isset( $_POST['exup_action'] ) && $_POST['exup_action'] == 'deactivate_key' ) {
			$key     = isset( $_POST['exup_key'] ) ? sanitize_text_field( $_POST['exup_key'] ) : '';
			$package = '';

			if ( isset( $_POST['exup_plugin'] ) && $_POST['exup_plugin'] ) {
				$package = sanitize_text_field( $_POST['exup_plugin'] );
				$type    = 'plugin';
			} elseif ( isset( $_POST['exup_theme'] ) && $_POST['exup_theme'] ) {
				$package = sanitize_text_field( $_POST['exup_theme'] );
				$type    = 'theme';
			}

			if ( $key && $package ) {
				$activate = $this->deactivate_licence( $package, $key, $type );

				echo wp_json_encode( $activate );
			}
		} elseif ( isset( $_POST['exup_action'] ) && $_POST['exup_action'] == 'activate_membership_key' ) {
			$key      = isset( $_POST['exup_key'] ) ? sanitize_text_field( $_POST['exup_key'] ) : '';
			$package  = '';
			$item_ids = isset( $_POST['exup_item_ids'] ) ? $this->sanitize_item_ids( wp_unslash( $_POST['exup_item_ids'] ) ) : array();

			if ( isset( $_POST['exup_domain'] ) && $_POST['exup_domain'] ) {
				$package = $this->sanitize_membership_domain( wp_unslash( $_POST['exup_domain'] ) );
			}

			if ( $key && $package && ! empty( $item_ids ) ) {
				$activate = $this->activate_membership_licence( $package, $key, $item_ids );

				echo wp_json_encode( $activate );
			}

		} elseif ( isset( $_POST['exup_action'] ) && $_POST['exup_action'] == 'deactivate_membership_key' ) {
			$key    = isset( $_POST['exup_key'] ) ? sanitize_text_field( $_POST['exup_key'] ) : '';
			$package = '';
			$item_ids = isset( $_POST['exup_item_ids'] ) ? $this->sanitize_item_ids( wp_unslash( $_POST['exup_item_ids'] ) ) : array();

			if ( isset( $_POST['exup_domain'] ) && $_POST['exup_domain'] ) {
				$package = $this->sanitize_membership_domain( wp_unslash( $_POST['exup_domain'] ) );
			}

			if ( $key && $package && ! empty( $item_ids ) ) {
				$activate = $this->deactivate_membership_licence( $package, $key, $item_ids );

				echo wp_json_encode( $activate );
			}
		}

		wp_die();
	}

	/**
	 * Activate the plugin with the EDD install.
	 *
	 * @param $plugin string The plugin slug.
	 * @param $key    string The plugin licence key.
	 *
	 * @return array|bool
	 */
	public function activate_licence( $package, $key, $type, $update_url = '', $update_id = '' ) {
		if ( $type == 'plugin' ) {
			$packages = get_plugins();
		} else {
			$packages = $this->get_packages_for_update( 'theme' );
		}

		if ( $update_url && $update_id ) {
		} else {
			if ( ! isset( $packages[ $package ]  ) ) {
				return false;
			}

			$product    = $packages[ $package ];
			$update_url = isset( $product['Update URL'] ) ? $product['Update URL'] : '';
			$update_id  = isset( $product['Update ID'] ) ? $product['Update ID'] : '';
		}

		if ( ! $update_url || ! $update_id ) {
			return false;
		}

		// 2.0: AyeCode products activate through api.ayecode.io; the response also carries the site token.
		if ( External_Updates_API::is_ours( $update_url ) && ! External_Updates_API::is_down() ) {
			$licence_data = External_Updates_API::activate( $key, array( $update_id ) );
			if ( ! is_wp_error( $licence_data ) ) {
				if ( ! empty( $licence_data->success ) ) {
					$this->store_activation_result( $package, $key, $licence_data );
					return array( 'success' => __( 'Licence activated!', 'external-updates' ) );
				}
				return array( 'error' => $this->api_activation_error( $licence_data ) );
			}
		}

		// data to send in our API request
		$api_params = array(
			'edd_action' => 'activate_license',
			'license'    => $key,
			'item_id'    => $update_id, // The name or ID of our product in EDD
			'url'        => home_url()
		);

		// Call the custom API.
		$response = wp_remote_post( $update_url, array(
			'timeout'   => 15,
			'sslverify' => WP_EASY_UPDATES_SSL_VERIFY,
			'body'      => $api_params
		) );

		// Make sure the response came back okay
		if ( is_wp_error( $response ) ) {
			return array('error' => $response->get_error_message( ) );
		} else {
			// Decode the license data
			$licence_data_json = wp_remote_retrieve_body( $response );
			$licence_data      = json_decode( $licence_data_json );

			if ( ! is_object( $licence_data ) || ! isset( $licence_data->license ) ) {
				return array( 'error' => __( 'Something went wrong!', 'external-updates' ) );
			}

			if ( $licence_data->license == 'valid' ) {
				$keys = $this->get_keys();
				$licence_data->key = $key;
				$keys[ $package ]   = $licence_data;
				$this->update_keys($keys);

				return array( 'success' => __( 'Licence activated!', 'external-updates' ) );
			} elseif ( $licence_data->license == 'invalid' ) {
				return array( 'error' => __( 'Licence key is invalid', 'external-updates' ) );
			} else {
				return array( 'error' => __( 'Something went wrong!', 'external-updates' ) );
			}
		}
	}

	/**
	 * Activate the plugin with the EDD install.
	 *
	 * @param $plugin string The plugin slug.
	 * @param $key    string The plugin licence key.
	 *
	 * @return array|bool
	 */
	public function activate_membership_licence( $domain, $key, $item_ids ) {
		$domain   = $this->sanitize_membership_domain( $domain );
		$item_ids = $this->sanitize_item_ids( $item_ids );

		// @todo remove this once keys are in core plugins
		##########################################################
		######### < Temp Fix for Lifetime membership keys ########
		##########################################################
		if ( $domain == 'wpgeodirectory.com' && ! empty( $item_ids ) ) {
			$item_ids[] = '807546';
		} elseif ( $domain == 'userswp.io' && ! empty( $item_ids ) ) {
			$item_ids[] = '20570';
		} elseif ( $domain == 'wpinvoicing.com' && ! empty( $item_ids ) ) {
			$item_ids[] = '12351';
		}
		##########################################################
		######### Temp Fix for Lifetime membership keys /> #######
		##########################################################

		if ( ! $domain || empty( $item_ids ) ) {
			return false;
		}

		$update_url = "https://" . $domain;
		$error      = array( 'error' => __( 'Something went wrong!', 'external-updates' ) );

		// 2.0: all item ids in one API call.
		if ( External_Updates_API::is_ours( $update_url ) && ! External_Updates_API::is_down() ) {
			$licence_data = External_Updates_API::activate( $key, $item_ids );
			if ( ! is_wp_error( $licence_data ) ) {
				if ( ! empty( $licence_data->success ) ) {
					$this->store_activation_result( $domain, $key, $licence_data );
					return array( 'success' => __( 'Licence activated!', 'external-updates' ) );
				}
				return array( 'error' => $this->api_activation_error( $licence_data ) );
			}
		}

		foreach( $item_ids as $item_id ) {
			// Data to send in our API request
			$api_params = array(
				'edd_action' => 'activate_license',
				'license'    => $key,
				'item_id'    => $item_id, // The name or ID of our product in EDD
				'url'        => home_url()
			);

			// Call the custom API.
			$response = wp_remote_post( $update_url, array(
				'timeout'   => 15,
				'sslverify' => WP_EASY_UPDATES_SSL_VERIFY,
				'body'      => $api_params
			) );

			// make sure the response came back okay
			if ( is_wp_error( $response ) ) {
				return array( 'error' => $response->get_error_message() );
			} else {
				// decode the license data
				$licence_data_json = wp_remote_retrieve_body( $response );
				$licence_data      = json_decode( $licence_data_json );

				if ( ! is_object( $licence_data ) || ! isset( $licence_data->license ) ) {
					continue;
				}

				if ( $licence_data->license == 'valid' ) {
					$keys              = $this->get_keys();
					$licence_data->key = $key;
					$keys[ $domain ]   = $licence_data;

					$this->update_keys($keys);

					return array( 'success' => __( 'Licence activated!', 'external-updates' ) );
				} elseif ( $licence_data->license == 'invalid' ) {
					$error = array( 'error' => __( 'Licence key is invalid', 'external-updates' ) );
				} else {
					$error = array( 'error' => __( 'Something went wrong!', 'external-updates' ) );
				}
			}
		}

		return $error;
	}

	/**
	 * Deactivate the plugin with the EDD install.
	 *
	 * @param $plugin string The plugin slug.
	 * @param $key    string The plugin licence key.
	 *
	 * @return array|bool
	 */
	public function deactivate_membership_licence( $domain, $key, $item_ids ) {
		$domain   = $this->sanitize_membership_domain( $domain );
		$item_ids = $this->sanitize_item_ids( $item_ids );

		// @todo remove this once keys are in core plugins
		##########################################################
		######### < Temp Fix for Lifetime membership keys ########
		##########################################################
		if ( $domain == 'wpgeodirectory.com' && ! empty( $item_ids ) ) {
			$item_ids[] = '807546';
		} elseif ( $domain == 'userswp.io' && ! empty( $item_ids ) ) {
			$item_ids[] = '20570';
		} elseif ( $domain == 'wpinvoicing.com' && ! empty( $item_ids ) ) {
			$item_ids[] = '12351';
		}
		##########################################################
		######### Temp Fix for Lifetime membership keys /> #######
		##########################################################

		if ( ! $domain || empty( $item_ids ) ) {
			return false;
		}

		$update_url = "https://" . $domain;
		$error      = array( 'error' => __( 'Something went wrong!', 'external-updates' ) );

		// 2.0: one API call; the key is removed locally either way.
		if ( External_Updates_API::is_ours( $update_url ) && ! External_Updates_API::is_down() ) {
			$licence_data = External_Updates_API::deactivate( $key );
			if ( ! is_wp_error( $licence_data ) ) {
				$keys = $this->get_keys();
				unset( $keys[ $domain ] );
				$this->update_keys( $keys );
				return ! empty( $licence_data->success ) ? array( 'success' => __( 'Licence deactivated!', 'external-updates' ) ) : array( 'error' => __( 'Licence was not active on this site.', 'external-updates' ) );
			}
		}

		foreach( $item_ids as $item_id ) {
			// data to send in our API request
			$api_params = array(
				'edd_action' => 'deactivate_license',
				'license'    => $key,
				'item_id'    => $item_id, // the name or ID of our product in EDD
				'url'        => home_url()
			);

			// Call the custom API.
			$response = wp_remote_post( $update_url, array(
				'timeout'   => 15,
				'sslverify' => WP_EASY_UPDATES_SSL_VERIFY,
				'body'      => $api_params
			) );

			// make sure the response came back okay
			if ( is_wp_error( $response ) ) {
				return array('error' => $response->get_error_message( ) );
			} else {
				// decode the license data
				$licence_data_json = wp_remote_retrieve_body( $response );
				$licence_data      = json_decode( $licence_data_json );

				if ( ! is_object( $licence_data ) || ! isset( $licence_data->license ) ) {
					continue;
				}

				if ( $licence_data->license == 'deactivated' ) {
					// we remove the licence no matter the response so a new one can be added
					$keys              = $this->get_keys();
					$licence_data->key = $key;
					unset( $keys[ $domain] );

					$this->update_keys( $keys );

					return array( 'success' => __( 'Licence deactivated!', 'external-updates' ) );
				} elseif ( $licence_data->license == 'invalid' ) {
					$error = array( 'error' => __( 'Licence key is invalid', 'external-updates' ) );
				} else {
					$error = array( 'error' => __( 'Something went wrong!', 'external-updates' ) );
				}
			}
		}

		return $error;
	}

	/**
	 * Store an API activation under the package (or membership domain) slug, without the site token.
	 */
	public function store_activation_result( $slug, $key, $licence_data ) {
		$keys = $this->get_keys();
		$licence_data->key = $key;
		unset( $licence_data->site );
		$keys[ $slug ] = $licence_data;
		$this->update_keys( $keys );
	}

	/**
	 * Human message for a failed API activation.
	 */
	public function api_activation_error( $licence_data ) {
		$codes = array();
		if ( ! empty( $licence_data->items ) ) {
			foreach ( (array) $licence_data->items as $item ) {
				$item = (array) $item;
				if ( ! empty( $item['error'] ) ) {
					$codes[] = $item['error'];
				}
			}
		} elseif ( ! empty( $licence_data->error ) ) {
			$codes[] = $licence_data->error;
		}
		$messages = array(
			'expired'            => __( 'Licence key has expired.', 'external-updates' ),
			'no_activations_left' => __( 'No activations left on this licence key.', 'external-updates' ),
			'disabled'           => __( 'Licence key is disabled.', 'external-updates' ),
			'revoked'            => __( 'Licence key is disabled.', 'external-updates' ),
			'item_name_mismatch' => __( 'This licence key is for a different product.', 'external-updates' ),
			'invalid_item_id'    => __( 'This licence key is for a different product.', 'external-updates' ),
			'missing'            => __( 'Licence key is invalid', 'external-updates' ),
			'invalid'            => __( 'Licence key is invalid', 'external-updates' ),
		);
		foreach ( $codes as $code ) {
			if ( ( is_string( $code ) || is_int( $code ) ) && isset( $messages[ $code ] ) ) {
				return $messages[ $code ];
			}
		}
		return __( 'Something went wrong!', 'external-updates' );
	}

	/**
	 * Save and update the licence key info.
	 *
	 * @since 1.0.1
	 * @param array $keys The licence key info to save.
	 */
	public function update_keys( $keys ) {
		$network_keys = $this->get_keys( true );
		$network_keys = array_merge( $network_keys , $keys );

		update_site_option( 'exup_keys', $network_keys  ); // update network option
		update_option( 'exup_keys', $keys ); // update single site option

		// The cached update info (package url, update status) depends on the licence so force a fresh check.
		delete_site_transient( 'update_plugins' );
		delete_site_transient( 'update_themes' );
	}

	/**
	 * Deactivate the plugin with the EDD install.
	 *
	 * @param $plugin string The plugin slug.
	 * @param $key    string The plugin licence key.
	 *
	 * @return array|bool
	 */
	public function deactivate_licence( $package, $key, $type ) {
		if ( $type == 'plugin' ) {
			$packages = get_plugins();
		} else {
			$packages = $this->get_packages_for_update( 'theme' );
		}

		if ( ! isset( $packages[ $package ] ) ) {
			return false;
		}

		$product = $packages[ $package ];

		$update_url = isset( $product['Update URL'] ) ? $product['Update URL'] : '';
		$update_id  = isset( $product['Update ID'] ) ? $product['Update ID'] : '';

		if ( ! $update_url || ! $update_id ) {
			return false;
		}

		// 2.0: one API call; the key is removed locally either way.
		if ( External_Updates_API::is_ours( $update_url ) && ! External_Updates_API::is_down() ) {
			$licence_data = External_Updates_API::deactivate( $key );
			if ( ! is_wp_error( $licence_data ) ) {
				$keys = $this->get_keys();
				unset( $keys[ $package ] );
				$this->update_keys( $keys );
				return ! empty( $licence_data->success ) ? array( 'success' => __( 'Licence deactivated!', 'external-updates' ) ) : array( 'error' => __( 'Licence was not active on this site.', 'external-updates' ) );
			}
		}

		// data to send in our API request
		$api_params = array(
			'edd_action' => 'deactivate_license',
			'license'    => $key,
			'item_id'    => $update_id, // the name or ID of our product in EDD
			'url'        => home_url()
		);

		// Call the custom API.
		$response = wp_remote_post( $update_url, array(
			'timeout'   => 15,
			'sslverify' => WP_EASY_UPDATES_SSL_VERIFY,
			'body'      => $api_params
		) );

		// make sure the response came back okay
		if ( is_wp_error( $response ) ) {
			return array( 'error' => __( 'Could not connect to licence server.', 'external-updates' ) );
		} else {
			// decode the license data
			$licence_data_json = wp_remote_retrieve_body( $response );
			$licence_data      = json_decode( $licence_data_json );

			// we remove the licence no matter the response so a new one can be added
			$keys = $this->get_keys();
			unset( $keys[ $package ] );
			$this->update_keys($keys);

			if ( ! is_object( $licence_data ) || ! isset( $licence_data->license ) ) {
				return array( 'error' => __( 'Something went wrong!', 'external-updates' ) );
			}

			// return the response
			if ( $licence_data->license == 'deactivated' ) {
				return array( 'success' => __( 'Licence deactivated!', 'external-updates' ) );
			} elseif ( $licence_data->license == 'invalid' ) {
				return array( 'error' => __( 'Licence key is invalid', 'external-updates' ) );
			} else {
				return array( 'error' => __( 'Something went wrong!', 'external-updates' ) );
			}
		}
	}

	/**
	 * Check for plugin updates by source.
	 *
	 * @param $_transient_data
	 *
	 * @return array|stdClass
	 */
	public function check_for_plugin_updates( $_transient_data ) {
		return $this->check_for_updates( $_transient_data, 'plugin' );
	}

	/**
	 * Check for theme updates by source.
	 *
	 * @param $_transient_data
	 *
	 * @return array|stdClass
	 */
	public function check_for_theme_updates( $_transient_data ) {
		return $this->check_for_updates( $_transient_data, 'theme' );
	}

	/**
	 * Remove wordpress.org's update offers for the plugins and themes WP Easy Updates manages. Core still asks
	 * wordpress.org about them by folder name, so anyone who registers the same slug there could otherwise push their
	 * own code to every site as an "update". The offer from the item's own source is added after this.
	 *
	 * @since 2.0.0
	 *
	 * @param object $_transient_data
	 * @param string $type plugin|theme
	 * @return object
	 */
	public function drop_wporg_offers( $_transient_data, $type ) {
		if ( ! is_object( $_transient_data ) || empty( $_transient_data->response ) || ! is_array( $_transient_data->response ) ) {
			return $_transient_data;
		}
		foreach ( $this->get_packages_for_update( $type ) as $file => $package ) {
			if ( empty( $package['Update URL'] ) || ! isset( $_transient_data->response[ $file ] ) ) {
				continue;
			}
			if ( External_Updates_V3::is_wporg_offer( $_transient_data->response[ $file ] ) ) {
				unset( $_transient_data->response[ $file ] );
			}
		}

		return $_transient_data;
	}

	/**
	 * Check for plugin updates by source.
	 *
	 * @param $_transient_data
	 *
	 * @return array|stdClass
	 */
	public function check_for_updates( $_transient_data, $type ) {
		// due to WP core bug this can run twice so we only run on the second one.
		if ( $type == 'plugin' && ! $this->has_plugin_check_run ) {
			$this->has_plugin_check_run = true;
			return $_transient_data;
		} elseif ( $type == 'theme' && ! $this->has_theme_check_run ) {
			$this->has_theme_check_run = true;
			return $_transient_data;
		}

		$_transient_data = $this->drop_wporg_offers( $_transient_data, $type );

		// Core calls this filter more than once per page load (it sets the transient before and after its own
		// request, and the force-check page calls wp_update_plugins() twice). One set of requests per page load.
		if ( isset( $this->version_info_cache[ $type ] ) ) {
			foreach ( $this->version_info_cache[ $type ] as $version_info ) {
				$_transient_data = $this->process_update_transient_data( $version_info, $_transient_data, $type );
			}
			return $this->merge_core_offers( $_transient_data, $type );
		}
		$this->version_info_cache[ $type ] = array();

		// v3 channel: keep the list of this site's AyeCode plugins current before it is used below.
		if ( 'plugin' === $type ) {
			External_Updates_V3::maybe_refresh_items();
		}
		$v3 = External_Updates_V3::is_v3();

		$sources = $this->get_packages_for_update_by_src( $type );

		if ( ! empty( $sources ) ) {
			// 2.0: every AyeCode package on this site goes to api.ayecode.io in one request (site token, no keys on the wire).
			// Falls back to the per-domain legacy request if the API is down or answers nothing.
			$ours = array();
			foreach ( $sources as $src => $packages ) {
				if ( External_Updates_API::is_ours( $src ) ) {
					$ours += $packages;
				}
			}
			$api_done     = false;
			$api_answered = array(); // slugs the API knows; any it does not still ask the product domain
			if ( ! empty( $ours ) && ! External_Updates_API::is_down() ) {
				$version_info = External_Updates_API::check_updates( $ours );
				if ( ! empty( $version_info ) ) {
						$this->version_info_cache[ $type ][] = $version_info;
						$_transient_data = $this->process_update_transient_data( $version_info, $_transient_data, $type );
					$api_done = true;
					foreach ( (array) $version_info as $slug => $info ) {
						if ( is_object( $info ) && ! empty( $info->new_version ) ) {
							$api_answered[ $slug ] = true;
						}
					}
				}
			}

			foreach ( $sources as $src => $packages ) {
				// On the v3 channel the API is the only source for AyeCode packages: the product domains only know
				// the version 2 line, which must not be offered there.
				if ( $v3 && External_Updates_API::is_ours( $src ) ) {
					continue;
				}

				if ( $api_done && External_Updates_API::is_ours( $src ) ) {
					$packages = array_diff_key( $packages, $api_answered );
					if ( empty( $packages ) ) {
						continue;
					}
				}

				if ( strpos( $src, '://github.com/' ) !== false ) {
					foreach ( $packages as $package ) {
						$version_info = $this->api_request( 'github_version', $src, $package );

						if ( ! empty( $version_info ) ) {
						$this->version_info_cache[ $type ][] = $version_info;
						$_transient_data = $this->process_update_transient_data( $version_info, $_transient_data, $type );
						}
					}
				} else {
					// we can't send an array until EDD release SL 3.6 https://github.com/easydigitaldownloads/EDD-Software-Licensing/issues/552
					$edd_send_array = apply_filters( 'exup_edd_send_array', false );

					// our own plugins should send as an array
					if ( External_Updates_API::is_ours( $src ) ) {
						$edd_send_array = true;
					}

					if ( $edd_send_array ) {
						$version_info = $this->api_request( 'get_version', $src, $packages );

						if ( ! empty( $version_info ) ) {
						$this->version_info_cache[ $type ][] = $version_info;
						$_transient_data = $this->process_update_transient_data( $version_info, $_transient_data, $type );
						}
					} else {
						foreach ( $packages as $package ) {
							$version_info = $this->api_request( 'get_version', $src, $package );

							if ( ! empty( $version_info ) ) {
						$this->version_info_cache[ $type ][] = $version_info;
						$_transient_data = $this->process_update_transient_data( $version_info, $_transient_data, $type );
							}
						}
					}
				}
			}
		}

		return $this->merge_core_offers( $_transient_data, $type );
	}

	/**
	 * A site that is not on the v3 channel: ask the API for the AyeCode cores too, so version 2 fixes can keep coming
	 * after WordPress.org has moved to 3.x. WordPress.org's offer wins unless the API has a newer 2.x one, or
	 * WordPress.org's is a 3.x one. An empty
	 * answer, or none, changes nothing.
	 *
	 * @since 2.0.2
	 *
	 * @param object $_transient_data The update_plugins transient data.
	 * @param string $type            plugin|theme
	 * @return object
	 */
	private function merge_core_offers( $_transient_data, $type ) {
		if ( 'plugin' !== $type || ! is_object( $_transient_data ) ) {
			return $_transient_data;
		}

		if ( null === $this->core_info ) {
			$this->core_info = false;
			// Off until api.ayecode.io holds stable 2.x builds of the free cores: until then every answer is empty, and
			// the extra request would double the update checks of every v2 site for nothing.
			$cores = apply_filters( 'wp_easy_updates_api_core_fixes', false ) ? External_Updates_V3::stable_cores() : array();
			if ( $cores && ! External_Updates_API::is_down() ) {
				$this->core_info = External_Updates_API::check_updates( $cores, false );
			}
		}

		return $this->core_info ? External_Updates_V3::choose_core_offers( $_transient_data, $this->core_info ) : $_transient_data;
	}

	public function readme_parse_content( $content = '' ) {
		$parsed = array();
		preg_match('/=(.*?)=/', $content, $info );

		if ( ! empty( $info ) ) {
			$parsed['version'] = trim( $info[1] );
			$parsed['content'] = trim( str_replace( $info[0], '', $content ) );
		}

		return $parsed;
	}

	public function get_packages_for_update_by_src( $type ) {
		$update_packages = array();
		$packages        = $this->get_packages_for_update( $type );
		$keys            = $this->get_keys();

		foreach ( $packages as $key => $package ) {
			if ( isset( $package['Update URL'] ) && $package['Update URL'] ) {
				// setup the updater
				$update_array = array(
					'slug'    => $key,
					// the addon slug
					'version' => $package['Version'],
					// current version number
					'license' => isset( $keys[ $key ]->key ) ? $keys[ $key ]->key : '',
					// license key (used get_option above to retrieve from DB)
					'item_id' => $package['Update ID'],
					// id of this addon on GD site
					'url'     => home_url(),
					'beta'    => ! empty( $package['beta'] ),
				);

				// check for membership key
//				if ( empty($update_array['license']) && isset( $keys[ $package['Update URL'] ]->key  ) ) {
//					$update_array['license'] = $keys[ $package['Update URL'] ]->key;
//				}

				$update_packages[ $package['Update URL'] ][ $key ] = $update_array + $package;
			}
		}

		return $update_packages;
	}

	public function get_packages_for_update( $type = 'plugin' ) {
		$update_packages = array();

		if ( $type == 'theme' ) {
			$packages = $this->get_themes();
		} else {
			$packages = get_plugins();
		}

		foreach ( $packages as $key => $package ) {
			if ( isset( $package['Update URL'] ) && $package['Update URL'] ) {
				if ( isset( $package['Version'] ) ) {
					$package['version'] = $package['Version'];
				}
				$update_packages[ $key ] = $package;
			}
		}

		// v3 channel: the AyeCode plugins and themes without update headers (the free cores and themes) are managed
		// through the API too.
		if ( 'theme' !== $type ) {
			$update_packages = External_Updates_V3::add_packages( $update_packages, $packages );
		} else {
			$update_packages = External_Updates_V3::add_theme_packages( $update_packages, $packages );
		}

		return $update_packages;
	}

	public function get_themes() {
		$themes_arr = array();
		$themes     = wp_get_themes();

		$file_headers = array(
			'Name'        => 'Theme Name',
			'ThemeURI'    => 'Theme URI',
			//'Description' => 'Description',
			'Author'      => 'Author',
			'AuthorURI'   => 'Author URI',
			'Version'     => 'Version',
			'Template'    => 'Template',
			'Status'      => 'Status',
			//'Tags'        => 'Tags',
			'TextDomain'  => 'Text Domain',
			'DomainPath'  => 'Domain Path',
			'Update URL'  => 'Update URL', // our own
			'Update ID'   => 'Update ID', // our own
		);


		if ( ! empty( $themes ) ) {
			foreach( $themes as $key => $theme ) {
				foreach( $file_headers as $file_key => $header ) {
					$themes_arr[ $key ][ $file_key ] = $theme->get( $header );
				}
			}
		}

		return $themes_arr;
	}

	public function api_request( $_action, $_src, $_data ) {
		if ( $_src == home_url() ) {
			return false; // Don't allow a plugin to ping itself
		}

		if ( strpos( $_src, '://github.com/' ) !== false ) {
			return $this->github_api_request( $_src, $_data );
		}

		$update_array = $_data;
		$single       = false;

		if ( isset( $_data['slug'] ) ) { // its  a single request
			$single     = true;
			$api_params = array(
				'edd_action' => 'get_version',
				'license'    => ! empty( $_data['license'] ) ? $_data['license'] : '',
				'item_id'    => isset( $_data['item_id'] ) ? $_data['item_id'] : false,
				'version'    => isset( $_data['version'] ) ? $_data['version'] : false,
				'slug'       => $_data['slug'],
				'url'        => home_url(),
				'beta'       => ! empty( $_data['beta'] )
			);
		} else {
			$api_params = array(
				'edd_action'   => 'get_version',//$_action,
				'update_array' => $update_array,
				'url'          => home_url()
			);
		}

		/**
		 * Force beta param for GeoDirectory on network as there is no setting if GD is not active.
		 * @done this can be removed when GD v1 updates are removed.
		 */
//		if ( is_network_admin() && strpos( $_src, 'wpgeodirectory.com' ) !== false ) {
//
//			// check if we are dealing with GDv2+
//			$plugin_data = get_plugin_data( WP_PLUGIN_DIR . "/geodirectory/geodirectory.php" );
//			if ( isset( $plugin_data['Version']) && version_compare($plugin_data['Version'],"2.0.0",'>' ) ) {
//				if ( ! empty( $api_params['update_array'] ) ) {
//					foreach ( $api_params['update_array'] as $key => $val ) {
//						$api_params['update_array'][ $key ]['beta'] = true;
//					}
//				}
//				$api_params['beta'] = true;
//			}
//
//		}

		/**
		 * Filter the API params before send.
		 *
		 * This can be used to filter things like is beta.
		 *
		 * @param array $api_params The array of API parameters.
		 * @param string $_src The update url.
		 * @since 1.1.6
		 */
		$api_params = apply_filters('wp_easy_updates_api_params',$api_params,$_src);

		// 2.0: single requests for AyeCode products (install from an extensions screen, "View details") go to the
		// API like the batched update check, so the package link is a signed API download for this site.
		if ( External_Updates_API::is_ours( $_src ) && ! External_Updates_API::is_down() ) {
			$packages = array();

			if ( $single ) {
				$packages[ $api_params['slug'] ] = $api_params;
			} elseif ( ! empty( $api_params['update_array'] ) && is_array( $api_params['update_array'] ) ) {
				foreach ( $api_params['update_array'] as $pslug => $p ) {
					$packages[ $pslug ] = array(
						'slug'    => $pslug,
						'item_id' => isset( $p['item_id'] ) ? $p['item_id'] : 0,
						'version' => isset( $p['version'] ) ? $p['version'] : '',
						'beta'    => ! empty( $p['beta'] ),
						'license' => isset( $p['license'] ) ? $p['license'] : '',
					);
				}
			}

			$request = ! empty( $packages ) ? External_Updates_API::check_updates( $packages, false ) : false;

			if ( false !== $request ) {
				$request = self::maybe_free_download( $request );
				$request = self::maybe_add_version( $request, $api_params );

				return self::unserialize_response( $request ); // already keyed by slug for both shapes
			}
		}

		// v3 channel: no fall back to the product domain, which only knows the version 2 line.
		if ( External_Updates_API::is_ours( $_src ) && External_Updates_V3::is_v3() ) {
			return false;
		}

		$request = wp_remote_post( $_src, array(
			'timeout'   => 15,
			'sslverify' => WP_EASY_UPDATES_SSL_VERIFY,
			'body'      => $api_params
		) );

		if ( ! is_wp_error( $request ) ) {
			$request = json_decode( wp_remote_retrieve_body( $request ) );

			// check for EDD free download
			$request = self::maybe_free_download($request);

			// check for activation and no version
			$request = self::maybe_add_version($request,$api_params);

			if ( $single ) {
				$tmp_obj = new stdClass();
				$tmp_obj->{$_data['slug']} = $request;
				$request = $tmp_obj;
			}

			$request = self::unserialize_response( $request );

			return $request;
		}

		return false;
	}

	/**
	 * Check if we are activating a plugin and if so make sure a version number is present so not to cause a PHP notice.
	 *
	 * @param $response
	 * @param $api_params
	 *
	 * @return mixed
	 */
	public function maybe_add_version( $response, $api_params ) {
		if ( ! empty( $_REQUEST['wpeu_activate'] ) && isset( $_REQUEST['item_id'] ) && ! empty( $response ) && is_object( $response ) ) {
			if ( isset( $response->name ) && isset( $response->slug ) ) {
				if ( ! isset( $response->version ) ) {
					if ( ! empty( $api_params['beta'] ) && ! empty( $response->new_version ) ) {
						$response->version = $response->new_version;
					} else if ( isset( $response->stable_version ) ) {
						$response->version = $response->stable_version;
					} else {
						$response->version = '';
					}
				}
			} else {
				foreach ( $response as $rslug => $rplugin ) {
					if ( isset( $response->{$rslug} ) && is_object( $response->{$rslug} ) && isset( $response->{$rslug}->name ) && isset( $response->{$rslug}->slug ) && ! isset( $response->{$rslug}->version ) ) {
						if ( ! empty( $api_params['beta'] ) && ! empty( $response->{$rslug}->new_version ) ) {
							$response->{$rslug}->version = $response->{$rslug}->new_version;
						} else if ( isset( $response->{$rslug}->stable_version ) ) {
							$response->{$rslug}->version = $response->{$rslug}->stable_version;
						} else {
							$response->{$rslug}->version = '';
						}
					}
				}
			}
		}

		return $response;
	}

	/**
	 * Check if the request is for a free plugin and if so add the free download url.
	 *
	 * @param $response
	 *
	 * @return mixed
	 */
	public function maybe_free_download($response) {
		if ( isset( $_REQUEST['free_download']) && $_REQUEST['free_download'] && ! empty( $response) && is_object($response) && isset($_REQUEST['item_id'] ) ) {
			foreach ( $response as $rslug => $rplugin ) {
				if ( isset( $response->{$rslug}->download_link, $response->{$rslug}->homepage) && $response->{$rslug}->download_link=='') {
					$free_download_url = add_query_arg( array(
						'edd_action' => 'free_downloads_process_download',
						'download_id' => absint($_REQUEST['item_id']),
					), $response->{$rslug}->homepage );

					$response->{$rslug}->package       = $free_download_url;
					$response->{$rslug}->download_link = $free_download_url;
				}
			}
		}

		return $response;
	}

	public function github_api_request( $_src, $_data ) {
		// Convert to api url
		$_src = str_replace( '://github.com/', '://api.github.com/repos/', $_src );
		$_src = trailingslashit( $_src ) . 'releases';

		// For testing to provide more than 60 github api calls per hour
		//$_src .= '?client_id=xxxx&client_secret=xxxx';

		// Cache the releases to prevent hitting the GitHub API rate limit (60 requests per hour).
		$cache_key = 'wpeu_github_' . md5( $_src );
		$request   = get_site_transient( $cache_key );

		// Force check.
		$force_check = ! empty( $_GET['force-check'] ) && current_user_can( 'update_plugins' );

		if ( empty( $request ) || $force_check ) {
			$request  = array();
			$response = wp_remote_get( $_src, array(
				'timeout'   => 15,
				'sslverify' => WP_EASY_UPDATES_SSL_VERIFY,
				'body'      => ''
			) );

			if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
				$body = json_decode( wp_remote_retrieve_body( $response ) );

				if ( is_array( $body ) ) {
					$request = $body;
				}
			}

			// Cache for 1 hour.
			set_site_transient( $cache_key, $request, HOUR_IN_SECONDS );
		}

		if ( ! empty( $request ) ) {
			foreach ( $request as $release ) {
				if ( isset( $release->prerelease ) && $release->prerelease != 1 ) {
					return $this->convert_github_release( $_data, $release );
				}
			}
		}

		return false;
	}

	public function convert_github_release( $_data, $release ) {
		if ( ! isset( $_data['slug'] ) ) {
			return false;
		}

		$data                 = new stdClass();
		$data->new_version    = isset( $release->tag_name ) ? $release->tag_name : '';
		$data->stable_version = isset( $release->tag_name ) ? $release->tag_name : '';
		$data->name           = isset( $_data['Name'] ) ? $_data['Name'] : '';
		$data->slug           = isset( $_data['slug'] ) ? $_data['slug'] : '';
		$data->last_updated   = isset( $release->published_at ) ? $release->published_at : '';
		$data->homepage       = isset( $release->html_url ) ? $release->html_url : '';
		$data->package        = isset( $release->zipball_url ) ? $release->zipball_url : '';
		$data->download_link  = isset( $release->zipball_url ) ? $release->zipball_url : '';

		/*
		 * @todo the url is used for the theme details iframe but github disallows iframing so we should replace this url with a local one that grabs the content to display
		 */
		$data->url            = isset( $release->html_url ) ? $release->html_url : '';
		$data->sections       = array(
			'description' => isset( $release->body ) ? wpautop( $release->body ) : '',
			'changelog'   => isset( $release->body ) ? wpautop( $release->body ) : ''
		);

		$info                   = new stdClass();
		$info->{$_data['slug']} = $data;

		return $info;
	}

	/**
	 * Unserialize data from a remote store into plain arrays and values only: never objects, which a malicious or
	 * spoofed response could use for PHP object injection. Non-serialized values are returned as they are.
	 *
	 * @since 2.0.0
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	public static function safe_unserialize( $value ) {
		if ( is_string( $value ) && is_serialized( $value ) ) {
			return @unserialize( trim( $value ), array( 'allowed_classes' => false ) ); // phpcs:ignore
		}
		return $value;
	}

	/**
	 * Arguments for an onclick JS call, each a JSON string with quotes and tags hex-escaped, so a value can never end
	 * the string or the attribute it sits in.
	 *
	 * @since 2.0.0
	 *
	 * @param array $args
	 * @return string
	 */
	public static function js_args( array $args ) {
		$out = array();
		foreach ( $args as $arg ) {
			$out[] = wp_json_encode( (string) $arg, JSON_HEX_QUOT | JSON_HEX_APOS | JSON_HEX_TAG | JSON_HEX_AMP );
		}
		return implode( ',', $out );
	}

	/**
	 * Unserialize the api response if needed for sections.
	 *
	 * @param array $response The response from the update api request.
	 * @param boolean $single If the request if for a single or multiple plugins.
	 *
	 * @return mixed
	 */
	public function unserialize_response( $response ) {
		if ( ! empty( $response ) && is_object( $response ) ) {
			foreach ( $response as $rslug => $rplugin ) {
				if ( isset( $response->{$rslug}->sections ) ) {
					$response->{$rslug}->sections = self::safe_unserialize( $response->{$rslug}->sections );
				}
			}
		}

		return $response;
	}

	/**
	 * Process the transient info and return the data.
	 *
	 * @param array|stdClass $_transient_data Update array build by WordPress.
	 *
	 * @return array|stdClass Modified update array with custom plugin data.
	 */
	public function process_update_transient_data( $version_info, $_transient_data, $type ) {
		if ( ! is_object( $_transient_data ) ) {
			return $_transient_data;
		}

		$update_array = $this->get_packages_for_update( $type );
		$v3           = External_Updates_V3::is_v3();

		foreach ( $version_info as $name => $package_info ) {
			if ( empty( $package_info ) || ! is_object( $package_info ) || ! isset( $update_array[ $name ] ) ) {
				continue;
			}

			$current_version = isset( $update_array[ $name ]['version'] ) ? (string) $update_array[ $name ]['version'] : '';

			// v3 channel, AyeCode package: only an entry that says it is the v3 build (or the stable build of a product
			// that runs beside v3) is offered. A held one (no v3 build yet) never is, and for a plugin WordPress.org
			// also knows (the free cores) our entry replaces WordPress.org's in `no_update` as well as in `response`.
			$v3_ours = $v3 && ! empty( $update_array[ $name ]['Update URL'] ) && External_Updates_API::is_ours( $update_array[ $name ]['Update URL'] );
			$v3_item = $v3_ours && 'plugin' === $type && ! empty( $update_array[ $name ]['exup_v3'] );

			if ( $v3_ours ) {
				foreach ( array( 'icons', 'banners' ) as $field ) {
					if ( isset( $package_info->{$field} ) ) {
						$package_info->{$field} = self::safe_unserialize( $package_info->{$field} );
					}
				}

				if ( ! External_Updates_V3::can_offer( $package_info ) ) {
					unset( $_transient_data->response[ $name ] );
					if ( $v3_item ) {
						$_transient_data->no_update[ $name ] = External_Updates_V3::no_update_entry( $name, $package_info, $current_version );
					}
					$_transient_data->checked[ $name ] = $current_version;
					continue;
				}
			}

			// check for upgrade notice info
			if ( isset( $package_info->upgrade_notice_raw ) && is_string( $package_info->upgrade_notice_raw ) && $package_info->upgrade_notice_raw != '' && ! isset( $package_info->upgrade_notice ) ) {
				$readme = $this->readme_parse_content($package_info->upgrade_notice_raw);

				if ( isset( $readme['version'] ) && version_compare( $current_version, $readme['version'], '<' ) ) {
					$package_info->upgrade_notice = $this->upgrade_notice_output( $readme['content'], isset( $package_info->name ) ? $package_info->name : '' );
				}
			}

			if ( isset( $package_info->new_version ) && is_scalar( $package_info->new_version ) && version_compare( $current_version, (string) $package_info->new_version, '<' ) ) {
				if ( $type == 'theme' ) {
					$_transient_data->response[ $name ] = (array) $package_info;
				} else {
					// For some obscure reason, sections can make the update check run on every page load
					if ( isset( $package_info->sections ) ) {
						unset( $package_info->sections );
					}

					$_transient_data->response[ $name ] = $package_info;
				}
			}

			// If plugin param missing then add it.
			if ( $type == 'plugin' && empty( $package_info->plugin ) ) {
				$package_info->plugin = $name;
			}

			if ( $v3_item ) {
				if ( isset( $_transient_data->response[ $name ] ) ) {
					unset( $_transient_data->no_update[ $name ] );
				} else {
					$_transient_data->no_update[ $name ] = External_Updates_V3::no_update_entry( $name, $package_info, $current_version );
				}
			}

			$_transient_data->checked[ $name ] = $current_version;
		}

		$_transient_data->last_checked = time();

		return $_transient_data;
	}

	/**
	 * Installs and activates an add-on picked on an AyeCode extensions screen (the settings framework asks through
	 * ayecode_sf_pre_install_extension). The download comes from the item's store through the API like any install
	 * here: its v3 build on a v3 site, its licence checked. Items from WordPress.org, and items not from an AyeCode
	 * store, are left to the screen.
	 *
	 * @param mixed  $result    An earlier answer, passed on untouched.
	 * @param object $item_data The screen's item: info.id, info.source (the store host), info.edd_slug (the folder), type.
	 *
	 * @return true|WP_Error|null True when installed and activated; null when there is no download for this site
	 *                            (the screen then shows its purchase guidance) or the item is not ours.
	 */
	public function sf_install_extension( $result, $item_data ) {
		if ( null !== $result || ! is_object( $item_data ) || ! isset( $item_data->info ) || ! is_object( $item_data->info ) ) {
			return $result;
		}

		$info    = $item_data->info;
		$item_id = isset( $info->id ) ? absint( $info->id ) : 0;
		$source  = isset( $info->source ) && is_string( $info->source ) ? strtolower( $info->source ) : '';
		$store   = '' !== $source && 'wp.org' !== $source ? esc_url_raw( 'https://' . $source . '/' ) : '';
		$folder  = ! empty( $info->edd_slug ) ? sanitize_key( $info->edd_slug ) : ( ! empty( $info->slug ) ? sanitize_key( $info->slug ) : '' );
		$type    = isset( $item_data->type ) && 'theme' === $item_data->type ? 'theme' : 'plugin';

		if ( ! $item_id || '' === $folder || ! $store || ! External_Updates_API::is_ours( $store ) ) {
			return $result;
		}

		if ( ! current_user_can( 'theme' === $type ? 'install_themes' : 'install_plugins' ) ) {
			return new WP_Error( 'wpeu_cannot_install', __( 'You do not have permission to install items.', 'external-updates' ) );
		}

		include_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		include_once ABSPATH . 'wp-admin/includes/file.php';
		include_once ABSPATH . 'wp-admin/includes/plugin.php';
		include_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		include_once ABSPATH . 'wp-admin/includes/theme.php';

		$this->extension_install = array( 'update_url' => $store, 'item_id' => $item_id );
		$fields                  = array( 'short_description' => false, 'sections' => false );
		$api                     = 'theme' === $type ? themes_api( 'theme_information', (object) array( 'slug' => $folder, 'fields' => $fields ) ) : plugins_api( 'plugin_information', array( 'slug' => $folder, 'fields' => $fields ) );
		$this->extension_install = null;

		if ( is_wp_error( $api ) ) {
			return $api;
		}

		// No download: no licence covers this site, which the screen's purchase guidance explains.
		if ( ! is_object( $api ) || empty( $api->download_link ) ) {
			return null;
		}

		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = 'theme' === $type ? new Theme_Upgrader( $skin ) : new Plugin_Upgrader( $skin );
		$done     = $upgrader->install( $api->download_link );

		if ( is_wp_error( $done ) ) {
			return $done;
		}
		if ( is_wp_error( $skin->result ) ) {
			return $skin->result;
		}
		if ( ! $done ) {
			return new WP_Error( 'wpeu_install_failed', __( 'The download could not be installed.', 'external-updates' ) );
		}

		if ( 'theme' === $type ) {
			if ( ! current_user_can( 'switch_themes' ) ) {
				return true;
			}
			switch_theme( $folder );

			return true;
		}

		if ( ! current_user_can( 'activate_plugins' ) ) {
			return true;
		}
		$file = $upgrader->plugin_info();
		if ( ! $file ) {
			return new WP_Error( 'wpeu_plugin_missing', __( 'The plugin was installed but could not be found to activate.', 'external-updates' ) );
		}
		$active = activate_plugin( $file );

		return is_wp_error( $active ) ? $active : true;
	}

	/**
	 * Updates information on the "View version x.x details" page with custom data.
	 *
	 * @uses api_request()
	 *
	 * @param object|false $data    The result object or false.
	 * @param string       $action  The type of API request being performed.
	 * @param object|null  $args    Arguments passed to the API request.
	 * @return object|false Updated plugin API data.
	 */
	public function plugins_api_filter( $data, $action = '', $args = null ) {
		if ( ! ( 'plugin_information' === $action && ! empty( $args ) && ! empty( $args->slug ) ) ) {
			return $data;
		}

		$slug        = $args->slug;
		$request_url = isset( $_REQUEST['update_url'] ) && is_string( $_REQUEST['update_url'] ) ? esc_url_raw( wp_unslash( $_REQUEST['update_url'] ) ) : '';
		if ( $this->extension_install ) {
			$request_url = $this->extension_install['update_url'];
		}
		// A link can carry any update_url, so only AyeCode's own stores are asked for an item that is not installed.
		if ( $request_url && ! External_Updates_API::is_ours( $request_url ) ) {
			$request_url = '';
		}
		$plugins     = $this->get_packages_for_update( 'plugin' );

		// v3 channel: a free core is asked for by its folder (as WordPress.org names it) or by its plugin file.
		$asked = $slug;
		$slug  = External_Updates_V3::plugin_for_slug( $slug, $plugins );

		// v3 channel: a free core that is not installed yet comes from the API too, never from WordPress.org.
		$v3_install = ! array_key_exists( $slug, $plugins ) ? External_Updates_V3::install_id( $asked, 'plugin' ) : 0;
		if ( $v3_install ) {
			$request_url = External_Updates_V3::SOURCE;
		}

		if ( ! array_key_exists( $slug, $plugins ) && ! $request_url ) {
			return $data;
		}

		$update_url = isset( $plugins[ $slug ]['Update URL'] ) ? esc_url_raw( $plugins[ $slug ]['Update URL'] ) : $request_url;
		$update_id  = isset( $plugins[ $slug ]['Update ID'] ) ? absint( $plugins[ $slug ]['Update ID'] ) : 0;
		$license    = isset( $_REQUEST['license'] ) && is_string( $_REQUEST['license'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['license'] ) ) : '';

		if ( $v3_install ) {
			$update_id = $v3_install;
		} elseif ( ! $update_id && $this->extension_install ) {
			$update_id = $this->extension_install['item_id'];
		} elseif ( ! $update_id && isset( $_REQUEST['item_id'] ) ) {
			$update_id = absint( $_REQUEST['item_id'] );
		}

		$update_array = array(
			$slug => array(
				'slug'    => $slug,                   // The addon slug
				'version' => isset( $plugins[ $slug ]['Version'] ) ? sanitize_text_field( $plugins[ $slug ]['Version'] ) : '', // Current version number
				'license' => $license,                // License key (used get_option above to retrieve from DB)
				'item_id' => $update_id               // ID of this addon on GD site
			)
		);

		// Maybe activate
		// Activating from the request only inside core's install AJAX, which checks the "updates" nonce (never from a link).
		if ( ! empty( $request_url ) && ! empty( $license ) && ! empty( $_REQUEST['wpeu_activate'] ) && wp_doing_ajax() ) {
			$activate = $this->activate_licence( $slug, $license, 'plugin', $update_url, $update_id );
		}

		if ( strpos( $update_url, '://github.com/' ) !== false ) {
			$plugins[ $slug ]['slug'] = $slug;
			$api_response             = $this->github_api_request( $update_url, $plugins[ $slug ] );
		} else {
			$api_response = $this->api_request( 'plugin_information', $update_url, $update_array );
		}

		if ( false !== $api_response ) {
			if ( is_object( $api_response ) ) {
				$object_vars = get_object_vars( $api_response );
				$data        = current( $object_vars );
			} else {
				$data = reset( $api_response );
			}
		}

		if ( ! is_object( $data ) ) {
			// Nothing from the API: WordPress.org would answer next with the version 2 line, so stop here.
			return $v3_install ? new WP_Error( 'v3_unreachable', External_Updates_V3::install_unreachable_message() ) : $data;
		}

		if ( External_Updates_V3::is_v3() && isset( $data->v3_build ) ) {
			// v3 channel: a product with no v3 build yet cannot be installed. Say so instead of "no package".
			if ( 'held' === $data->v3_build && ! array_key_exists( $slug, $plugins ) ) {
				return new WP_Error( 'v3_no_build', External_Updates_V3::no_build_message( isset( $data->name ) && is_string( $data->name ) && '' !== $data->name ? $data->name : $slug ) );
			}

			// Asked for by folder: answer as WordPress.org would, with that slug and a version to compare.
			if ( $asked !== $slug ) {
				$data->slug = $asked;
				if ( ! isset( $data->version ) && isset( $data->new_version ) ) {
					$data->version = $data->new_version;
				}
			}
		}

		// An install from this screen downloads in the same request: remember which item its API link is for.
		$this->remember_install_package( $data, $update_id, $license );

		// Convert sections into an associative array, since we're getting an object, but Core expects an array.
		if ( isset( $data->sections ) && ! is_array( $data->sections ) ) {
			$_sections = array();

			foreach ( $data->sections as $key => $value ) {
				$_sections[ $key ] = $value;
			}

			$data->sections = $_sections;
		}

		// Strip shortcodes from description
		if ( isset( $data->sections['description'] ) && is_string( $data->sections['description'] ) && '' !== $data->sections['description'] ) {
			$data->sections['description'] = strip_shortcodes( $data->sections['description'] );
		}

		// Add licence input
		//$data->sections['licence key'] = '12345' . print_r( $this->get_keys(), true ); // @todo this would be a nice section to add

		if ( isset( $data->banners ) ) {
			$data->banners = self::safe_unserialize( $data->banners );
		}

		// Convert banners into an associative array, since we're getting an object, but Core expects an array.
		if ( isset( $data->banners ) && ! is_array( $data->banners ) ) {
			$_banners = array();

			foreach ( $data->banners as $key => $value ) {
				$_banners[ $key ] = $value;
			}

			$data->banners = $_banners;
		}

		return $data;
	}

	/**
	 * Updates information on the "View version x.x details" page with custom data.
	 *
	 * @uses api_request()
	 *
	 * @param object|false $data    The result object or false.
	 * @param string       $action  The type of API request being performed.
	 * @param object|null  $args    Arguments passed to the API request.
	 * @return object|false Updated theme API data.
	 */
	public function themes_api_filter( $data, $action = '', $args = null ) {
		if ( ! ( 'theme_information' === $action && ! empty( $args ) && ! empty( $args->slug ) ) ) {
			return $data;
		}

		$slug        = $args->slug;
		$request_url = isset( $_REQUEST['update_url'] ) && is_string( $_REQUEST['update_url'] ) ? esc_url_raw( wp_unslash( $_REQUEST['update_url'] ) ) : '';
		if ( $this->extension_install ) {
			$request_url = $this->extension_install['update_url'];
		}
		// A link can carry any update_url, so only AyeCode's own stores are asked for an item that is not installed.
		if ( $request_url && ! External_Updates_API::is_ours( $request_url ) ) {
			$request_url = '';
		}
		$themes      = $this->get_packages_for_update( 'theme' );

		// v3 channel: a free theme that is not installed yet comes from the API too, never from WordPress.org.
		$v3_install = ! array_key_exists( $slug, $themes ) ? External_Updates_V3::install_id( $slug, 'theme' ) : 0;
		if ( $v3_install ) {
			$request_url = External_Updates_V3::SOURCE;
		}

		if ( ! array_key_exists( $slug, $themes ) && ! $request_url ) {
			return $data;
		}

		$update_url = isset( $themes[ $slug ]['Update URL'] ) ? esc_url_raw( $themes[ $slug ]['Update URL'] ) : $request_url;
		$update_id  = isset( $themes[ $slug ]['Update ID'] ) ? absint( $themes[ $slug ]['Update ID'] ) : 0;
		$license    = isset( $_REQUEST['license'] ) && is_string( $_REQUEST['license'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['license'] ) ) : '';

		if ( $v3_install ) {
			$update_id = $v3_install;
		} elseif ( ! $update_id && $this->extension_install ) {
			$update_id = $this->extension_install['item_id'];
		} elseif ( ! $update_id && isset( $_REQUEST['item_id'] ) ) {
			$update_id = absint( $_REQUEST['item_id'] );
		}

		$update_array = array(
			$slug => array(
				'slug'    => $slug,                   // The addon slug
				'version' => isset( $themes[ $slug ]['Version'] ) ? sanitize_text_field( $themes[ $slug ]['Version'] ) : '', // Current version number
				'license' => $license,                // License key (used get_option above to retrieve from DB)
				'item_id' => $update_id               // ID of this addon on GD site
			)
		);

		// Maybe activate
		// Activating from the request only inside core's install AJAX, which checks the "updates" nonce (never from a link).
		if ( ! empty( $request_url ) && ! empty( $license ) && ! empty( $_REQUEST['wpeu_activate'] ) && wp_doing_ajax() ) {
			$activate = $this->activate_licence( $slug, $license, 'theme', $update_url, $update_id );
		}

		if ( strpos( $update_url, '://github.com/' ) !== false ) {
			$themes[ $slug ]['slug'] = $slug;
			$api_response            = $this->github_api_request( $update_url, $themes[ $slug ] );
		} else {
			$api_response = $this->api_request( 'theme_information', $update_url, $update_array );
		}

		if ( false !== $api_response ) {
			if ( is_object( $api_response ) ) {
				$object_vars = get_object_vars( $api_response );
				$data        = current( $object_vars );
			} else {
				$data = reset( $api_response );
			}
		}

		if ( ! is_object( $data ) ) {
			// Nothing from the API: WordPress.org would answer next with the version 2 line, so stop here.
			return $v3_install ? new WP_Error( 'v3_unreachable', External_Updates_V3::install_unreachable_message() ) : $data;
		}

		// v3 channel: a theme with no v3 build yet cannot be installed. Say so instead of "no package".
		if ( $v3_install && isset( $data->v3_build ) && 'v3' !== $data->v3_build ) {
			return new WP_Error( 'v3_no_build', External_Updates_V3::no_build_message( isset( $data->name ) && is_string( $data->name ) && '' !== $data->name ? $data->name : $slug ) );
		}

		// An install from this screen downloads in the same request: remember which item its API link is for.
		$this->remember_install_package( $data, $update_id, $license );

		// Convert sections into an associative array, since we're getting an object, but Core expects an array.
		if ( isset( $data->sections ) && ! is_array( $data->sections ) ) {
			$_sections = array();

			foreach ( $data->sections as $key => $value ) {
				$_sections[ $key ] = $value;
			}

			$data->sections = $_sections;
		}

		// Strip shortcodes from description
		if ( isset( $data->sections['description'] ) && is_string( $data->sections['description'] ) && '' !== $data->sections['description'] ) {
			$data->sections['description'] = strip_shortcodes( $data->sections['description'] );
		}

		// Add licence input
		//$data->sections['licence key'] = '12345' . print_r( $this->get_keys(), true ); // @todo this would be a nice section to add

		if ( isset( $data->banners ) ) {
			$data->banners = self::safe_unserialize( $data->banners );
		}

		// Convert banners into an associative array, since we're getting an object, but Core expects an array.
		if ( isset( $data->banners ) && ! is_array( $data->banners ) ) {
			$_banners = array();

			foreach ( $data->banners as $key => $value ) {
				$_banners[ $key ] = $value;
			}

			$data->banners = $_banners;
		}

		return $data;
	}

	/**
	 * Update after a plugin is installed.
	 *
	 * @param WP_Upgrader $upgrader_object Upgrader instance.
	 * @param array       $options         Array of bulk item update data.
	 */
	public function upgrader_process_complete( $upgrader_object, $options ) {
		if (
			isset( $options['type'] ) && 'plugin' === $options['type']
			&& isset( $options['action'] ) && 'install' === $options['action']
			&& ! empty( $_REQUEST['slug'] )
			&& ! empty( $_REQUEST['update_url'] )
			&& ! empty( $_REQUEST['license'] )
			&& ! empty( $_REQUEST['wpeu_activate'] )
			&& ! empty( $upgrader_object->result['destination_name'] )
		) {
			$packages    = get_plugins();
			$keys        = self::get_keys();
			$plugin_root = $upgrader_object->result['destination_name'];
			$slug        = sanitize_text_field( wp_unslash( $_REQUEST['slug'] ) );

			foreach ( $packages as $key => $package ) {
				if ( 0 === strpos( $key, $plugin_root . '/' ) && isset( $keys[ $slug ] ) ) {
					$keys[ $key ] = $keys[ $slug ];

					unset( $keys[ $slug ] );

					self::update_keys( $keys );
				}
			}
		}
	}

	/**
	 * Remember the item behind an API package link from plugins_api / themes_api, for fresh_package_options().
	 *
	 * @since 2.0.0
	 *
	 * @param object $data    The plugins_api / themes_api result.
	 * @param int    $item_id The item's "Update ID".
	 * @param string $license The licence key sent with the request, if any.
	 */
	public function remember_install_package( $data, $item_id, $license ) {
		if ( ! $item_id ) {
			return;
		}
		foreach ( array( 'download_link', 'package' ) as $field ) {
			if ( isset( $data->{$field} ) && External_Updates_API::is_api_package( $data->{$field} ) ) {
				$this->install_packages[ $data->{$field} ] = array( 'item_id' => absint( $item_id ), 'license' => (string) $license );
			}
		}
	}

	/**
	 * Swap an api.ayecode.io package link for a fresh one just before WordPress downloads it. API links only live a
	 * few minutes but core keeps update offers for up to 12 hours. Runs for single, bulk and automatic updates
	 * (hook_extra has the plugin file or theme slug) and for installs from plugins_api / themes_api results in this
	 * request. If the API call fails the original package is kept and the usual download error is shown.
	 *
	 * An update offer with no package (the update check found no live licence for this site) also asks: the key may
	 * have been activated since, and if not the API says why, which update_errors() shows instead of the generic text.
	 *
	 * @since 2.0.0
	 * @since 2.0.1 Asks for a link when the offer has no package, and keeps the API's reason for a refusal.
	 *
	 * @param array $options The WP_Upgrader::run() options.
	 * @return array
	 */
	public function fresh_package_options( $options ) {
		$this->package_error       = '';
		$this->package_error_plain = false;

		if ( ! is_array( $options ) ) {
			return $options;
		}

		$extra = isset( $options['hook_extra'] ) && is_array( $options['hook_extra'] ) ? $options['hook_extra'] : array();

		// v3 channel: a plugin or theme that updates through the API there but has no update headers (the free cores
		// and themes).
		$v3_item = false;
		foreach ( array( 'plugin', 'theme' ) as $v3_type ) {
			if ( ! empty( $extra[ $v3_type ] ) && is_string( $extra[ $v3_type ] ) && External_Updates_V3::is_v3() ) {
				$v3_packages = $this->get_packages_for_update( $v3_type );
				$v3_item     = ! empty( $v3_packages[ $extra[ $v3_type ] ]['exup_v3'] );
				break;
			}
		}

		$no_package = empty( $options['package'] );
		if ( ! $no_package && ! External_Updates_API::is_api_package( $options['package'] ) ) {
			if ( ! $v3_item ) {
				return $options;
			}

			// Such a plugin is only ever downloaded from the API. Any other package (an offer WordPress.org made
			// before the switch) is dropped here, so its version 2 zip cannot be installed over a v3 site.
			$options['package']        = '';
			$no_package                = true;
			$this->package_error       = __( 'This site is on the AyeCode v3 beta, so this only updates from the AyeCode update server, which could not be reached. Please try again later.', 'external-updates' );
			$this->package_error_plain = true;
		}
		$item_id = 0;
		$license = '';
		$beta    = false;

		// Stable site: a core offered from the API (a 2.x fix) has no update headers either.
		$stable_core = ! $no_package && ! empty( $extra['plugin'] ) ? External_Updates_V3::stable_core_id( $extra['plugin'] ) : 0;

		if ( $stable_core ) {
			$item_id = $stable_core;
		} elseif ( ! empty( $extra['plugin'] ) || ! empty( $extra['theme'] ) ) {
			$type     = ! empty( $extra['plugin'] ) ? 'plugin' : 'theme';
			$slug     = $extra[ $type ];
			$packages = $this->get_packages_for_update( $type );

			if ( ! is_string( $slug ) || empty( $packages[ $slug ]['Update ID'] ) ) {
				return $options;
			}

			// An empty package is only ours to ask about when the item updates from an AyeCode store.
			if ( $no_package && ( empty( $packages[ $slug ]['Update URL'] ) || ! External_Updates_API::is_ours( $packages[ $slug ]['Update URL'] ) || External_Updates_API::is_down() ) ) {
				return $options;
			}

			// As the update check sends it (get_packages_for_update_by_src()).
			$keys    = $this->get_keys();
			$item_id = absint( $packages[ $slug ]['Update ID'] );
			$license = isset( $keys[ $slug ]->key ) ? $keys[ $slug ]->key : '';
			$beta    = ! empty( $packages[ $slug ]['beta'] );
		} elseif ( ! $no_package && isset( $this->install_packages[ $options['package'] ] ) ) {
			$item_id = $this->install_packages[ $options['package'] ]['item_id'];
			$license = $this->install_packages[ $options['package'] ]['license'];
		}

		if ( ! $item_id ) {
			return $options;
		}

		$package = External_Updates_API::download_link( $item_id, $license, $beta );

		if ( ! is_wp_error( $package ) ) {
			$options['package']        = $package;
			$this->package_error       = '';
			$this->package_error_plain = false;
		} elseif ( 'api_error' === $package->get_error_code() ) {
			// A refusal from the API (403/404) carries a message written for the customer. Transport and token
			// errors do not, so those keep the generic text.
			$this->package_error = (string) $package->get_error_message();

			// v3 channel: "no v3 version yet" (409 v3_no_build) has nothing to do with a licence key.
			$refusal                   = $package->get_error_data();
			$this->package_error_plain = $v3_item || ( is_array( $refusal ) && isset( $refusal['error'] ) && 'v3_no_build' === $refusal['error'] );
		}

		return $options;
	}

	/**
	 * Set plugin update errors.
	 *
	 * @since 1.0.0
	 *
	 * @global object $wpdb WordPress Database object.
	 *
	 * @param bool $false   Whether to bail without returning the package. Default false.
	 * @param string $src   The package file url.
	 * @param object $Uthis The WP_Upgrader instance.
	 * @param array $hook_extra The upgrader's hook_extra (WP 5.5+): names the plugin or theme when the skin does not
	 *                          (single and automatic updates; only bulk skins carry plugin_info).
	 *
	 * @return mixed
	 */
	public function update_errors( $false, $src, $Uthis, $hook_extra = array() ) {
		self::$_upgrade = true; // set doing upgrade

		if ( ! is_object( $Uthis ) || ! isset( $Uthis->strings['no_package'] ) ) {
			return $false;
		}

		$plugin_info = isset( $Uthis->skin->plugin_info ) && is_array( $Uthis->skin->plugin_info ) ? $Uthis->skin->plugin_info : array();
		if ( empty( $plugin_info['Update ID'] ) && is_array( $hook_extra ) && ! empty( $hook_extra['plugin'] ) && is_string( $hook_extra['plugin'] ) ) {
			$packages    = $this->get_packages_for_update( 'plugin' );
			$plugin_info = isset( $packages[ $hook_extra['plugin'] ] ) ? $packages[ $hook_extra['plugin'] ] : array();
		}
		$theme_info = isset( $Uthis->skin ) && ! empty( $Uthis->skin->theme_info ) ? $Uthis->skin->theme_info : null;
		if ( ! $theme_info && is_array( $hook_extra ) && ! empty( $hook_extra['theme'] ) && is_string( $hook_extra['theme'] ) ) {
			$theme_info = wp_get_theme( $hook_extra['theme'] );
		}

		if ( ! empty( $plugin_info['Update ID'] ) ) {// check if we are dealing with a plugin that requires a licence key
			$name = ! empty( $plugin_info['Name'] ) ? $plugin_info['Name'] : __( 'Plugin Name', 'external-updates' );
			$type = 'plugin';
		} elseif ( $theme_info && $theme_info->exists() && $theme_info->get( "Update ID" ) ) {// check if we are dealing with a theme that requires a licence key
			$name = ( $theme_info->get("Name") ) ? $theme_info->get("Name") : __( 'Theme Name', 'external-updates' );
			$type = 'theme';
		} else {
			return $false;
		}

		// Rebuilt from core's own string for every item, so in a bulk update each one shows its own reason.
		$id = spl_object_hash( $Uthis );
		if ( ! isset( $this->no_package_base[ $id ] ) ) {
			$this->no_package_base[ $id ] = $Uthis->strings['no_package'];
		}
		$Uthis->strings['no_package'] = $this->no_package_base[ $id ] . ' ' . $this->no_package_message( $type, $name );

		// if it gives a package url but fails to download then show a link to the package which will probably give a reason for the first instance only so we replace the links on the fly with JS for the rest.
		if ( ! empty( $src ) && isset( $Uthis->strings['download_failed'] ) && strpos( $Uthis->strings['download_failed'], 'wpeu-download-failed-error' ) === false ) {
			$Uthis->strings['download_failed'] = wp_sprintf( __( '%s ( more info ) %s', 'external-updates' ), "<a class='wpeu-download-failed-error' href='" . esc_url( $src ) . "' target='_blank' rel='noopener noreferrer'>","</a>" ) .' - ' . $Uthis->strings['download_failed'];
		}

		return $false;
	}

	/**
	 * Turns AyeCode store addresses in already escaped text into links that open in a new tab (the bulk update
	 * screen runs in an iframe). Only https URLs on our own domains; everything else stays plain text.
	 *
	 * @since 2.0.2
	 *
	 * @param string $escaped Text that has been through esc_html().
	 * @return string
	 */
	private static function link_our_urls( $escaped ) {
		return preg_replace_callback(
			'#https://[a-z0-9.-]+(?:/[^\s<>"\'()]*)?#i',
			function ( $m ) {
				$url = rtrim( $m[0], '.,;:!?' );
				if ( ! External_Updates_API::is_ours( $url ) ) {
					return $m[0];
				}
				return '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $url ) . '</a>' . substr( $m[0], strlen( $url ) );
			},
			$escaped
		);
	}

	/**
	 * The text added to core's "Update package not available." for a licensed plugin or theme: the API's reason when
	 * it refused a download link for this item (not activated on this domain, expired, disabled), else the generic
	 * ask for a licence key. Either way it says where the key is entered.
	 *
	 * @since 2.0.1
	 *
	 * @param string $type 'plugin' or 'theme'.
	 * @param string $name The plugin or theme name.
	 * @return string
	 */
	private function no_package_message( $type, $name ) {
		$network = is_network_admin();

		if ( 'theme' === $type ) {
			$where = $network
				? wp_sprintf( __( 'Themes > %s > Theme Details > Licence key (on the main site)', 'external-updates' ), $name )
				: wp_sprintf( __( 'Themes > %s > Theme Details > Licence key', 'external-updates' ), $name );
		} else {
			$where = $network
				? wp_sprintf( __( 'Plugins > %s > Licence key (on the main site)', 'external-updates' ), $name )
				: wp_sprintf( __( 'Plugins > %s > Licence key', 'external-updates' ), $name );
		}

		if ( '' !== $this->package_error && $this->package_error_plain ) {
			return self::link_our_urls( esc_html( $this->package_error ) );
		}

		if ( '' !== $this->package_error ) {
			/* translators: 1: the reason the licence server gave, 2: where the licence key is entered */
			return wp_sprintf( __( '%1$s The licence key is under: %2$s.', 'external-updates' ), self::link_our_urls( esc_html( $this->package_error ) ), $where );
		}

		/* translators: %s: where the licence key is entered */
		return wp_sprintf( __( 'A licence key is required to update, please enter it under: %s.', 'external-updates' ), $where );
	}

	/**
	 * Fires after each row in the Plugins list table.
	 *
	 * @since 1.0.0
	 *
	 * @param string $plugin_file Path to the plugin file, relative to the plugins directory.
	 * @param array  $plugin_data An array of plugin data.
	 * @param string $status      Status of the plugin. Defaults are 'All', 'Active',
	 *                            'Inactive', 'Recently Activated', 'Upgrade', 'Must-Use',
	 *                            'Drop-ins', 'Search'.
	 */
	public function show_requires_licence( $plugin_file, $plugin_data, $status ) {
		$keys = $this->get_keys();

		if ( isset( $plugin_data['Update ID'] ) && $plugin_data['Update ID'] && isset( $plugin_data['Update URL'] ) && strpos( $plugin_data['Update URL'], 'https://github.com/' ) !== 0 ) {
			if ( ! isset( $keys[ $plugin_file ] ) || ! is_object( $keys[ $plugin_file ] ) || empty( $keys[ $plugin_file ]->key ) ) {
			?>
			<tr class="wpeu-plugin-licence-required" data-plugin="<?php echo esc_attr( $plugin_file ); ?>">
				<td colspan="3" class="plugin-update colspanchange">
					<div class="notice inline notice-warning notice-alt" style="margin:0 10px 7px 30px">
						<p><?php
						if ( is_network_admin() ) {
							esc_html_e( 'This plugin requires a valid licence key to enable automatic updates. Please enter it on the plugins page of the main site where you use the plugin.', 'external-updates' );
						} else {
							esc_html_e( 'This plugin requires a valid licence key to enable automatic updates.', 'external-updates' );
						}
						?></p>
					</div>
				</td>
			</tr>
			<?php
			}
		}
	}

	/**
	 * Adds our own parameters to the plugin header DocBlock info.
	 *
	 * @since 1.0.0
	 * @param array $headers The plugin header info array.
	 * @return array The plugin header array info.
	 */
	public function  add_extra_package_headers( $headers ) {
		$headers_extra = array(
			'UpdateURL' => 'Update URL',
			'UpdateID' => 'Update ID',
		);

		$all_headers = array_merge( $headers_extra, (array) $headers);

		return $all_headers;
	}

	/**
	 * The source name from githib downloads need to be changed to match the package name.
	 * 
	 * @param string $source File source location.
	 * @param string $remote_source Remote file source location.
	 * @param WP_Upgrader $upgrader WP_Upgrader instance.
	 * @param array $hook_extra Extra arguments passed to hooked filters.
	 * @return string The fixed source location.
	 */
	public function fix_source_destination( $source, $remote_source, $upgrader, $hook_extra ) {
		$type = '';

		if ( isset( $hook_extra['theme'] ) && $hook_extra['theme'] ) {
			$type = 'theme';
		} elseif ( isset( $hook_extra['plugin'] ) && $hook_extra['plugin'] ) {
			$type = 'plugin';
		}

		// Is it the type we are looking for
		if ( $type ) {
			global $wp_filesystem; // We need the file system

			if ( $type == 'theme' ) {
				$theme              = wp_get_theme( $hook_extra[ $type ] );
				$update_url         = $theme->get( 'Update URL' );
				$proper_destination = trailingslashit( dirname( $source ) ) . trailingslashit( $hook_extra[ $type ] );
			} else {
				// Set plugin_info if not set
				if ( ! isset( $upgrader->skin->plugin_info ) && isset( $upgrader->skin->plugin ) ) {
					$upgrader->skin->plugin_info = get_plugin_data( WP_PLUGIN_DIR . '/' . $upgrader->skin->plugin, false, true );
				}

				$update_url = isset( $upgrader->skin->plugin_info['Update URL'] ) ? $upgrader->skin->plugin_info['Update URL'] : '';

				if ( strpos( $hook_extra[ $type ], '/' ) !== false ) { // Its a folder
					$proper_destination = trailingslashit( dirname( $source ) ) . trailingslashit( dirname( $hook_extra[ $type ] ) );
				} else { // Its a file, no need to change folder name
					return $source;
				}
			}

			// If its a github package we need to move the folder to the correctly named folder
			if ( strpos( $update_url, '://github.com/' ) !== false ) {
				if ( untrailingslashit( $source ) === untrailingslashit( $proper_destination ) ) {
					return $source;
				}

				$result = $wp_filesystem->move( $source, $proper_destination );

				if ( is_wp_error( $result ) ) {
					return $result;
				} elseif ( ! $result ) {
					return new WP_Error( 'wpeu_rename_source_failed', __( 'Unable to rename the update package folder.', 'external-updates' ) );
				} else {
					$source = $proper_destination;
				}
			}
		}

		return $source;
	}

	/**
	 * Renders the link for the row actions on the plugins page.
	 *
	 * @since 1.0
	 *
	 * @param array $actions An array of row action links.
	 *
	 * @return array
	 */
	public function render_plugin_action_links( $actions, $plugin_file, $plugin_data, $context ) {
		if ( isset( $plugin_data['Update ID'] ) && $plugin_data['Update ID'] != '' && isset( $plugin_data['Update URL'] ) && strpos( $plugin_data['Update URL'], 'https://github.com/' ) !== 0 ) {
			$actions[] = $this->render_licence_actions( $plugin_file, 'plugin' );
		}

		return $actions;
	}

	/**
	 * Adds the theme licence actions to the theme description.
	 *
	 * @since 1.1.0
	 * @param array $prepared_themes The array of theme info.
	 * @return array The modified theme array info.
	 */
	public function add_theme_licence_actions( $prepared_themes ) {
		$themes  = $this->get_packages_for_update( 'theme' );

		if ( ! empty( $themes ) ) {
			foreach( $themes as $key => $theme ) {
				if ( isset( $prepared_themes[ $key ] ) ) {
					if ( ! empty( $theme['Update ID'] ) ) { // Only show key input if a Update ID is set.
						$prepared_themes[ $key ]['description'] = $this->render_licence_actions( $key, 'theme' ) . $prepared_themes[ $key ]['description'];
					}
				}
			}
		}

		return $prepared_themes;
	}

	/**
	 * Builds the frontend html code to activate and deactivate licences.
	 *
	 * @param string $slug The plugin/theme slug or filename.
	 * @param string $type The type of package, `plugin` or `theme`.
	 * @return string The html to output.
	 */
	public function render_licence_actions( $slug, $type, $item_ids = array() ) {
		$ajax_nonce = wp_create_nonce( "exup-ajax-security" );
		$keys       = $this->get_keys();

		if ( isset( $keys[ $slug ] ) && is_object( $keys[ $slug ] ) && ! empty( $keys[ $slug ]->key ) ) {
			$key                  = sanitize_text_field( $keys[ $slug ]->key );
			$deactivate_display   = "";
			$activate_display     = " display:none;";
			$key_disabled         = "disabled";
			$licence_class        = "external-updates-active";
			$licence_notice_class = "";
		} else {
			$deactivate_display   = "display:none;";
			$activate_display     = "";
			$key                  = '';
			$key_disabled         = '';
			$licence_class        = '';
			$licence_notice_class = "notice-warning";
		}

		$html     = '';
		$key      = esc_attr( $key );
		$js_slug  = esc_js( $slug );
		$js_nonce = esc_js( $ajax_nonce );

		if ( $type == 'plugin' ) {
			// activate link
			$html .= '<a href="javascript:void(0);" class="external-updates-licence-toggle ' . $licence_class . '" onclick="exup_enter_licence_key(this);" >' . esc_html( _x( 'Licence key', 'Plugin action link label.', 'external-updates' ) ) . '</a>';

			// add licence activation html
			$html .= '<div class="external-updates-key-input" style="display:none;">';
			$html .= '<p>';
			$html .= '<input ' . $key_disabled . ' type="text" value="' . $key . '" class="external-updates-key-value" placeholder="' . esc_attr__( 'Enter your licence key', 'external-updates' ) . '" style="vertical-align:middle;margin:0;padding-left:.5rem;padding-right:.5rem"/>';
			$html .= '<span style="vertical-align:middle;' . $deactivate_display . '" class="button-primary" title="' . esc_attr__( 'Deactivate licence key', 'external-updates' ) . '" data-text-progress="' . esc_attr__( 'Deactivating...', 'external-updates' ) . '" onclick="exup_deactivate_licence_key(this,\'' . $js_slug . '\',\'' . $js_nonce . '\');">' . esc_html__( 'Deactivate', 'external-updates' ) . '</span>';
			$html .= '<span style="vertical-align:middle;' . $activate_display . '" class="button-primary" title="' . esc_attr__( 'Activate licence key', 'external-updates' ) . '" data-text-progress="' . esc_attr__( 'Activating...', 'external-updates' ) . '" onclick="exup_activate_licence_key(this,\'' . $js_slug . '\',\'' . $js_nonce . '\');">' . esc_html__( 'Activate', 'external-updates' ) . '</span>';
			$html .= '</p>';
			$html .= '</div>';
		} elseif ( $type == 'theme' ) {
			$html .= '<div class="notice ' . $licence_notice_class . ' notice-success notice-alt notice-large wpeu-theme-notice">';
			$html .= '<p>'. esc_html__( 'A valid licence key is required to enable automatic updates.', 'external-updates' ) .'</p>';

			// add licence activation html
			$html .= '<div class="external-updates-key-input">';
			$html .= '<p>';
			$html .= '<input ' . $key_disabled . ' type="text" value="' . $key . '" class="external-updates-key-value" placeholder="' . esc_attr__( 'Enter your licence key', 'external-updates' ) . '" />';
			$html .= '<span style="' . $deactivate_display . '" class="button-primary" title="' . esc_attr__( 'Deactivate licence key', 'external-updates' ) . '" onclick="exup_deactivate_theme_licence_key(this,\'' . $js_slug . '\',\'' . $js_nonce . '\');">' . esc_html__( 'Deactivate', 'external-updates' ) . '</span>';
			$html .= '<span style="' . $activate_display . '" class="button-primary" title="' . esc_attr__( 'Activate licence key', 'external-updates' ) . '" onclick="exup_activate_theme_licence_key(this,\'' . $js_slug . '\',\'' . $js_nonce . '\');">' . esc_html__( 'Activate', 'external-updates' ) . '</span>';
			$html .= '</p>';
			$html .= '</div>';

			$html .= '</div>';
		} elseif ( $type == 'membership' ) {
			$js_ids = esc_js( implode( ',', array_map( 'absint', (array) $item_ids ) ) );

			// add licence activation html
			$html .= '<p>';
			$html .= '<input ' . $key_disabled . ' type="text" value="' . $key . '" class="external-updates-key-value" placeholder="' . esc_attr__( 'Enter your licence key', 'external-updates' ) . '" />';
			$html .= '<span style="' . $deactivate_display . '" class="button-primary" title="' . esc_attr__( 'Deactivate licence key', 'external-updates' ) . '" onclick="exup_deactivate_membership_licence_key(this,\'' . $js_slug . '\',\'' . $js_nonce . '\',\'' . $js_ids . '\');">' . esc_html__( 'Deactivate', 'external-updates' ) . '</span>';
			$html .= '<span style="' . $activate_display . '" class="button-primary" title="' . esc_attr__( 'Activate licence key', 'external-updates' ) . '" onclick="exup_activate_membership_licence_key(this,\'' . $js_slug . '\',\'' . $js_nonce . '\',\'' . $js_ids . '\');">' . esc_html__( 'Activate', 'external-updates' ) . '</span>';
			$html .= '</p>';
		}

		return $html;
	}

	/**
	 * Fires after each row in the Plugins list table.
	 *
	 * @since 1.0.0
	 *
	 * @param string $plugin_file Path to the plugin file, relative to the plugins directory.
	 * @param array  $plugin_data An array of plugin data.
	 * @param string $status      Status of the plugin. Defaults are 'All', 'Active',
	 *                            'Inactive', 'Recently Activated', 'Upgrade', 'Must-Use',
	 *                            'Drop-ins', 'Search'.
	 */
	public function show_upgrade_notice( $plugin_file, $plugin_data, $status ) {
		if ( isset( $plugin_data['Update ID'] ) && $plugin_data['Update ID'] ) {
			if ( isset( $plugin_data['upgrade_notice'] ) && is_string( $plugin_data['upgrade_notice'] ) && strlen( trim( $plugin_data['upgrade_notice'] ) ) > 0 ) {
				$class = 'inactive';

				if ( ! is_network_admin() && is_plugin_active( $plugin_file ) ) {
					$class = 'active';
				}
				?>
				<tr class="<?php echo esc_attr( $class ); ?> wpeu-plugin-upgrade-notice" data-plugin="<?php echo esc_attr( $plugin_file ); ?>">
					<td colspan="3" class="wpeu-upgrade-notice colspanchange">
						<p><?php echo wp_kses_post( $plugin_data['upgrade_notice'] ); ?></p>
					</td>
				</tr>
				<?php
			}
		}
	}

	/**
	 * Style and escape the upgrade notice.
	 *
	 * @since 1.1.2
	 * @param $notice string The upgrade notice string.
	 * @param $name string The plugin name.
	 *
	 * @return string The styled and escaped upgrade notice.
	 */
	public function upgrade_notice_output($notice,$name) {
		$html = '<p style="background-color: #d54e21; padding: 10px; color: #f9f9f9; margin-top: 10px">';
		$html .= '<strong>' . sprintf( __( 'IMPORTANT UPGRADE NOTICE ( %s ):', 'external-updates' ), esc_html( $name ) ).'</strong> ';
		$html .= esc_html( $notice ) . '</p>';

		return $html;
	}

	/**
	 * Add a "View details" link to the plugin row meta for WPEU plugins.
	 *
	 * @param array  $plugin_meta An array of the plugin's metadata.
	 * @param string $plugin_file Path to the plugin file relative to the plugins directory.
	 * @param array  $plugin_data An array of plugin data.
	 * @param string $status      Status filter currently applied to the plugin list.
	 * @return array
	 */
	public function plugin_row_meta($plugin_meta, $plugin_file, $plugin_data, $status) {
		// Check if we are using WPEU
		if ( ! empty( $plugin_data['Update URL'] ) && ! empty( $plugin_data['Update ID'] ) ) {
			$plugin_name = $plugin_data['Name'];

			$plugin_meta[] = sprintf( '<a href="%s" class="thickbox open-plugin-details-modal" aria-label="%s" data-title="%s">%s</a>',
				esc_url( add_query_arg( array(
					'tab'        => 'plugin-information',
					'plugin'     => rawurlencode( $plugin_file ),
					'width'      => 600,
					'height'     => 550,
					'update_url' => rawurlencode( $plugin_data['Update URL'] ),
					'item_id'    => absint( $plugin_data['Update ID'] ),
					'TB_iframe'  => 'true',
				), network_admin_url( 'plugin-install.php' ) ) ),
				esc_attr( sprintf( __( 'More information about %s', 'external-updates' ), $plugin_name ) ),
				esc_attr( $plugin_name ),
				esc_html__( 'View details', 'external-updates' )
			);
		}

		return $plugin_meta;
	}

	/**
	 * Add a membership key if it exists.
	 *
	 * @param $query_args
	 * @param $api_url
	 * @param $section_id
	 *
	 * @return mixed
	 */
	public function edd_api_query_args( $query_args, $api_url, $section_id ) {
		$url_parts = parse_url( $api_url );

		if ( isset( $url_parts['host'] ) ) {
			$host = $url_parts['host'];
			$keys = $this->get_keys();

			if ( isset( $keys[ $host ] ) ) {
				$query_args['license'] = $keys[ $host ]->key;
			}
		}

		return $query_args;
	}

	public function edd_api_button_args( $button_args ) {
		//if()
//		$button_args = array(
//			'type' => $current_tab,
//			'button_text' => __('Free','geodirectory'),
//			'price_text' => __('Free','geodirectory'),
//			'link' => isset( $addon->info->link) ? $addon->info->link : '', // link to product
//			'url' => isset( $addon->info->link) ? $addon->info->link : '', // button url
//			'class' => 'button-primary',
//			'install_status' => 'get',
//			'installed' => false,
//			'price' => '',
//			'licensing' => isset( $addon->licensing->enabled) && $addon->licensing->enabled ? true : false,
//			'license' => isset( $addon->licensing->license) && $addon->licensing->license ? $addon->licensing->license : '',
//			'onclick' => '',
//			'slug' => isset( $addon->info->slug) ? $addon->info->slug : '',
//			'active' => false,
//			'file' => ''
//		);

		if ( isset( $button_args['type'] ) && $button_args['type'] == 'addons' ) {
			// If not installed then change the button text to install
			if ( empty( $button_args['installed'] ) && ! empty( $button_args['update_url'] ) ) {
				// free
				if ( $button_args['licensing'] === false || ( isset( $button_args['price'] ) && $button_args['price'] == '0.00' ) ) {
					$button_args['button_text'] = __( 'Install', 'external-updates' );
					$slug       = isset( $button_args['slug'] ) ? sanitize_text_field( $button_args['slug'] ) : '';
					$nonce      = wp_create_nonce( 'updates' );
					$item_id    = isset( $button_args['id'] ) ? absint( $button_args['id'] ) : '';
					$licence    = 'free';
					$update_url = isset( $button_args['update_url'] ) ? esc_url_raw( $button_args['update_url'] ) : '';
					$button_args['onclick'] = 'wpeu_install_plugin(this,' . self::js_args( array( $slug, $nonce, $update_url, $item_id, $licence ) ) . '); return false;';
				} elseif ( $button_args['licensing'] && empty( $button_args['license'] ) ) { // needs licence
					$button_args['button_text'] = __( 'Install', 'external-updates' );
					$slug       = isset( $button_args['slug'] ) ? sanitize_text_field( $button_args['slug'] ) : '';
					$nonce      = wp_create_nonce( 'updates' );
					$item_id    = isset( $button_args['id'] ) ? absint( $button_args['id'] ) : '';
					$update_url = isset( $button_args['update_url'] ) ? esc_url_raw( $button_args['update_url'] ) : '';
					$button_args['onclick'] = 'wpeu_licence_popup(this,' . self::js_args( array( $slug, $nonce, $update_url, $item_id, 'plugin' ) ) . '); return false;';
				} elseif ( $button_args['licensing'] && $button_args['license'] ) { // has licence
					$button_args['button_text'] = __( 'Install', 'external-updates' );
					$slug       = isset( $button_args['slug'] ) ? sanitize_text_field( $button_args['slug'] ) : '';
					$nonce      = wp_create_nonce( 'updates' );
					$item_id    = isset( $button_args['id'] ) ? absint( $button_args['id'] ) : '';
					$licence    = isset( $button_args['license'] ) ? sanitize_text_field( $button_args['license'] ) : 'license';
					$update_url = isset( $button_args['update_url'] ) ? esc_url_raw( $button_args['update_url'] ) : '';
					$button_args['onclick'] = 'wpeu_install_plugin(this,' . self::js_args( array( $slug, $nonce, $update_url, $item_id, $licence ) ) . '); return false;';
				}
			}
		}

		if ( isset( $button_args['type'] ) && $button_args['type'] == 'themes' ) {
			// If not installed then change the button text to install
			if ( empty( $button_args['installed'] ) && ! empty( $button_args['update_url'] ) ) {
				// free
				if ( $button_args['licensing'] === false || ( isset( $button_args['price'] ) && $button_args['price'] == '0.00' ) && ! empty( $button_args['update_url'] ) ) {
					$button_args['button_text'] = __( 'Install', 'external-updates' );
					$slug       = isset( $button_args['slug'] ) ? sanitize_text_field( $button_args['slug'] ) : '';
					$nonce      = wp_create_nonce( 'updates' );
					$item_id    = isset( $button_args['id'] ) ? absint( $button_args['id'] ) : '';
					$licence    = 'free';
					$update_url = isset( $button_args['update_url'] ) ? esc_url_raw( $button_args['update_url'] ) : '';
					$button_args['onclick'] = 'wpeu_install_theme(this,' . self::js_args( array( $slug, $nonce, $update_url, $item_id, $licence ) ) . '); return false;';
				} elseif ( $button_args['licensing'] && empty( $button_args['license'] ) ) { // needs licence
					$button_args['button_text'] = __( 'Install', 'external-updates' );
					$slug       = isset( $button_args['slug'] ) ? sanitize_text_field( $button_args['slug'] ) : '';
					$nonce      = wp_create_nonce( 'updates' );
					$item_id    = isset( $button_args['id'] ) ? absint( $button_args['id'] ) : '';
					$update_url = isset( $button_args['update_url'] ) ? esc_url_raw( $button_args['update_url'] ) : '';
					$button_args['onclick'] = 'wpeu_licence_popup(this,' . self::js_args( array( $slug, $nonce, $update_url, $item_id, 'theme' ) ) . '); return false;';
				} elseif ( $button_args['licensing'] && $button_args['license'] ) { // has licence
					$button_args['button_text'] = __( 'Install', 'external-updates' );
					$slug       = isset( $button_args['slug'] ) ? sanitize_text_field( $button_args['slug'] ) : '';
					$nonce      = wp_create_nonce( 'updates' );
					$item_id    = isset( $button_args['id'] ) ? absint( $button_args['id'] ) : '';
					$licence    = isset( $button_args['license'] ) ? sanitize_text_field( $button_args['license'] ) : 'license';
					$update_url = isset( $button_args['update_url'] ) ? esc_url_raw( $button_args['update_url'] ) : '';
					$button_args['onclick'] = 'wpeu_install_theme(this,' . self::js_args( array( $slug, $nonce, $update_url, $item_id, $licence ) ) . '); return false;';
				}
			}
		}

		return $button_args;
	}

	/**
	 * Callback for this 'wp_unique_filename' filter that adjusts the filename created in wp_tempnam()
	 * @param string $filename The filename being created
	 * @param string $ext The file's extension
	 * @param string $dir The file's directory
	 * @param callback $unique_filename_callback The unique filename callback reference
	 * @return string The file name to use
	 */
	public static function filter_unique_filename( $filename, $ext, $dir, $unique_filename_callback ) {
		if ( self::$_upgrade && ( strlen( $filename ) > 120 && '.tmp' === $ext ) ) {
			$file = tempnam( $dir, 'wpeu' );	// creates a new, guaranteed unique filename with 'wpeu' prefix
			@unlink( $file );					// remove the file, since we're changing the name by adding an extension
			$file .= $ext;						// add the extension to the filename being returned
			// the file name returned will not exist. this is the expected behavior in wp_tempnam()
			return basename( $file );			// return just the filename since wp_tempnam() adds the directory
		}

		return $filename;						// the upgrade process is not happening, just return the original filename value
	}

}
