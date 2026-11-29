<?php
/**
 * Load sentinel: reports Fundy forms that fail to load.
 *
 * @package dekode-fundraising
 */

declare( strict_types = 1 );

namespace Dekode\Fundraising\Sentinel;

use function Dekode\Fundraising\Assets\should_load_form_assets_in_head;
use function Dekode\Fundraising\Settings\get_disable_load_monitoring;
use function Dekode\Fundraising\Settings\get_forms_script_env;

if ( ! \defined( 'ABSPATH' ) ) {
	die();
}

const CONFIG_TOKEN           = '__FUNDY_SENTINEL_CONFIG__';
const SCRIPT_MARKER          = 'fundy_sentinel:';
const INLINE_ID              = 'fundy-form-script-js-before';
const MAX_BODY_BYTES         = 4096;
const RELAY_LIMIT_PER_MINUTE = 30;
const REASONS                = [
	'script-csp',
	'script-error',
	'script-slow',
	'script-rewritten',
	'script-missing',
	'script-not-executed',
	'schema-failed',
	'stuck-loading',
];
const STATES                 = [ 'loading', 'ready', 'submitting', 'failed', 'missing' ];
const READY_STATES           = [ 'loading', 'interactive', 'complete' ];

/**
 * Hooks.
 */
\add_action( 'wp_enqueue_scripts', __NAMESPACE__ . '\\add_sentinel', 11 );
\add_filter( 'wp_inline_script_attributes', __NAMESPACE__ . '\\add_optimizer_exclusions', 10, 2 );

/**
 * Whether load-failure reporting is on.
 */
function is_enabled(): bool {
	if ( '' === get_surge_url() || get_disable_load_monitoring() ) {
		return false;
	}

	return (bool) \apply_filters( 'fundy/enable/sentinel', true );
}

/**
 * The surge base URL, without a trailing slash.
 */
function get_surge_url(): string {
	return \untrailingslashit( (string) \FUNDY_SURGE_URL );
}

/**
 * The sentinel's runtime configuration.
 *
 * @return array<string, mixed>
 */
function get_config(): array {
	$script = \wp_scripts()->registered['fundy-form-script'] ?? null;

	$config = [
		'surge'           => get_surge_url() . '/api/v1/load-failures',
		'relay'           => \rest_url( 'fundy/v1/sentinel' ),
		'src'             => $script ? (string) $script->src : '',
		'release'         => 'dekode-fundraising@' . \FUNDY_VERSION,
		'formsEnv'        => get_forms_script_env(),
		'headLoad'        => should_load_form_assets_in_head(),
		'timeout'         => 10000,
		'cap'             => 30000,
		'directTimeout'   => 5000,
		'sampleRate'      => 1,
		'allowAutomation' => false,
	];

	return (array) \apply_filters( 'fundy/sentinel/config', $config );
}

/**
 * The built sentinel with its configuration filled in, or '' when the build
 * is missing or unusable.
 *
 * @param array<string, mixed> $config Sentinel configuration.
 */
function get_script( array $config ): string {
	static $source = null;

	if ( null === $source ) {
		$path   = \FUNDY_PLUGIN_DIR . 'build/sentinel/index.js';
		$source = \is_readable( $path ) ? (string) \file_get_contents( $path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local build file.

		if ( 1 !== \substr_count( $source, CONFIG_TOKEN ) ) {
			$source = '';
		}
	}

	if ( '' === $source || empty( $config['src'] ) ) {
		return '';
	}

	$json = \wp_json_encode( $config, \JSON_HEX_TAG | \JSON_HEX_AMP | \JSON_UNESCAPED_SLASHES );

	if ( false === $json ) {
		return '';
	}

	return \trim( \str_replace( CONFIG_TOKEN, $json, $source ) );
}

/**
 * Attach the sentinel in front of the forms bundle.
 *
 * It hangs off the registered handle, so it is printed only when something
 * enqueues the bundle, and always directly before the bundle's tag - where
 * its error listener has to be. A `before` script also keeps the bundle's
 * `defer` strategy, which an `after` script would drop.
 */
function add_sentinel(): void {
	if ( \is_admin() || ! is_enabled() || ! \wp_script_is( 'fundy-form-script', 'registered' ) ) {
		return;
	}

	foreach ( (array) \wp_scripts()->get_data( 'fundy-form-script', 'before' ) as $chunk ) {
		if ( \is_string( $chunk ) && \str_contains( $chunk, SCRIPT_MARKER ) ) {
			return;
		}
	}

	$script = get_script( get_config() );

	if ( '' !== $script ) {
		\wp_add_inline_script( 'fundy-form-script', $script, 'before' );
	}
}

/**
 * Keep page optimizers from deferring, delaying or combining the sentinel:
 * it must run before the bundle to observe what happens to it.
 *
 * @param array<string, string|bool> $attributes Script tag attributes.
 * @param string                     $javascript Inline script contents.
 * @return array<string, string|bool>
 */
function add_optimizer_exclusions( array $attributes, string $javascript ): array {
	if ( INLINE_ID !== ( $attributes['id'] ?? '' ) || ! \str_contains( $javascript, SCRIPT_MARKER ) ) {
		return $attributes;
	}

	return \array_merge(
		$attributes,
		[
			'nowprocket'       => true,
			'data-cfasync'     => 'false',
			'data-no-optimize' => '1',
			'data-no-defer'    => '1',
			'data-no-minify'   => '1',
		]
	);
}

/**
 * Validate a sentinel report and return it normalized, or null if invalid.
 *
 * Only the fields the sentinel sends are accepted, so the public relay can't
 * be used to forward anything else.
 *
 * @param mixed $report Decoded report.
 * @return array<string, mixed>|null
 */
function validate_report( mixed $report ): ?array {
	$required = [ 'v', 'reason', 'level', 'site', 'path', 'form_ids', 'states', 'src', 'csp_directive', 'elapsed_ms', 'ready_state', 'head_load', 'forms_env', 'release' ];
	$optional = [ 'net', 'direct' ];

	if ( ! \is_array( $report ) || \array_diff( \array_keys( $report ), $required, $optional ) || \array_diff( $required, \array_keys( $report ) ) ) {
		return null;
	}

	$valid = 1 === $report['v']
		&& \in_array( $report['reason'], REASONS, true )
		&& \in_array( $report['level'], [ 'error', 'warning' ], true )
		&& is_short_string( $report['site'], 512 ) && is_own_site( $report['site'] )
		&& is_short_string( $report['path'], 512 ) && \str_starts_with( $report['path'], '/' )
		&& is_list_of( $report['form_ids'], static fn ( $id ): bool => \is_int( $id ) && $id >= 0 )
		&& is_list_of( $report['states'], static fn ( $state ): bool => \in_array( $state, STATES, true ) )
		&& is_short_string( $report['src'], 512 )
		&& ( null === $report['csp_directive'] || is_short_string( $report['csp_directive'], 64 ) )
		&& \is_int( $report['elapsed_ms'] ) && $report['elapsed_ms'] >= 0
		&& \in_array( $report['ready_state'], READY_STATES, true )
		&& \is_bool( $report['head_load'] )
		&& is_short_string( $report['forms_env'], 16 )
		&& is_short_string( $report['release'], 64 );

	if ( ! $valid ) {
		return null;
	}

	if ( isset( $report['net'] ) && ! ( \is_array( $report['net'] ) && [ 'effective_type' ] === \array_keys( $report['net'] ) && is_short_string( $report['net']['effective_type'], 16 ) ) ) {
		return null;
	}

	if ( isset( $report['direct'] ) ) {
		$direct = $report['direct'];

		if ( ! \is_array( $direct ) || [ 'error', 'ms' ] !== \array_keys( $direct ) || ! is_short_string( $direct['error'], 32 ) || ! \is_int( $direct['ms'] ) || $direct['ms'] < 0 ) {
			return null;
		}
	}

	$report['path'] = (string) \strtok( $report['path'], '?#' );

	return $report;
}

/**
 * Whether a value is a string of at most $max characters.
 *
 * @param mixed $value Value to check.
 * @param int   $max   Maximum length in bytes.
 */
function is_short_string( mixed $value, int $max ): bool {
	return \is_string( $value ) && \strlen( $value ) <= $max;
}

/**
 * Whether a value is a list of at most 20 items that all pass $check.
 *
 * @param mixed    $value Value to check.
 * @param callable $check Predicate for each item.
 */
function is_list_of( mixed $value, callable $check ): bool {
	if ( ! \is_array( $value ) || ! \array_is_list( $value ) || \count( $value ) > 20 ) {
		return false;
	}

	foreach ( $value as $item ) {
		if ( ! $check( $item ) ) {
			return false;
		}
	}

	return true;
}

/**
 * Whether an origin belongs to this site. The scheme and a leading `www.`
 * are ignored: a visitor may reach the site on either.
 *
 * @param string $origin Origin reported by the sentinel.
 */
function is_own_site( string $origin ): bool {
	$normalize = static fn ( string $host ): string => \preg_replace( '/^www\./', '', \strtolower( $host ) );
	$host      = (string) \wp_parse_url( $origin, \PHP_URL_HOST );
	$home      = (string) \wp_parse_url( \home_url(), \PHP_URL_HOST );

	return '' !== $host && $normalize( $host ) === $normalize( $home );
}

/**
 * The visitor's public IP address, or '' when none can be found.
 *
 * Proxy headers can be spoofed; that only skews diagnostics, and surge tags
 * relayed addresses as claims.
 */
function get_visitor_ip(): string {
	$ip = '';

	foreach ( [ 'REMOTE_ADDR', 'HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR' ] as $key ) {
		$value = isset( $_SERVER[ $key ] ) ? \sanitize_text_field( \wp_unslash( $_SERVER[ $key ] ) ) : '';

		foreach ( \explode( ',', $value ) as $candidate ) {
			$candidate = \trim( $candidate );

			if ( false !== \filter_var( $candidate, \FILTER_VALIDATE_IP, \FILTER_FLAG_NO_PRIV_RANGE | \FILTER_FLAG_NO_RES_RANGE ) ) {
				$ip = $candidate;
				break 2;
			}
		}
	}

	return (string) \apply_filters( 'fundy/sentinel/visitor_ip', $ip );
}

/**
 * Count a relay request against the per-minute budget and report whether the
 * budget is spent.
 */
function relay_rate_limited(): bool {
	$key   = 'fundy_sentinel_relay_' . (int) ( \time() / \MINUTE_IN_SECONDS );
	$count = (int) \get_transient( $key );

	if ( $count >= RELAY_LIMIT_PER_MINUTE ) {
		return true;
	}

	\set_transient( $key, $count + 1, 2 * \MINUTE_IN_SECONDS );

	return false;
}

/**
 * Forward a report to surge on behalf of a visitor who can't reach it.
 *
 * Blocking with a short timeout: WordPress' non-blocking mode still waits in
 * curl_exec, so it would save nothing and hide whether surge accepted it.
 * The visitor's keepalive request ignores this route's answer.
 *
 * @param array<string, mixed> $report Validated report.
 * @param string               $ip     Visitor IP address, possibly ''.
 */
function forward_report( array $report, string $ip ): bool {
	$response = \wp_remote_post(
		get_surge_url() . '/api/v1/load-failures/relay',
		[
			'timeout' => 2,
			'headers' => [ 'Content-Type' => 'application/json' ],
			'body'    => (string) \wp_json_encode(
				[
					'report'     => $report,
					'visitor_ip' => $ip,
					'plugin'     => \FUNDY_VERSION,
				]
			),
		]
	);

	$code = (int) \wp_remote_retrieve_response_code( $response );

	return $code >= 200 && $code < 300;
}

/**
 * REST callback for the relay route.
 *
 * @param \WP_REST_Request $request Request.
 */
function handle_relay( \WP_REST_Request $request ): \WP_REST_Response {
	if ( \strlen( $request->get_body() ) > MAX_BODY_BYTES ) {
		return new \WP_REST_Response( [ 'ok' => false ], 413 );
	}

	if ( relay_rate_limited() ) {
		return new \WP_REST_Response( [ 'ok' => false ], 429 );
	}

	$report = validate_report( $request->get_json_params() );

	if ( null === $report ) {
		return new \WP_REST_Response( [ 'ok' => false ], 400 );
	}

	$forwarded = forward_report( $report, get_visitor_ip() );

	return new \WP_REST_Response( [ 'ok' => $forwarded ], $forwarded ? 202 : 502 );
}
