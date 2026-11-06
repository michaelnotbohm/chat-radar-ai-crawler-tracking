<?php
/**
 * Plugin Name: CRAI e2e TLS fixture
 * Description: Test-site only. Accepts the self-signed certificate of the local mock on localhost:8900. tests/e2e.mjs copies this into mu-plugins for the run and removes it afterwards. Never shipped.
 *
 * @package ChatRadarAICrawlerTracking
 */

add_filter(
	'http_request_args',
	function ( $args, $url ) {
		if ( 0 === strpos( $url, 'https://localhost:8900/' ) ) {
			$args['sslverify'] = false;
		}
		return $args;
	},
	10,
	2
);
