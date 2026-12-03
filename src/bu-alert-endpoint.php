<?php
/**
 * BU Alert Endpoints
 *
 * Defines endpoints to start and stop alerts.
 *
 * @package BU_Alert
 */

namespace BU\Plugins\Alert;

/**
 * Initiates a an alert
 *
 * @param \WP_REST_Request $request Parameters from the rest request.
 * @return string Status message.
 */
function start_alert( $request ) {
	global $current_site;

	// Get the site id for the current site.
	$site_ids[] = get_id_for_domain( $current_site->domain );

	// Get site ids for an additional sites from the request parameters.
	$additional_domains  = explode( ',', $request->get_param( 'additionalDomains' ) );
	$additional_site_ids = array_map(
		function( $domain ) {
			return get_id_for_domain( $domain );
		},
		$additional_domains
	);

	// Add the additional site ids, if any.
	$site_ids = array_merge( $site_ids, $additional_site_ids );

	// Filter out any null values.
	$site_ids = array_filter( $site_ids );

	// Type can be set to 'announcement', but default to 'emergency'.
	$type = ( 'announcement' === $request->get_param( 'type' ) ) ? 'announcement' : 'emergency';

	// Look up the alert in the Everbridge API to try to match it to an incident ID.
	$open_incidents = get_eb_open_incidents();

	$matching_incidents = array_filter(
		$open_incidents,
		function( $incident ) use ( $request ) {
			// Check for matching title and body of the open incident.
			return $incident['title'] === $request->get_param( 'title' ) && $incident['body'] === $request->get_param( 'body' );
		}
	);

	$incident_id = ( $matching_incidents ) ? $matching_incidents[0]['id'] : 0;

	$result = \BU_AlertsPlugin::startAlert(
		$request->get_param( 'body' ),
		$site_ids,
		$type,
		$incident_id
	);

	// Rebuild the homepage.
	if ( function_exists( '\BU\Themes\R_Editorial\BU_Homepage\bu_homepage_trigger_action' ) ) {
		\BU\Themes\R_Editorial\BU_Homepage\bu_homepage_trigger_action();
	}

	return $result;
}

/**
 * Stop an active alert
 *
 * @param WP_REST_Request $request Parameters from the rest request.
 * @return string Status message.
 */
function stop_alert( $request ) {
	global $current_site;
	$site_ids = array( get_id_for_domain( $current_site->domain ) );

	$result = \BU_AlertsPlugin::stopAlert( $site_ids );

	// Rebuild the homepage.
	if ( function_exists( '\BU\Themes\R_Editorial\BU_Homepage\bu_homepage_trigger_action' ) ) {
		\BU\Themes\R_Editorial\BU_Homepage\bu_homepage_trigger_action();
	}

	return $result;
}

/**
 * Serves the hub's signed alert state, for spokes to reconcile against
 *
 * @return \WP_REST_Response|\WP_Error The signed state envelope, never to be cached. Or, if the hub's
 *                                     key is bad, the error, which the REST API sends as a 500.
 */
function get_state() {
	$envelope = sign_state( build_state() );
	if ( is_wp_error( $envelope ) ) {
		return $envelope;
	}

	$response = new \WP_REST_Response( $envelope );
	$response->header( 'Cache-Control', 'no-store' );

	return $response;
}

/**
 * Applies the state the hub pushed, on a spoke
 *
 * @param \WP_REST_Request $request The hub's signed state envelope, as JSON.
 * @return array|\WP_Error What was applied, or why the state was rejected.
 */
function relay_state( $request ) {
	$state = verify_envelope( $request->get_json_params() );

	if ( is_wp_error( $state ) ) {
		// Older than the last state applied: this spoke is already current, as wp alert sync also reports.
		$superseded = 'bu_alert_out_of_order' === $state->get_error_code();
		error_log( 'bu-alert-relay status=' . ( $superseded ? 'superseded' : 'rejected' ) . ' reason=' . $state->get_error_code() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		$state->add_data( array( 'status' => $superseded ? 409 : 403 ) );
		return $state;
	}

	$changes = apply_state( $state );
	error_log( "bu-alert-relay status=applied changes={$changes}" ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log

	return array(
		'status'  => 'applied',
		'changes' => $changes,
	);
}

/**
 * Add the hub-and-spoke endpoints.
 */
add_action(
	'rest_api_init',
	function() {
		// The hub publishes its state. Nothing in it is secret: the message is the banner on the hub's sites,
		// and the rest is when the alert started and its Everbridge incident ID.
		if ( 'hub' === relay_role() ) {
			register_rest_route(
				'bu-alert/v1',
				'/state',
				array(
					'methods'             => 'GET',
					'callback'            => __NAMESPACE__ . '\get_state',
					'permission_callback' => '__return_true',
				)
			);
		}

		// A spoke takes the hub's pushes. Anyone can call it: the hub's signature is the check, in relay_state().
		if ( 'spoke' === relay_role() ) {
			register_rest_route(
				'bu-alert/v1',
				'/relay',
				array(
					'methods'             => 'POST',
					'callback'            => __NAMESPACE__ . '\relay_state',
					'permission_callback' => '__return_true',
				)
			);
		}
	}
);

/**
 * Add REST endpoints.
 */
add_action(
	'rest_api_init',
	function() {
		// Everbridge's endpoints exist only where its token is set. A spoke has no token: it takes its alerts from the hub.
		if ( ! defined( 'BU_ALERT_API_TOKEN' ) || ! \BU_ALERT_API_TOKEN ) {
			return;
		}

		// Endpoint to initiate an alert.
		register_rest_route(
			'bu-alert/v1',
			'/start/',
			array(
				'methods'             => 'POST',
				'callback'            => __NAMESPACE__ . '\start_alert',
				'permission_callback' => function ( $request ) {
					return \BU_ALERT_API_TOKEN === $request->get_param( 'token' );
				},
			)
		);

		// Endpoint to end an alert.
		register_rest_route(
			'bu-alert/v1',
			'/stop/',
			array(
				'methods'             => 'POST,GET',
				'callback'            => __NAMESPACE__ . '\stop_alert',
				'permission_callback' => function ( $request ) {
					return \BU_ALERT_API_TOKEN === $request->get_param( 'token' );
				},
			)
		);
	}
);
