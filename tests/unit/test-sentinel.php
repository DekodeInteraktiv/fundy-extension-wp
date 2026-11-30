<?php

use function Dekode\Fundraising\Sentinel\add_sentinel;
use function Dekode\Fundraising\Sentinel\get_config;
use function Dekode\Fundraising\Sentinel\get_visitor_ip;

/**
 * Tests for the load sentinel and its relay route.
 */
class TestSentinel extends WP_UnitTestCase {
	const MARKER = 'fundy_sentinel:';

	/**
	 * @var WP_REST_Server
	 */
	private $server;

	/**
	 * @var array<int, array{url: string, args: array}>
	 */
	private $requests = [];

	/**
	 * @var array
	 */
	private $server_vars = [];

	/**
	 * @var callable[]
	 */
	private $http_filters = [];

	public function set_up() {
		parent::set_up();

		$GLOBALS['wp_scripts'] = new WP_Scripts();
		$GLOBALS['wp_styles']  = new WP_Styles();

		$this->server_vars = $_SERVER;
		$this->requests    = [];
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		$_SERVER        = $this->server_vars;

		\delete_option( 'fundy_options' );
		\remove_all_filters( 'fundy/sentinel/config' );
		\remove_all_filters( 'fundy/enable/sentinel' );
		\remove_all_filters( 'fundy/sentinel/visitor_ip' );

		foreach ( $this->http_filters as $filter ) {
			\remove_filter( 'pre_http_request', $filter );
		}
		$GLOBALS['current_screen'] = null;

		parent::tear_down();
	}

	private function require_build(): void {
		if ( ! \is_readable( \FUNDY_PLUGIN_DIR . 'build/sentinel/index.js' ) ) {
			$this->markTestSkipped( 'Run `npm run build` first: the sentinel is inlined from build/.' );
		}
	}

	private function print_queued_scripts(): string {
		return \get_echo( [ \wp_scripts(), 'do_items' ] );
	}

	private function visit( string $content ): void {
		$post_id = self::factory()->post->create( [ 'post_content' => $content ] );
		$this->go_to( \get_permalink( $post_id ) );
	}

	private function tag( string $html, string $id ): string {
		$this->assertSame( 1, \preg_match( '/<script[^>]*\bid="' . \preg_quote( $id, '/' ) . '"[^>]*>/', $html, $match ), "No <script id=\"{$id}\">" );

		return $match[0];
	}

	private function before_chunks(): array {
		return (array) \wp_scripts()->get_data( 'fundy-form-script', 'before' );
	}

	public function test_sentinel_is_printed_directly_before_the_bundle_on_a_form_page() {
		$this->require_build();
		$this->visit( '[fundy_form id="1"]' );

		\do_action( 'wp_enqueue_scripts' );
		$html = $this->print_queued_scripts();

		$marker = \strpos( $html, self::MARKER );
		$bundle = \strpos( $html, 'id="fundy-form-script-js"' );

		$this->assertNotFalse( $marker );
		$this->assertNotFalse( $bundle );
		$this->assertLessThan( $bundle, $marker );
		$this->assertStringNotContainsString( '__FUNDY_SENTINEL_CONFIG__', $html );
	}

	public function test_bundle_keeps_defer_and_fetchpriority() {
		$this->require_build();
		$this->visit( '[fundy_form id="1"]' );

		\do_action( 'wp_enqueue_scripts' );
		$html = $this->print_queued_scripts();

		$tag = $this->tag( $html, 'fundy-form-script-js' );

		$this->assertMatchesRegularExpression( '/\sdefer[\s>]/', $tag );
		$this->assertStringContainsString( 'fetchpriority="high"', $tag );
		$this->assertStringContainsString( 'src="https://assets.fundy.cloud/fundy-forms.latest.js"', $tag );
	}

	public function test_nothing_is_printed_on_a_page_without_a_form() {
		$this->require_build();
		$this->visit( 'No form here.' );

		\do_action( 'wp_enqueue_scripts' );

		$this->assertStringNotContainsString( self::MARKER, $this->print_queued_scripts() );
	}

	public function test_sentinel_follows_a_late_shortcode_enqueue() {
		$this->require_build();
		$this->visit( 'No form here.' );

		\do_action( 'wp_enqueue_scripts' );
		\do_shortcode( '[fundy_form id="1"]' );
		$html = $this->print_queued_scripts();

		$this->assertLessThan(
			\strpos( $html, 'id="fundy-form-script-js"' ),
			\strpos( $html, self::MARKER )
		);
	}

	public function test_sentinel_is_added_once() {
		$this->require_build();
		\do_action( 'wp_enqueue_scripts' );
		add_sentinel();

		$this->assertSame( 1, \substr_count( \implode( '', $this->before_chunks() ), self::MARKER ) );
	}

	public function test_sentinel_is_not_added_in_admin() {
		$this->require_build();
		\set_current_screen( 'dashboard' );

		\do_action( 'wp_enqueue_scripts' );
		add_sentinel();

		$this->assertStringNotContainsString( self::MARKER, \implode( '', $this->before_chunks() ) );
	}

	public function test_sentinel_respects_the_setting() {
		$this->require_build();
		\update_option( 'fundy_options', [ 'disable_load_monitoring' => 'yes' ] );

		\do_action( 'wp_enqueue_scripts' );

		$this->assertStringNotContainsString( self::MARKER, \implode( '', $this->before_chunks() ) );
	}

	public function test_sentinel_respects_the_filter() {
		$this->require_build();
		\add_filter( 'fundy/enable/sentinel', '__return_false' );

		\do_action( 'wp_enqueue_scripts' );

		$this->assertStringNotContainsString( self::MARKER, \implode( '', $this->before_chunks() ) );
	}

	public function test_only_the_sentinel_tag_gets_optimizer_exclusions() {
		$this->require_build();
		$this->visit( '[fundy_form id="1"]' );

		\do_action( 'wp_enqueue_scripts' );
		$html = $this->print_queued_scripts();

		$sentinel = $this->tag( $html, 'fundy-form-script-js-before' );
		$config   = $this->tag( $html, 'fundy-config-js-after' );

		$this->assertMatchesRegularExpression( '/\snowprocket[\s>]/', $sentinel );
		$this->assertStringContainsString( 'data-cfasync="false"', $sentinel );
		$this->assertStringContainsString( 'data-no-optimize="1"', $sentinel );
		$this->assertStringNotContainsString( 'nowprocket', $config );
	}

	public function test_config_points_at_surge_and_the_relay() {
		\do_action( 'wp_enqueue_scripts' );
		$config = get_config();

		$this->assertSame( \untrailingslashit( \FUNDY_SURGE_URL ) . '/api/v1/load-failures', $config['surge'] );
		$this->assertStringContainsString( 'fundy/v1/sentinel', $config['relay'] );
		$this->assertSame( 'https://assets.fundy.cloud/fundy-forms.latest.js', $config['src'] );
		$this->assertSame( 'dekode-fundraising@' . \FUNDY_VERSION, $config['release'] );
	}

	public function test_config_filter_reaches_the_inline_script() {
		$this->require_build();
		\add_filter(
			'fundy/sentinel/config',
			static function ( array $config ): array {
				$config['timeout'] = 1234;
				return $config;
			}
		);

		\do_action( 'wp_enqueue_scripts' );

		$this->assertStringContainsString( '"timeout":1234', \implode( '', $this->before_chunks() ) );
	}

	public function test_build_contains_the_config_token_once() {
		$this->require_build();
		$source = (string) \file_get_contents( \FUNDY_PLUGIN_DIR . 'build/sentinel/index.js' );

		$this->assertSame( 1, \substr_count( $source, '__FUNDY_SENTINEL_CONFIG__' ) );
	}

	public function test_build_stays_within_the_size_budget() {
		$this->require_build();
		$source = (string) \file_get_contents( \FUNDY_PLUGIN_DIR . 'build/sentinel/index.js' );

		$this->assertLessThanOrEqual( 3328, \strlen( $source ) );
		$this->assertLessThanOrEqual( 1600, \strlen( (string) \gzencode( $source, 9 ) ) );
	}

	private function rest_server(): WP_REST_Server {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		$this->server   = $wp_rest_server;
		\do_action( 'rest_api_init' );

		return $this->server;
	}

	private function home_origin( bool $www = false ): string {
		$parts = \wp_parse_url( \home_url() );
		$host  = ( $www ? 'www.' : '' ) . $parts['host'];

		return $parts['scheme'] . '://' . $host . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
	}

	private function report( array $overrides = [] ): array {
		return \array_merge(
			[
				'v'             => 1,
				'reason'        => 'script-error',
				'level'         => 'error',
				'site'          => $this->home_origin(),
				'path'          => '/donate/',
				'form_ids'      => [ 123 ],
				'states'        => [ 'missing' ],
				'src'           => 'https://assets.fundy.cloud/fundy-forms.latest.js',
				'csp_directive' => null,
				'elapsed_ms'    => 10412,
				'ready_state'   => 'complete',
				'head_load'     => true,
				'forms_env'     => 'prod',
				'release'       => 'dekode-fundraising@' . \FUNDY_VERSION,
				'direct'        => [
					'error' => 'network',
					'ms'    => 41,
				],
			],
			$overrides
		);
	}

	private function relay( $body, int $surge_status = 200 ): WP_REST_Response {
		$filter = function ( $preempt, $args, $url ) use ( $surge_status ) {
				$this->requests[] = [
					'url'  => $url,
					'args' => $args,
				];

				return [
					'headers'  => [],
					'body'     => '{"ok":true}',
					'response' => [
						'code'    => $surge_status,
						'message' => '',
					],
					'cookies'  => [],
				];
		};

		$this->http_filters[] = $filter;
		\add_filter( 'pre_http_request', $filter, 10, 3 );

		$request = new WP_REST_Request( 'POST', '/fundy/v1/sentinel' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( \is_string( $body ) ? $body : (string) \wp_json_encode( $body ) );

		return $this->rest_server()->dispatch( $request );
	}

	private function forwarded_body(): array {
		$this->assertCount( 1, $this->requests );

		return \json_decode( $this->requests[0]['args']['body'], true );
	}

	public function test_relay_route_is_registered() {
		$routes = $this->rest_server()->get_routes();

		$this->assertArrayHasKey( '/fundy/v1/sentinel', $routes );
	}

	public function test_relay_route_is_absent_when_disabled() {
		\update_option( 'fundy_options', [ 'disable_load_monitoring' => 'yes' ] );

		$this->assertArrayNotHasKey( '/fundy/v1/sentinel', $this->rest_server()->get_routes() );
	}

	public function test_relay_forwards_a_valid_report_to_surge() {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.7';

		$response = $this->relay( $this->report() );

		$this->assertSame( 202, $response->get_status() );
		$this->assertSame( \untrailingslashit( \FUNDY_SURGE_URL ) . '/api/v1/load-failures/relay', $this->requests[0]['url'] );

		$body = $this->forwarded_body();
		$this->assertSame( '203.0.113.7', $body['visitor_ip'] );
		$this->assertSame( \FUNDY_VERSION, $body['plugin'] );
		$this->assertSame( 'script-error', $body['report']['reason'] );
		$this->assertSame( [ 'error' => 'network', 'ms' => 41 ], $body['report']['direct'] );
	}

	public function test_relay_reports_a_surge_failure() {
		$this->assertSame( 502, $this->relay( $this->report(), 503 )->get_status() );
	}

	public function test_relay_strips_a_query_string_from_the_path() {
		$this->relay( $this->report( [ 'path' => '/donate/?email=someone@example.org#x' ] ) );

		$this->assertSame( '/donate/', $this->forwarded_body()['report']['path'] );
	}

	/**
	 * @dataProvider invalid_reports
	 */
	public function test_relay_rejects_invalid_reports( array $overrides, array $remove = [] ) {
		$report = $this->report( $overrides );

		foreach ( $remove as $key ) {
			unset( $report[ $key ] );
		}

		$this->assertSame( 400, $this->relay( $report )->get_status() );
		$this->assertCount( 0, $this->requests );
	}

	public function invalid_reports(): array {
		return [
			'unknown key'      => [ [ 'cookie' => 'x' ] ],
			'missing key'      => [ [], [ 'reason' ] ],
			'unknown reason'   => [ [ 'reason' => 'anything' ] ],
			'foreign site'     => [ [ 'site' => 'https://attacker.example' ] ],
			'relative path'    => [ [ 'path' => 'donate' ] ],
			'unknown state'    => [ [ 'states' => [ 'exploded' ] ] ],
			'too many forms'   => [ [ 'form_ids' => \range( 1, 21 ) ] ],
			'wrong version'    => [ [ 'v' => 2 ] ],
			'net extra key'    => [ [ 'net' => [ 'effective_type' => '4g', 'ip' => '1.2.3.4' ] ] ],
			'direct bad shape' => [ [ 'direct' => [ 'error' => 'network' ] ] ],
		];
	}

	public function test_relay_accepts_the_www_variant_of_the_site() {
		$this->assertSame( 202, $this->relay( $this->report( [ 'site' => $this->home_origin( true ) ] ) )->get_status() );
	}

	public function test_relay_rejects_an_oversized_body() {
		$report         = $this->report();
		$report['path'] = '/' . \str_repeat( 'a', 5000 );

		$this->assertSame( 413, $this->relay( $report )->get_status() );
	}

	public function test_relay_is_rate_limited() {
		for ( $i = 0; $i < 30; $i++ ) {
			$this->assertSame( 202, $this->relay( $this->report() )->get_status() );
		}

		$this->assertSame( 429, $this->relay( $this->report() )->get_status() );
	}

	public function test_visitor_ip_prefers_a_public_remote_addr() {
		$_SERVER['REMOTE_ADDR']          = '198.51.100.4';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';

		$this->assertSame( '198.51.100.4', get_visitor_ip() );
	}

	public function test_visitor_ip_falls_back_to_proxy_headers_behind_a_private_proxy() {
		$_SERVER['REMOTE_ADDR']          = '10.0.0.2';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '192.168.1.5, 203.0.113.9';

		$this->assertSame( '203.0.113.9', get_visitor_ip() );
	}

	public function test_visitor_ip_is_empty_without_a_public_address() {
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
		unset( $_SERVER['HTTP_CF_CONNECTING_IP'], $_SERVER['HTTP_X_REAL_IP'], $_SERVER['HTTP_X_FORWARDED_FOR'] );

		$this->assertSame( '', get_visitor_ip() );
	}

	public function test_visitor_ip_filter_overrides() {
		\add_filter( 'fundy/sentinel/visitor_ip', static fn (): string => '192.0.2.1' );

		$this->assertSame( '192.0.2.1', get_visitor_ip() );
	}
}
