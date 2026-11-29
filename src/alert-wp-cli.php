<?php
/**
 * WP CLI commands for working with alert states
 *
 * @package BU_Alert
 */

namespace BU\Plugins\Alert;

/**
 * Very simple command that just grabs all the open alerts and formats them as a table
 *
 * @since 3.0.0
 *
 * @return void
 */
function list_alerts() {
	$alert_options = get_all_open_alerts();

	// Parse alert options for display.
	$alerts = array_map(
		function( $alert ) {
			return array(
				'site_id'     => $alert['site_id'],
				'meta_key'    => $alert['meta_key'],
				'msg'         => $alert['meta_value']['msg'],
				'started_on'  => $alert['meta_value']['started_on'],
				'incident_id' => $alert['meta_value']['incident_id'],
			);
		},
		$alert_options
	);

	\WP_CLI\Utils\format_items( 'table', $alerts, array( 'site_id', 'meta_key', 'msg', 'started_on', 'incident_id' ) );
}

\WP_CLI::add_command( 'alert list', __NAMESPACE__ . '\list_alerts' );

/**
 * List all open incidents from the Everbridge API
 *
 * @since 3.0.0
 *
 * @return void
 */
function list_everbridge_incidents() {
	// Display a table of open incidents.
	\WP_CLI\Utils\format_items( 'table', get_eb_open_incidents(), array( 'id', 'title', 'body', 'received_url' ) );
}

\WP_CLI::add_command( 'alert list-everbridge', __NAMESPACE__ . '\list_everbridge_incidents' );

/**
 * Stops all active alerts for the entire network
 *
 * @since 3.0.0
 *
 * @return void
 */
function stop_all() {
	// Remove the the expired alerts.
	$removed_alerts = array_map(
		function ( $alert ) {
			remove_alert_option( $alert );
			return "{$alert['site_id']}: {$alert['meta_key']}";
		},
		get_all_open_alerts()
	);

	// Rebuild the homepage.
	if ( function_exists( '\BU\Themes\R_Editorial\BU_Homepage\bu_homepage_trigger_action' ) ) {
		\BU\Themes\R_Editorial\BU_Homepage\bu_homepage_trigger_action();
	}

	// Log results.
	array_map(
		function( $removed_alert ) {
			\WP_CLI::log( "Removed alert {$removed_alert}" );
		},
		$removed_alerts
	);
}

\WP_CLI::add_command( 'alert stop-all', __NAMESPACE__ . '\stop_all' );

/**
 * Manually start an alert on the current domain with a specified message
 *
 * <message>
 * : An alert message to display
 *
 * @param array $args Accepts an alert message as a command line argument.
 * @return void
 */
function start_manual( $args ) {
	global $current_site;

	// Get the site id for the current site.
	$site_ids[] = get_id_for_domain( $current_site->domain );

	$result = \BU_AlertsPlugin::startAlert(
		$args[0],
		$site_ids,
		'emergency',
		'manual'
	);

	// Rebuild the homepage.
	if ( function_exists( '\BU\Themes\R_Editorial\BU_Homepage\bu_homepage_trigger_action' ) ) {
		\BU\Themes\R_Editorial\BU_Homepage\bu_homepage_trigger_action();
	}

	\WP_CLI::success( wp_json_encode( $result ) );
}

\WP_CLI::add_command( 'alert start-manual', __NAMESPACE__ . '\start_manual' );

/**
 * Removes alerts that have been closed in Everbridge
 *
 * First gets all of the open alerts in WordPress. If there aren't any, it exits.
 * Then it gets all of the open incidents in Everbridge.  It compares the two lists by incident ID
 * (which was recorded when the alert was initiated).  If there are WordPress alerts without matching
 * open incidents in Everbridge, they must have been closed so it removes them.
 *
 * @since 3.0.0
 *
 * @return void
 */
function expire_everbridge_alerts() {
	global $wp_object_cache;

	// Get all of the current alert options from the WP multisite network.
	$open_alert_options = get_all_open_alerts();

	// If there are no open alerts in WordPress, don't bother checking with Everbridge.
	if ( ! count( $open_alert_options ) > 0 ) {
		\WP_CLI::success( 'No WordPress alerts found' );
		die();
	}

	// Get the open incident ids from Everbridge.
	$open_incident_ids = get_open_incident_ids();

	// Check for alerts with incident ids that are no longer active in Everbridge.
	$expired_incidents = get_expired_incidents( $open_alert_options, $open_incident_ids );

	// Remove the the expired alerts.
	$removed_alerts = array_map(
		function ( $alert ) {
			remove_alert_option( $alert );
			return "{$alert['site_id']}: {$alert['meta_key']}";
		},
		$expired_incidents
	);

	// If the expired incidents array wasn't empty, then flush the cache and rebuild the homepage.
	if ( $expired_incidents ) {
		$flush_result = $wp_object_cache->flush( 0 );

		// Rebuild the homepage.
		if ( function_exists( '\BU\Themes\R_Editorial\BU_Homepage\bu_homepage_trigger_action' ) ) {
			\BU\Themes\R_Editorial\BU_Homepage\bu_homepage_trigger_action();
		}

		// Log result and exit.
		\WP_CLI::success( "Expired alerts removed, cache flush result was {$flush_result}" );
		array_map(
			function( $removed_alert ) {
				\WP_CLI::log( "Removed alert {$removed_alert}" );
			},
			$removed_alerts
		);
		return;
	}

	\WP_CLI::success( 'No expired events found.' );
}

\WP_CLI::add_command( 'alert expire', __NAMESPACE__ . '\expire_everbridge_alerts' );

/**
 * Reconciles this spoke with the hub's current state
 *
 * Reads the hub's signed state, checks it, and makes this spoke's stored alerts match. Logs one line
 * for monitoring: bu-alert-sync status=in_sync|corrected|superseded|hub_unreachable|rejected. Exits 1
 * when the hub can't be reached or its state is rejected, and keeps the alerts this spoke has.
 *
 * @since 3.1.0
 *
 * @return void
 */
function sync_state() {
	if ( 'spoke' !== relay_role() || ! defined( 'BU_ALERT_HUB_STATE_URL' ) ) {
		\WP_CLI::error( 'Not a spoke: set BU_ALERT_HUB_PUBLIC_KEY and BU_ALERT_HUB_STATE_URL.' );
	}

	// The query string keeps any cache between here and the hub from answering.
	$response = wp_remote_get(
		add_query_arg( 'bu_alert_sync', uniqid(), \BU_ALERT_HUB_STATE_URL ),
		array( 'timeout' => SYNC_TIMEOUT )
	);
	$code     = wp_remote_retrieve_response_code( $response );

	if ( is_wp_error( $response ) || 200 !== (int) $code ) {
		$reason = is_wp_error( $response ) ? $response->get_error_code() . ' detail="' . $response->get_error_message() . '"' : "http_{$code}";
		\WP_CLI::log( "bu-alert-sync status=hub_unreachable reason={$reason}" );
		\WP_CLI::halt( 1 );
	}

	$state = verify_envelope( json_decode( wp_remote_retrieve_body( $response ), true ) );

	// A newer push arrived while this was in flight, so this spoke is already current.
	if ( is_wp_error( $state ) && 'bu_alert_out_of_order' === $state->get_error_code() ) {
		\WP_CLI::log( 'bu-alert-sync status=superseded reason=bu_alert_out_of_order' );
		return;
	}

	if ( is_wp_error( $state ) ) {
		\WP_CLI::log( 'bu-alert-sync status=rejected reason=' . $state->get_error_code() . ' detail="' . $state->get_error_message() . '"' );
		\WP_CLI::halt( 1 );
	}

	$changes = apply_state( $state );
	\WP_CLI::log( 'bu-alert-sync status=' . ( $changes ? 'corrected' : 'in_sync' ) . " changes={$changes}" );
}

\WP_CLI::add_command( 'alert sync', __NAMESPACE__ . '\sync_state' );

/**
 * Pushes the hub's current state to every spoke now, and prints each answer
 *
 * The check that a push arrives, and an operator's view of the spokes. Exits 1 if any spoke failed.
 *
 * @since 3.1.0
 *
 * @return void
 */
function push_spokes() {
	if ( 'hub' !== relay_role() ) {
		\WP_CLI::error( 'Not the hub: set BU_ALERT_HUB_SECRET_KEY.' );
	}

	$lines = push_state();
	if ( ! $lines ) {
		\WP_CLI::error( 'No spokes: set BU_ALERT_SPOKES.' );
	}

	foreach ( $lines as $line ) {
		\WP_CLI::log( $line );
	}

	// Exits 1 if any spoke failed, found by the text of its line. Rewording the line must keep " status=failed ".
	if ( preg_grep( '/ status=failed /', $lines ) ) {
		\WP_CLI::halt( 1 );
	}
}

\WP_CLI::add_command( 'alert spokes', __NAMESPACE__ . '\push_spokes' );

/**
 * Prints a new key pair for a hub and its spokes
 *
 * The secret key goes in the hub's BU_ALERT_HUB_SECRET_KEY, and the public key in each spoke's
 * BU_ALERT_HUB_PUBLIC_KEY. The secret key is printed, so run this where the output isn't logged.
 *
 * @since 3.1.0
 *
 * @return void
 */
function keygen() {
	$keys = sodium_crypto_sign_keypair();

	\WP_CLI::log( 'BU_ALERT_HUB_SECRET_KEY=' . base64_encode( sodium_crypto_sign_secretkey( $keys ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	\WP_CLI::log( 'BU_ALERT_HUB_PUBLIC_KEY=' . base64_encode( sodium_crypto_sign_publickey( $keys ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
}

\WP_CLI::add_command( 'alert keygen', __NAMESPACE__ . '\keygen' );

/**
 * Gets only the incidents that have expired
 *
 * @param array $open_alert_options Array of the current open alert site options.
 * @param array $open_incident_ids  Array of the incident ids that are open in Everbridge.
 * @return array Array of the alerts that have expired in Everbridge
 */
function get_expired_incidents( $open_alert_options, $open_incident_ids ) {
	$expired_incidents = array_filter(
		$open_alert_options,
		function ( $alert ) use ( $open_incident_ids ) {
			// Empty incident_ids should be removed, they could be from Everbridge.
			if ( empty( $alert['meta_value']['incident_id'] ) ) {
				return true;
			}

			// Allow for a manual override; these would not be from Everbridge, so don't expire them automatically.
			if ( 'manual' === $alert['meta_value']['incident_id'] ) {
				return false;
			}

			// Otherwise see if it is in the array of open incidents.
			return ! in_array( $alert['meta_value']['incident_id'], $open_incident_ids, true );
		}
	);

	return $expired_incidents;
}
