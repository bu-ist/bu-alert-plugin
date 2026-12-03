<?php
/**
 * BU Alert hub and spoke
 *
 * Passes the alerts stored on one install, the hub, on to the other clusters, the spokes. The hub signs
 * its alert state and sends it to each spoke, and each spoke makes its own stored alerts match. The
 * hub is authoritative: start and stop alerts there, and point Everbridge there.
 *
 * The settings decide the role. An install with neither key takes no part, and handles alerts as it
 * always has.
 *
 * Settings, as constants:
 * BU_ALERT_HUB_SECRET_KEY The hub's Ed25519 secret key, base64. Setting it makes the install the hub.
 * BU_ALERT_SPOKES         The hub's spokes, comma-separated. Each is a cluster's anchor: the cluster's
 *                         own hostname, rather than a site's domain such as www.bu.edu, so that a
 *                         push reaches that cluster.
 * BU_ALERT_HUB_PUBLIC_KEY The hub's Ed25519 public key, base64. Setting it, without the secret key,
 *                         makes the install a spoke.
 * BU_ALERT_HUB_STATE_URL  Where a spoke reads the hub's state, for reconciliation.
 *
 * @package BU_Alert
 */

namespace BU\Plugins\Alert;

/**
 * A spoke rejects state issued more than this many seconds ago, by its own clock. A signature never
 * expires and the hub's state is public, so without this an old copy could be replayed to a spoke.
 */
const RELAY_MAX_AGE = 300;

/**
 * A spoke rejects state issued more than this many seconds in the future. This also limits how far
 * a hub clock running fast can push a spoke's record of the last state it applied.
 */
const RELAY_MAX_AHEAD = 60;

/**
 * Network option, on a spoke's main network, holding the issued_at of the last state it applied.
 */
const RELAY_APPLIED_OPTION = 'bu-alert-relay-applied';

/**
 * Seconds a spoke waits for the hub's state when reconciling.
 */
const SYNC_TIMEOUT = 10;

/**
 * Seconds the hub spends pushing to its spokes, a retry included. The spokes are called at once, so
 * this is also the most a push adds to the request that changed an alert.
 */
const PUSH_TIMEOUT = 5;

/**
 * Returns this install's role in hub and spoke, from its settings
 *
 * @return string 'hub' or 'spoke', or '' for neither.
 */
function relay_role() {
	if ( defined( 'BU_ALERT_HUB_SECRET_KEY' ) && \BU_ALERT_HUB_SECRET_KEY ) {
		return 'hub';
	}

	if ( defined( 'BU_ALERT_HUB_PUBLIC_KEY' ) && \BU_ALERT_HUB_PUBLIC_KEY ) {
		return 'spoke';
	}

	return '';
}

/**
 * Builds the hub's state document: every stored alert and announcement, by domain
 *
 * Domains, not network IDs, because each install numbers its networks differently. A domain with
 * nothing stored isn't listed.
 *
 * @return array The state: a format version, the time it was read, and the alerts by domain and option.
 */
function build_state() {
	$alerts = array();

	foreach ( get_all_open_alerts() as $alert ) {
		$network = get_network( $alert['site_id'] );
		if ( $network ) {
			$alerts[ $network->domain ][ $alert['meta_key'] ] = $alert['meta_value']; // phpcs:ignore WordPress.DB.SlowDBQuery -- array keys, not a query.
		}
	}

	return array(
		'v'         => 1,
		'issued_at' => microtime( true ),
		'alerts'    => $alerts,
	);
}

/**
 * Signs a state document with the hub's key
 *
 * The signature covers the payload string exactly as sent, so a spoke checks the same bytes the hub
 * signed, with no need to reproduce the JSON.
 *
 * The key is checked first, as a spoke checks its public key. Sodium throws on a key of the wrong
 * length, and a push signs at shutdown, inside the request that changed the alert, such as Everbridge's.
 *
 * @param array $state A state document, from build_state().
 * @return array|\WP_Error The envelope: the state as a JSON string, and its Ed25519 signature in base64.
 *                         Or an error, if BU_ALERT_HUB_SECRET_KEY isn't a secret key.
 */
function sign_state( $state ) {
	$secret_key = base64_decode( (string) \BU_ALERT_HUB_SECRET_KEY, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	if ( false === $secret_key || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $secret_key ) ) {
		return new \WP_Error( 'bu_alert_bad_key', 'BU_ALERT_HUB_SECRET_KEY is not a base64 Ed25519 secret key.' );
	}

	$payload = wp_json_encode( $state );

	return array(
		'payload'   => $payload,
		'signature' => base64_encode( sodium_crypto_sign_detached( $payload, $secret_key ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	);
}

/**
 * Queues a push to the spokes when an alert or announcement changes
 *
 * Hooked, on the hub, to WordPress's actions for adding, updating and deleting a network option. The
 * plugin's own ways of starting, stopping and expiring an alert all go through them. A write that
 * skips WordPress's option functions, such as `wp network meta` or SQL, isn't pushed, and the spokes
 * catch up at their next sync. Adding the same callback again changes nothing, so a request that
 * changes several alerts still pushes once, as it ends.
 *
 * @param string $option The network option that changed.
 * @return void
 */
function queue_push( $option ) {
	if ( in_array( $option, array( SITE_OPT_ALERT, SITE_OPT_ANNOUNCEMENT ), true ) ) {
		add_action( 'shutdown', __NAMESPACE__ . '\push_and_log' );
	}
}

/**
 * Pushes the hub's state to its spokes, and logs each answer
 *
 * Runs at shutdown, after a request that changed an alert, and whoever made that request waits for it.
 * A command such as wp alert expire ends after it. So does Everbridge's web request, because BU runs
 * mod_php, where a response can't be finished early. PUSH_TIMEOUT caps the wait.
 *
 * @return void
 */
function push_and_log() {
	foreach ( push_state() as $line ) {
		error_log( $line ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}

/**
 * Sends the hub's current state to every spoke at once
 *
 * A spoke that may answer on a second try gets one, if at least a second of PUSH_TIMEOUT is left: one
 * that couldn't be reached, or that answered with a 5xx, such as a 502 during a deploy.
 *
 * @return string[] One line per spoke, for the log:
 *                  bu-alert-push spoke=<host> status=applied|superseded|failed ... attempts=1|2.
 *                  attempts=0 if the state couldn't be signed, and nothing was sent.
 */
function push_state() {
	$spokes = defined( 'BU_ALERT_SPOKES' ) ? array_filter( array_map( 'trim', explode( ',', (string) \BU_ALERT_SPOKES ) ) ) : array();
	if ( ! $spokes ) {
		return array();
	}

	$envelope = sign_state( build_state() );
	if ( is_wp_error( $envelope ) ) {
		return array_map(
			function ( $spoke ) use ( $envelope ) {
				return "bu-alert-push spoke={$spoke} status=failed reason=" . $envelope->get_error_code() . ' attempts=0';
			},
			array_values( $spokes )
		);
	}
	$envelope = wp_json_encode( $envelope );

	// WordPress's HTTP library, called directly to reach every spoke at once. WordPress 6.2 renamed it.
	$library  = class_exists( 'WpOrg\Requests\Requests' ) ? 'WpOrg\Requests\Requests' : 'Requests';
	$requests = array();
	foreach ( $spokes as $spoke ) {
		$requests[ $spoke ] = array(
			'url'     => "https://{$spoke}/wp-json/bu-alert/v1/relay",
			'type'    => 'POST',
			'headers' => array( 'Content-Type' => 'application/json' ),
			'data'    => $envelope,
		);
	}

	// A redirect would turn the POST into a GET, so it's reported rather than followed.
	$options = array(
		'follow_redirects' => false,
		'useragent'        => 'bu-alert-hub',
	);

	$deadline  = microtime( true ) + PUSH_TIMEOUT;
	$responses = $library::request_multiple( $requests, array( 'timeout' => PUSH_TIMEOUT ) + $options );

	$retryable = array_filter(
		$responses,
		function ( $response ) {
			return $response instanceof \Exception || $response->status_code >= 500;
		}
	);
	$time_left = $deadline - microtime( true );
	$retried   = $time_left >= 1 ? $retryable : array();
	if ( $retried ) {
		$responses = array_replace( $responses, $library::request_multiple( array_intersect_key( $requests, $retried ), array( 'timeout' => $time_left ) + $options ) );
	}

	$lines = array();
	foreach ( $responses as $spoke => $response ) {
		$lines[] = "bu-alert-push spoke={$spoke} " . push_outcome( $response ) . ' attempts=' . ( isset( $retried[ $spoke ] ) ? 2 : 1 );
	}

	return $lines;
}

/**
 * Describes a spoke's answer to a push, for the log
 *
 * @param mixed $response A response from WordPress's HTTP library, or the exception it gave instead.
 * @return string status=applied, superseded or failed, with the details.
 */
function push_outcome( $response ) {
	if ( $response instanceof \Exception ) {
		return 'status=failed reason=no_response detail="' . $response->getMessage() . '"';
	}

	$body = json_decode( $response->body, true );
	if ( 200 === $response->status_code && 'applied' === ( $body['status'] ?? null ) ) {
		return 'status=applied changes=' . (int) ( $body['changes'] ?? 0 );
	}

	// The spoke already has a newer state.
	if ( 409 === $response->status_code ) {
		return 'status=superseded';
	}

	// A rejection carries the spoke's reason. Anything else, such as a login page, has only its status.
	return "status=failed reason=http_{$response->status_code}" . ( isset( $body['code'] ) ? ' code=' . sanitize_key( $body['code'] ) : '' );
}

/**
 * Checks that an envelope holds the hub's current state
 *
 * The signature proves the hub wrote the payload, including its issued_at. The time checks prove
 * it's the hub's current word: recent by this spoke's clock, and no older than the last state applied.
 *
 * @param mixed $envelope The decoded envelope: an array with 'payload' and 'signature'.
 * @return array|\WP_Error The state document, or why it was rejected.
 */
function verify_envelope( $envelope ) {
	// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	if ( ! is_array( $envelope ) || ! isset( $envelope['payload'], $envelope['signature'] ) || ! is_string( $envelope['payload'] ) || ! is_string( $envelope['signature'] ) ) {
		return new \WP_Error( 'bu_alert_malformed', 'Not a signed state envelope.' );
	}

	$public_key = defined( 'BU_ALERT_HUB_PUBLIC_KEY' ) ? base64_decode( (string) \BU_ALERT_HUB_PUBLIC_KEY, true ) : false;
	if ( false === $public_key || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $public_key ) ) {
		return new \WP_Error( 'bu_alert_bad_key', 'BU_ALERT_HUB_PUBLIC_KEY is not a base64 Ed25519 public key.' );
	}

	$signature = base64_decode( $envelope['signature'], true );
	if ( false === $signature || SODIUM_CRYPTO_SIGN_BYTES !== strlen( $signature ) || ! sodium_crypto_sign_verify_detached( $signature, $envelope['payload'], $public_key ) ) {
		return new \WP_Error( 'bu_alert_bad_signature', "The signature doesn't match the hub's public key." );
	}
	// phpcs:enable

	$state = json_decode( $envelope['payload'], true );
	if ( ! is_array( $state ) || ! isset( $state['v'], $state['issued_at'], $state['alerts'] ) || 1 !== $state['v'] || ! is_numeric( $state['issued_at'] ) || ! is_array( $state['alerts'] ) ) {
		return new \WP_Error( 'bu_alert_malformed', 'The signed payload is not a version 1 state document.' );
	}

	$age = microtime( true ) - $state['issued_at'];
	if ( $age > RELAY_MAX_AGE ) {
		return new \WP_Error( 'bu_alert_stale', sprintf( 'The state was issued %d seconds ago; the limit is %d.', $age, RELAY_MAX_AGE ) );
	}
	if ( $age < -RELAY_MAX_AHEAD ) {
		return new \WP_Error( 'bu_alert_future', sprintf( 'The state was issued %d seconds in the future; the limit is %d.', -$age, RELAY_MAX_AHEAD ) );
	}

	$last = get_network_option( get_main_network_id(), RELAY_APPLIED_OPTION );
	if ( isset( $last['issued_at'] ) && $state['issued_at'] < $last['issued_at'] ) {
		return new \WP_Error( 'bu_alert_out_of_order', 'A newer state has already been applied.' );
	}

	return $state;
}

/**
 * Makes this spoke's stored alerts match the hub's state
 *
 * The hub is authoritative. Each alert this spoke stores is set to the hub's value for its domain,
 * or deleted if the hub has none, including an alert started by hand on this spoke.
 *
 * @param array $state A state document, from verify_envelope().
 * @return int How many alerts were set or deleted.
 */
function apply_state( $state ) {
	$alert_options = array( SITE_OPT_ALERT, SITE_OPT_ANNOUNCEMENT );

	// What the hub wants, by this spoke's network ID and option. A domain may match no network, or several.
	$wanted   = array();
	$networks = $state['alerts'] ? get_networks( array( 'domain__in' => array_keys( $state['alerts'] ) ) ) : array();
	foreach ( $networks as $network ) {
		// Only alert options, whatever the document holds.
		$wanted[ $network->id ] = array_intersect_key( (array) $state['alerts'][ $network->domain ], array_flip( $alert_options ) );
	}

	// Delete every stored alert the hub doesn't have.
	$unwanted = array_filter(
		get_all_open_alerts(),
		function ( $alert ) use ( $wanted ) {
			return ! isset( $wanted[ $alert['site_id'] ][ $alert['meta_key'] ] ); // phpcs:ignore WordPress.DB.SlowDBQuery -- array keys, not a query.
		}
	);
	foreach ( $unwanted as $alert ) {
		delete_network_option( $alert['site_id'], $alert['meta_key'] ); // phpcs:ignore WordPress.DB.SlowDBQuery -- array keys, not a query.
	}
	$changes = count( $unwanted );

	// Store the hub's value, verbatim, wherever it differs.
	foreach ( $wanted as $network_id => $options ) {
		foreach ( $options as $option => $value ) {
			if ( get_network_option( $network_id, $option ) !== $value ) {
				update_network_option( $network_id, $option, $value );
				$changes++;
			}
		}
	}

	// Kept in an array, which keeps issued_at's full precision when it's stored.
	update_network_option( get_main_network_id(), RELAY_APPLIED_OPTION, array( 'issued_at' => $state['issued_at'] ) );

	// Flushes the object cache, as starting or stopping an alert does, so pages read the new alerts.
	if ( $changes ) {
		wp_cache_flush();
	}

	return $changes;
}

// On the hub, a change to any network option is checked, and a change to an alert queues a push.
if ( 'hub' === relay_role() ) {
	add_action( 'add_site_option', __NAMESPACE__ . '\queue_push' );
	add_action( 'update_site_option', __NAMESPACE__ . '\queue_push' );
	add_action( 'delete_site_option', __NAMESPACE__ . '\queue_push' );
}
