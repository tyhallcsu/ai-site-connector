<?php
/**
 * SSRF guard for outbound URL fetches.
 *
 * Called by every plugin code path that fetches a URL whose value can be
 * influenced by an authenticated user — currently the media sideload REST
 * route (`POST /media/sideload`) and the audit-log webhook delivery. Without
 * this guard, those paths would let an authenticated caller probe internal
 * services or hit the cloud metadata endpoint (169.254.169.254 on AWS/GCP).
 *
 * The guard rejects URLs whose host resolves to a private, loopback, or
 * link-local IP. PHP's FILTER_FLAG_NO_PRIV_RANGE + FILTER_FLAG_NO_RES_RANGE
 * cover RFC1918, 127/8, 169.254/16 (incl. metadata), IPv6 ::1, fc00::/7,
 * fe80::/10, multicast, broadcast, and reserved space — but their coverage
 * varies by PHP version, so an explicit CIDR blocklist (BLOCKED_CIDRS) is
 * checked as well. IPv4-mapped / IPv4-compatible / NAT64 IPv6 addresses are
 * unwrapped and the embedded IPv4 address is checked too.
 *
 * Fetching: request() and download() never let the HTTP library follow
 * redirects on its own. Each hop is re-checked by the guard, and the
 * connection is pinned to the IP the guard approved (CURLOPT_RESOLVE via the
 * http_api_curl hook) so a short-TTL DNS record cannot pass the check and
 * then resolve to an internal address at connect time (DNS rebinding).
 * A hostname fetch that cannot be pinned (no cURL, an HTTP proxy, or the
 * hook never firing) is refused rather than sent unpinned (SEC2-04).
 * So is a host WordPress or cURL would rewrite before connecting (Unicode,
 * percent-encoded, short or numeric IPv4 forms): the pin is matched by name,
 * so it would not cover the rewritten one (R58SEC-01). A port that is not
 * plain digits, and a host starting with "-", are refused for the same reason.
 *
 * Only ports 80, 443, 8080 and 8443 are allowed (R5SEC-11); extend the list
 * with the `ai_site_connector_allowed_ports` filter.
 *
 * Operators with legitimate internal-host needs (intranet upload sources,
 * private webhook receivers) can override per-host via the
 * `ai_site_connector_url_guard_allow_host` filter. Allowed hosts skip both
 * the IP blocklist and the port policy.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Url_Guard {

	/**
	 * Ranges refused regardless of what PHP's filter flags say on this build.
	 *
	 * @var string[]
	 */
	const BLOCKED_CIDRS = array(
		'0.0.0.0/8',       // "This" network, incl. 0.0.0.0.
		'10.0.0.0/8',      // RFC1918.
		'100.64.0.0/10',   // CGNAT (RFC6598).
		'127.0.0.0/8',     // Loopback.
		'169.254.0.0/16',  // Link-local, cloud metadata.
		'172.16.0.0/12',   // RFC1918.
		'192.0.0.0/24',    // IETF protocol assignments.
		'192.0.2.0/24',    // TEST-NET-1.
		'192.168.0.0/16',  // RFC1918.
		'198.18.0.0/15',   // Benchmarking.
		'198.51.100.0/24', // TEST-NET-2.
		'203.0.113.0/24',  // TEST-NET-3.
		'224.0.0.0/4',     // Multicast.
		'240.0.0.0/4',     // Reserved + broadcast.
		'::/128',          // Unspecified.
		'::1/128',         // Loopback.
		'2001:db8::/32',   // Documentation (RFC3849).
		'fc00::/7',        // Unique local.
		'fe80::/10',       // Link-local.
		'fec0::/10',       // Deprecated site-local.
		'ff00::/8',        // Multicast.
	);

	/** Ports outbound fetches may use unless filtered (R5SEC-11). */
	const DEFAULT_ALLOWED_PORTS = array( 80, 443, 8080, 8443 );

	/** Maximum redirect hops download() will follow (each one re-checked). */
	const MAX_REDIRECTS = 5;

	/**
	 * Active connection pin for the http_api_curl hook, or null.
	 *
	 * @var array{host: string, port: int, ip: string}|null
	 */
	private static $pin = null;

	/**
	 * Whether pin_curl_handle() applied the active pin to a cURL handle.
	 *
	 * @var bool
	 */
	private static $pin_applied = false;

	/**
	 * Verify that a URL is safe to fetch from this server.
	 *
	 * @param string $url
	 * @param string $context Short label for audit logs / filter callers.
	 * @return true|WP_Error true when safe; WP_Error with status 400 when not.
	 */
	public static function check_outbound_safe( $url, $context = '' ) {
		$res = self::inspect( $url, $context );
		return is_wp_error( $res ) ? $res : true;
	}

	/**
	 * Same checks as check_outbound_safe(), but returns what was approved so
	 * the caller can pin the connection to it.
	 *
	 * @param string $url
	 * @param string $context
	 * @return array{host: string, port: int, scheme: string, ips: string[]}|WP_Error
	 *         The IP list is empty when the host was allowed by the operator filter.
	 */
	public static function inspect( $url, $context = '' ) {
		$url    = (string) $url;
		$parsed = wp_parse_url( $url );
		if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
			return new WP_Error(
				'asc_url_invalid',
				__( 'URL is malformed.', 'ai-site-connector' ),
				array( 'status' => 400, 'context' => $context )
			);
		}

		$scheme = strtolower( $parsed['scheme'] );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return new WP_Error(
				'asc_url_bad_scheme',
				__( 'URL scheme must be http or https.', 'ai-site-connector' ),
				array( 'status' => 400, 'context' => $context, 'scheme' => $scheme )
			);
		}

		$host   = (string) $parsed['host'];
		$port   = isset( $parsed['port'] ) ? (int) $parsed['port'] : ( 'https' === $scheme ? 443 : 80 );
		$result = array(
			'host'   => trim( $host, '[]' ),
			'port'   => $port,
			'scheme' => $scheme,
			'ips'    => array(),
		);

		/**
		 * Allow operators to opt a specific host out of the SSRF blocklist.
		 * Useful for legitimate internal/intranet upload sources.
		 *
		 * @param bool   $allowed Default false.
		 * @param string $host    The URL host (no brackets, no port).
		 * @param string $url     The full URL being checked.
		 * @param string $context Short caller label.
		 */
		if ( (bool) apply_filters( 'ai_site_connector_url_guard_allow_host', false, $host, $url, $context ) ) {
			return $result;
		}

		// R58SEC-01: the DNS check and the pin below are only worth something
		// for the exact host name cURL ends up connecting to.
		if ( ! self::is_canonical_host( $host, $url ) ) {
			return new WP_Error(
				'asc_url_invalid',
				__( 'URL host must be a plain ASCII host name or a standard IP address. Write an international domain name in its xn-- (Punycode) form.', 'ai-site-connector' ),
				array(
					'status'  => 400,
					'context' => $context,
					'host'    => $host,
					'reason'  => 'host_not_canonical',
				)
			);
		}
		if ( ! self::is_canonical_port( $url ) ) {
			return new WP_Error(
				'asc_url_invalid',
				__( 'URL is malformed.', 'ai-site-connector' ),
				array(
					'status'  => 400,
					'context' => $context,
					'host'    => $host,
					'reason'  => 'port_not_canonical',
				)
			);
		}

		// R5SEC-11: refuse non-web ports (25, 6379, 9200, ...) on public
		// hosts so sideload and webhook fetches cannot probe other services.
		// Hosts the operator allowed above skip this too (intranet receivers
		// often listen on custom ports).
		if ( ! in_array( $port, self::allowed_ports( $host, $context ), true ) ) {
			return new WP_Error(
				'asc_url_port_not_allowed',
				sprintf(
					/* translators: %d: TCP port number from the URL. */
					__( 'URL port %d is not allowed. Use a standard web port (80, 443, 8080 or 8443).', 'ai-site-connector' ),
					$port
				),
				array(
					'status'  => 400,
					'context' => $context,
					'host'    => $host,
					'port'    => $port,
				)
			);
		}

		/**
		 * Short-circuit DNS resolution for a host (custom resolvers, tests).
		 * Every returned address is still checked against the blocklist and
		 * becomes the pinned connection target.
		 *
		 * @param string[]|null $ips  Null to use the system resolver.
		 * @param string        $host The URL host.
		 */
		$ips = apply_filters( 'ai_site_connector_url_guard_pre_resolve', null, $host );
		$ips = is_array( $ips ) ? array_values( array_map( 'strval', $ips ) ) : self::resolve_all( $host );
		if ( empty( $ips ) ) {
			return new WP_Error(
				'asc_url_unresolvable',
				__( 'URL host did not resolve to any IP address.', 'ai-site-connector' ),
				array( 'status' => 400, 'context' => $context, 'host' => $host )
			);
		}
		foreach ( $ips as $ip ) {
			if ( self::is_blocked_ip( $ip ) ) {
				return new WP_Error(
					'asc_url_internal',
					__( 'URL host resolves to a private, loopback, link-local, or reserved IP and is not allowed.', 'ai-site-connector' ),
					array(
						'status'  => 400,
						'context' => $context,
						'host'    => $host,
						'reason'  => 'private_or_reserved_ip',
					)
				);
			}
		}
		$result['ips'] = $ips;
		return $result;
	}

	/**
	 * Will cURL connect to exactly this host spelling (R58SEC-01)?
	 *
	 * Core's Requests library converts a Unicode host to xn-- and decodes %XX
	 * before cURL sees the URL, and cURL turns forms such as 127.1 or 0x7f.1
	 * into an IPv4 address. The guard would then have checked and pinned
	 * another name than the one cURL looks up. Only a dotted-quad IPv4
	 * address, a bracketed IPv6 address, or a name made of letters, digits,
	 * hyphens and underscores passes through both unchanged. The name may not
	 * start with a hyphen: "-host:port:ip" in CURLOPT_RESOLVE removes an entry
	 * instead of adding one, so nothing would be pinned.
	 *
	 * @param string $host Host as returned by wp_parse_url().
	 * @param string $url  The URL it came from.
	 * @return bool
	 */
	private static function is_canonical_host( $host, $url ) {
		// parse_url() replaces control characters with "_", which would hide
		// them from the checks below, so look at the raw authority as well.
		if ( ! preg_match( '#^[^:/?\#]+://([^/?\#]*)#', $url, $m ) || preg_match( '/[\x00-\x20\x7f\\\\]/', $m[1] ) ) {
			return false;
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return true;
		}
		if ( '[' === $host[0] ) {
			return ']' === substr( $host, -1 ) && false !== filter_var( substr( $host, 1, -1 ), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 );
		}
		// No empty labels, so no trailing dot either: cURL versions differ on
		// whether it is kept when the pin is looked up.
		if ( ! preg_match( '/^(?!-)[a-z0-9_-]+(?:\.[a-z0-9_-]+)*$/iD', $host ) ) {
			return false;
		}
		// A numeric last label makes cURL read the host as an IPv4 address.
		return ! preg_match( '/(?:^|\.)(?:[0-9]+|0x[0-9a-f]*)$/iD', $host );
	}

	/**
	 * Will cURL connect to the port wp_parse_url() reports (R58SEC-01)?
	 *
	 * parse_url() reads ":8080x" as 8080, but core's Requests library drops a
	 * port that is not all digits and connects to the scheme default. Older
	 * PHP versions report ":0" as no port, while Requests keeps it. An empty
	 * port (":") is the scheme default for both.
	 *
	 * Port 443 on http and port 80 on https are refused too: Requests drops a
	 * port that is the scheme default and caches the result per "host:port"
	 * without the scheme, so after https://host:443 a request (or redirect) to
	 * http://host:443 would connect to port 80.
	 *
	 * @param string $url URL about to be fetched.
	 * @return bool
	 */
	private static function is_canonical_port( $url ) {
		// Same split as Requests: user info ends at the last "@", and the port
		// starts at the first ":" after the host.
		if ( ! preg_match( '#^([^:/?\#]+)://(?:[^/?\#]*@)?(?:\[[^\]/?\#@]*\]|[^:/?\#@\[\]]*)(?::([^/?\#@]*))?(?:[/?\#]|$)#D', $url, $m ) ) {
			return false;
		}
		if ( ! isset( $m[2] ) || '' === $m[2] ) {
			return true;
		}
		$other_default = 'https' === strtolower( $m[1] ) ? 80 : 443;
		return ctype_digit( $m[2] ) && (int) $m[2] > 0 && (int) $m[2] !== $other_default;
	}

	/**
	 * TCP ports outbound fetches may use (R5SEC-11).
	 *
	 * @param string $host    The URL host (for filter callers).
	 * @param string $context Short caller label (for filter callers).
	 * @return int[]
	 */
	public static function allowed_ports( $host = '', $context = '' ) {
		/**
		 * Filter the TCP ports outbound sideload and webhook fetches may use.
		 * A URL without an explicit port uses its scheme default (80 or 443).
		 *
		 * @param int[]  $ports   Default array( 80, 443, 8080, 8443 ).
		 * @param string $host    The URL host.
		 * @param string $context Short caller label (e.g. webhook_delivery).
		 */
		return self::normalize_ports( apply_filters( 'ai_site_connector_allowed_ports', self::DEFAULT_ALLOWED_PORTS, $host, $context ) );
	}

	/**
	 * Clean a filtered port list: keep integers (or numeric strings) in
	 * 1-65535. A non-array filter result falls back to the defaults.
	 *
	 * @param mixed $raw Value returned by a third-party filter callback.
	 * @return int[]
	 */
	public static function normalize_ports( $raw ) {
		if ( ! is_array( $raw ) ) {
			return self::DEFAULT_ALLOWED_PORTS;
		}
		$out = array();
		foreach ( $raw as $p ) {
			if ( is_numeric( $p ) && (int) $p >= 1 && (int) $p <= 65535 ) {
				$out[] = (int) $p;
			}
		}
		return $out;
	}

	/**
	 * Resolve every IPv4 and IPv6 address a host points at.
	 *
	 * If $host is already an IP literal (with or without brackets), returns it directly.
	 *
	 * @param string $host
	 * @return string[]
	 */
	public static function resolve_all( $host ) {
		$host = (string) $host;

		// IP literal short-circuit. Strip optional brackets for IPv6 in URLs.
		$clean = trim( $host, '[]' );
		if ( filter_var( $clean, FILTER_VALIDATE_IP ) ) {
			return array( $clean );
		}

		$ips = array();
		if ( function_exists( 'dns_get_record' ) ) {
			$records_a = @dns_get_record( $host, DNS_A );
			if ( is_array( $records_a ) ) {
				foreach ( $records_a as $r ) {
					if ( ! empty( $r['ip'] ) ) {
						$ips[] = (string) $r['ip'];
					}
				}
			}
			$records_aaaa = @dns_get_record( $host, DNS_AAAA );
			if ( is_array( $records_aaaa ) ) {
				foreach ( $records_aaaa as $r ) {
					if ( ! empty( $r['ipv6'] ) ) {
						$ips[] = (string) $r['ipv6'];
					}
				}
			}
		}
		if ( empty( $ips ) && function_exists( 'gethostbyname' ) ) {
			$resolved = @gethostbyname( $host );
			if ( is_string( $resolved ) && $resolved !== $host && filter_var( $resolved, FILTER_VALIDATE_IP ) ) {
				$ips[] = $resolved;
			}
		}
		return $ips;
	}

	/**
	 * Is this IP one we refuse to fetch from?
	 *
	 * @param string $ip
	 * @return bool true when the IP is private/loopback/reserved (block);
	 *              false when public-routable (allow).
	 */
	public static function is_blocked_ip( $ip ) {
		$ip = (string) $ip;
		if ( '' === $ip || ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return true;
		}
		// FILTER_FLAG_NO_PRIV_RANGE = RFC1918 + fc00::/7
		// FILTER_FLAG_NO_RES_RANGE  = 0/8, 127/8, 169.254/16, multicast, broadcast,
		//                             ::1, fe80::/10, etc.
		$is_public = filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		if ( false === $is_public ) {
			return true;
		}
		// Explicit list — the filter flags differ across PHP versions (e.g.
		// CGNAT 100.64/10 is never covered, ::ffff:127.0.0.1 only on some).
		foreach ( self::BLOCKED_CIDRS as $cidr ) {
			if ( self::ip_in_cidr( $ip, $cidr ) ) {
				return true;
			}
		}
		// IPv6 that embeds an IPv4 address: check every IPv4 part too.
		foreach ( self::embedded_ipv4s( $ip ) as $embedded ) {
			if ( self::is_blocked_ip( $embedded ) ) {
				return true;
			}
		}
		// Local-use NAT64 (64:ff9b:1::/48, RFC8215) in a layout other than
		// /96: the IPv4 position depends on the operator's prefix length, so
		// fail closed.
		if ( self::ip_in_cidr( $ip, '64:ff9b:1::/48' ) && array() === self::embedded_ipv4s( $ip ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Return the first IPv4 address embedded in an IPv6 address (see
	 * embedded_ipv4s()), or null.
	 *
	 * @param string $ip
	 * @return string|null
	 */
	public static function embedded_ipv4( $ip ) {
		$all = self::embedded_ipv4s( $ip );
		return array() === $all ? null : $all[0];
	}

	/**
	 * Every IPv4 address an IPv6 address may route to, for the transition
	 * formats that embed one:
	 *
	 *  - IPv4-mapped ::ffff:0:0/96, IPv4-compatible ::/96, IPv4-translated
	 *    ::ffff:0:0:0/96, NAT64 64:ff9b::/96 and local-use NAT64
	 *    64:ff9b:1::/96 (RFC8215): the last 32 bits;
	 *  - 6to4 2002::/16 (RFC3056): bits 16-47;
	 *  - Teredo 2001::/32 (RFC4380): the server (bits 32-63) and the client
	 *    (last 32 bits, inverted).
	 *
	 * @param string $ip
	 * @return string[]
	 */
	public static function embedded_ipv4s( $ip ) {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return array();
		}
		$bin = inet_pton( $ip );
		if ( false === $bin || 16 !== strlen( $bin ) ) {
			return array();
		}
		$packed   = array();
		$prefix   = substr( $bin, 0, 12 );
		$prefixes = array(
			str_repeat( "\0", 10 ) . "\xff\xff",            // ::ffff:a.b.c.d (mapped).
			str_repeat( "\0", 12 ),                          // ::a.b.c.d (compatible).
			str_repeat( "\0", 8 ) . "\xff\xff\0\0",          // ::ffff:0:a.b.c.d (translated).
			"\0\x64\xff\x9b" . str_repeat( "\0", 8 ),         // 64:ff9b::a.b.c.d (NAT64).
			"\0\x64\xff\x9b\0\x01" . str_repeat( "\0", 6 ),   // 64:ff9b:1::a.b.c.d (local-use NAT64).
		);
		if ( in_array( $prefix, $prefixes, true ) ) {
			$packed[] = substr( $bin, 12 );
		} elseif ( "\x20\x02" === substr( $bin, 0, 2 ) ) {
			$packed[] = substr( $bin, 2, 4 );                // 2002:aabb:ccdd:: (6to4).
		} elseif ( "\x20\x01\0\0" === substr( $bin, 0, 4 ) ) {
			$packed[] = substr( $bin, 4, 4 );                // Teredo server.
			$client = '';
			for ( $i = 12; $i < 16; $i++ ) {
				$client .= chr( 0xff ^ ord( $bin[ $i ] ) ); // Teredo client (bits inverted).
			}
			$packed[] = $client;
		}
		$out = array();
		foreach ( $packed as $raw ) {
			$v4 = inet_ntop( $raw );
			if ( false !== $v4 ) {
				$out[] = $v4;
			}
		}
		return $out;
	}

	/**
	 * Is $ip inside $cidr? Address families must match.
	 *
	 * @param string $ip
	 * @param string $cidr e.g. '100.64.0.0/10' or 'fc00::/7'.
	 * @return bool
	 */
	public static function ip_in_cidr( $ip, $cidr ) {
		$parts = explode( '/', (string) $cidr, 2 );
		$net   = inet_pton( $parts[0] );
		$addr  = inet_pton( (string) $ip );
		if ( false === $net || false === $addr || strlen( $net ) !== strlen( $addr ) ) {
			return false;
		}
		$bits  = isset( $parts[1] ) ? (int) $parts[1] : strlen( $net ) * 8;
		$bytes = intdiv( $bits, 8 );
		if ( $bytes > 0 && substr( $addr, 0, $bytes ) !== substr( $net, 0, $bytes ) ) {
			return false;
		}
		$rem = $bits % 8;
		if ( 0 === $rem ) {
			return true;
		}
		$mask = ( 0xff << ( 8 - $rem ) ) & 0xff;
		return ( ord( $addr[ $bytes ] ) & $mask ) === ( ord( $net[ $bytes ] ) & $mask );
	}

	/**
	 * One guarded HTTP request. Redirects are never followed here; the
	 * connection is pinned to the IP the guard approved.
	 *
	 * @param string              $method  'GET', 'POST', ...
	 * @param string              $url
	 * @param array<string,mixed> $args    wp_remote_request() args. 'redirection' is forced to 0.
	 * @param string              $context Short caller label.
	 * @return array<string,mixed>|WP_Error wp_remote_request() response, or a guard WP_Error.
	 */
	public static function request( $method, $url, $args = array(), $context = '' ) {
		return self::request_checked( $method, $url, self::inspect( $url, $context ), $args, $context );
	}

	/**
	 * request() with an inspect() result the caller already has, so a batch
	 * of requests to one URL costs one DNS lookup instead of one per request
	 * (SEC2-13). The connection is still pinned to the approved IP.
	 *
	 * @param string                       $method  'GET', 'POST', ...
	 * @param string                       $url
	 * @param array<string,mixed>|WP_Error $check   inspect( $url ) result. A WP_Error is
	 *                                              returned as-is; a result for another
	 *                                              host or port is ignored and the URL
	 *                                              is inspected again.
	 * @param array<string,mixed>          $args    wp_remote_request() args. 'redirection' is forced to 0.
	 * @param string                       $context Short caller label.
	 * @return array<string,mixed>|WP_Error wp_remote_request() response, or a guard WP_Error.
	 */
	public static function request_checked( $method, $url, $check, $args = array(), $context = '' ) {
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		if ( ! self::check_matches_url( $check, $url ) ) {
			$check = self::inspect( $url, $context );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
		}
		$args                = is_array( $args ) ? $args : array();
		$args['method']      = strtoupper( (string) $method );
		$args['redirection'] = 0;

		$pinned = false;
		if ( ! empty( $check['ips'] ) && ! filter_var( $check['host'], FILTER_VALIDATE_IP ) ) {
			// SEC2-04: the pin only works when cURL opens the connection
			// itself. Without cURL, or through an HTTP proxy, the hostname
			// would be resolved again at connect time, so refuse instead of
			// fetching unpinned.
			$unavailable = self::pinning_unavailable_reason( $url );
			if ( '' !== $unavailable ) {
				return self::pin_error( $unavailable, $check['host'], $context );
			}
			self::$pin         = array(
				'host' => $check['host'],
				'port' => (int) $check['port'],
				'ip'   => self::preferred_ip( $check['ips'] ),
			);
			self::$pin_applied = false;
			add_action( 'http_api_curl', array( __CLASS__, 'pin_curl_handle' ), 10, 3 );
			$pinned = true;
		}
		$response = wp_remote_request( $url, $args );
		if ( $pinned ) {
			remove_action( 'http_api_curl', array( __CLASS__, 'pin_curl_handle' ), 10 );
			$applied           = self::pin_applied();
			self::$pin         = null;
			self::$pin_applied = false;
			if ( ! $applied ) {
				// The transport never reached the http_api_curl hook (another
				// transport was picked, or a core change dropped the hook), so
				// the connection was not pinned: discard whatever came back.
				return self::pin_error( 'pin_not_applied', $check['host'], $context );
			}
		}
		return $response;
	}

	/**
	 * Is $check an inspect() result for the scheme, host and port of $url?
	 *
	 * A URL inspect() would refuse for its spelling never matches a pinnable
	 * result, even when parse_url() reads the same host and port from it
	 * (R58SEC-01).
	 *
	 * @param mixed  $check Candidate inspect() result.
	 * @param string $url   URL about to be fetched.
	 * @return bool
	 */
	private static function check_matches_url( $check, $url ) {
		if ( ! is_array( $check ) || ! isset( $check['host'], $check['port'], $check['scheme'], $check['ips'] ) || ! is_array( $check['ips'] ) ) {
			return false;
		}
		$parsed = wp_parse_url( (string) $url );
		if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
			return false;
		}
		if ( ! empty( $check['ips'] ) && ( ! self::is_canonical_host( (string) $parsed['host'], (string) $url ) || ! self::is_canonical_port( (string) $url ) ) ) {
			return false;
		}
		$scheme = strtolower( (string) $parsed['scheme'] );
		$port   = isset( $parsed['port'] ) ? (int) $parsed['port'] : ( 'https' === $scheme ? 443 : 80 );
		return $scheme === $check['scheme']
			&& strtolower( trim( (string) $parsed['host'], '[]' ) ) === strtolower( (string) $check['host'] )
			&& $port === (int) $check['port'];
	}

	/**
	 * Why a hostname fetch to $url cannot be pinned, or '' when it can.
	 *
	 * @param string $url URL about to be fetched.
	 * @return string '', 'no_curl' or 'proxy'.
	 */
	public static function pinning_unavailable_reason( $url ) {
		$reason = '';
		if ( ! function_exists( 'curl_init' ) || ! function_exists( 'curl_exec' ) || ! defined( 'CURLOPT_RESOLVE' ) ) {
			$reason = 'no_curl';
		} elseif ( class_exists( 'WP_HTTP_Proxy' ) ) {
			$proxy = new WP_HTTP_Proxy();
			if ( $proxy->is_enabled() && $proxy->send_through_proxy( $url ) ) {
				$reason = 'proxy';
			}
		}
		/**
		 * Filter why a guarded fetch cannot pin its connection ('' = it can).
		 *
		 * Returning '' for a 'no_curl' or 'proxy' reason sends the request
		 * unpinned, which gives up DNS-rebinding protection. The response is
		 * still discarded when the pin was not applied.
		 *
		 * @param string $reason '', 'no_curl' or 'proxy'.
		 * @param string $url    URL about to be fetched.
		 */
		return (string) apply_filters( 'ai_site_connector_url_guard_pinning_unavailable', $reason, $url );
	}

	/**
	 * Error for a fetch whose connection cannot be pinned.
	 *
	 * @param string $reason  'no_curl', 'proxy' or 'pin_not_applied'.
	 * @param string $host    Host being fetched.
	 * @param string $context Short caller label.
	 * @return WP_Error
	 */
	private static function pin_error( $reason, $host, $context ) {
		switch ( $reason ) {
			case 'proxy':
				$message = __( 'Refusing to fetch through an HTTP proxy: the connection cannot be pinned to the checked IP address.', 'ai-site-connector' );
				break;
			case 'pin_not_applied':
				$message = __( 'The HTTP request did not go through cURL, so the connection was not pinned to the checked IP address; the response was discarded.', 'ai-site-connector' );
				break;
			default:
				$message = __( 'Refusing to fetch by hostname without the PHP cURL extension: the connection cannot be pinned to the checked IP address.', 'ai-site-connector' );
		}
		return new WP_Error(
			'asc_url_pin_unavailable',
			$message,
			array(
				'status'  => 502,
				'context' => $context,
				'host'    => $host,
				'reason'  => $reason,
			)
		);
	}

	/**
	 * Download a URL to a temp file, following up to MAX_REDIRECTS redirects
	 * and re-running the guard (and the connection pin) on every hop.
	 *
	 * @param string $url
	 * @param string $context   Short caller label.
	 * @param int    $max_bytes Reject bodies larger than this many bytes.
	 * @param int    $timeout   Per-hop timeout in seconds.
	 * @return string|WP_Error Temp file path on success. Caller unlinks it.
	 */
	public static function download( $url, $context = '', $max_bytes = 0, $timeout = 30 ) {
		$max_bytes = (int) $max_bytes;
		$current   = (string) $url;
		for ( $hop = 0; $hop <= self::MAX_REDIRECTS; $hop++ ) {
			$tmp = wp_tempnam( (string) wp_parse_url( $current, PHP_URL_PATH ) );
			if ( ! $tmp ) {
				return new WP_Error( 'asc_download_tmp', __( 'Could not create a temporary file.', 'ai-site-connector' ), array( 'status' => 500 ) );
			}
			$args = array(
				'timeout'  => (int) $timeout,
				'stream'   => true,
				'filename' => $tmp,
			);
			if ( $max_bytes > 0 ) {
				// One byte over the cap so an exactly-at-cap file is not
				// mistaken for a truncated one.
				$args['limit_response_size'] = $max_bytes + 1;
			}
			$response = self::request( 'GET', $current, $args, $context );
			if ( is_wp_error( $response ) ) {
				self::unlink_quietly( $tmp );
				return $response;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code >= 300 && $code < 400 ) {
				self::unlink_quietly( $tmp );
				$location = (string) wp_remote_retrieve_header( $response, 'location' );
				if ( '' === $location ) {
					return new WP_Error( 'asc_download_bad_redirect', __( 'Redirect response had no Location header.', 'ai-site-connector' ), array( 'status' => 502 ) );
				}
				$current = self::absolute_url( $location, $current );
				continue;
			}
			if ( $code < 200 || $code >= 300 ) {
				self::unlink_quietly( $tmp );
				return new WP_Error(
					'asc_download_http_error',
					/* translators: %d: HTTP status code. */
					sprintf( __( 'Remote server returned HTTP %d.', 'ai-site-connector' ), $code ),
					array( 'status' => 502, 'http_status' => $code )
				);
			}

			$declared = (int) wp_remote_retrieve_header( $response, 'content-length' );
			clearstatcache( true, $tmp );
			$size = is_file( $tmp ) ? (int) filesize( $tmp ) : 0;
			if ( $max_bytes > 0 && ( $declared > $max_bytes || $size > $max_bytes ) ) {
				self::unlink_quietly( $tmp );
				return new WP_Error(
					'asc_download_too_large',
					/* translators: %d: maximum size in bytes. */
					sprintf( __( 'Remote file is larger than the %d byte limit.', 'ai-site-connector' ), $max_bytes ),
					array( 'status' => 413, 'max_bytes' => $max_bytes )
				);
			}
			return $tmp;
		}
		return new WP_Error( 'asc_download_too_many_redirects', __( 'Too many redirects.', 'ai-site-connector' ), array( 'status' => 502 ) );
	}

	/**
	 * http_api_curl callback: pin the request's host to the approved IP.
	 *
	 * @param resource|CurlHandle $handle
	 * @param array<string,mixed> $parsed_args
	 * @param string              $url
	 * @return void
	 */
	public static function pin_curl_handle( $handle, $parsed_args = array(), $url = '' ) {
		unset( $parsed_args );
		if ( null === self::$pin ) {
			return;
		}
		$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
		if ( '' !== $url && strtolower( self::$pin['host'] ) !== $host ) {
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
		if ( ! curl_setopt( $handle, CURLOPT_RESOLVE, array( self::curl_resolve_entry( self::$pin['host'], self::$pin['port'], self::$pin['ip'] ) ) ) ) {
			return;
		}
		self::$pin_applied = true;
		// Never let curl itself follow redirects or switch protocols.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
		curl_setopt( $handle, CURLOPT_FOLLOWLOCATION, false );
		if ( defined( 'CURLOPT_PROTOCOLS' ) && defined( 'CURLPROTO_HTTP' ) && defined( 'CURLPROTO_HTTPS' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
			curl_setopt( $handle, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS );
		}
	}

	/**
	 * CURLOPT_RESOLVE entry ("host:port:ip"; IPv6 in brackets).
	 *
	 * @param string $host
	 * @param int    $port
	 * @param string $ip
	 * @return string
	 */
	public static function curl_resolve_entry( $host, $port, $ip ) {
		$ip = (string) $ip;
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$ip = '[' . $ip . ']';
		}
		return (string) $host . ':' . (int) $port . ':' . $ip;
	}

	/**
	 * The currently active pin (tests / diagnostics).
	 *
	 * @return array{host: string, port: int, ip: string}|null
	 */
	public static function current_pin() {
		return self::$pin;
	}

	/**
	 * Whether the active pin has been applied to a cURL handle (tests).
	 *
	 * @return bool
	 */
	public static function pin_applied() {
		return self::$pin_applied;
	}

	/**
	 * Resolve a Location header against the URL it came from.
	 *
	 * @param string $location
	 * @param string $base
	 * @return string
	 */
	public static function absolute_url( $location, $base ) {
		$location = trim( (string) $location );
		if ( preg_match( '#^[a-z][a-z0-9+.\-]*:#i', $location ) ) {
			return $location;
		}
		$b      = wp_parse_url( (string) $base );
		$scheme = isset( $b['scheme'] ) ? $b['scheme'] : 'http';
		if ( 0 === strpos( $location, '//' ) ) {
			return $scheme . ':' . $location;
		}
		$host = isset( $b['host'] ) ? $b['host'] : '';
		if ( false !== strpos( $host, ':' ) ) {
			$host = '[' . trim( $host, '[]' ) . ']';
		}
		$origin = $scheme . '://' . $host . ( isset( $b['port'] ) ? ':' . (int) $b['port'] : '' );
		if ( 0 === strpos( $location, '/' ) ) {
			return $origin . $location;
		}
		$path = isset( $b['path'] ) ? $b['path'] : '/';
		$dir  = substr( $path, 0, (int) strrpos( $path, '/' ) + 1 );
		return $origin . ( '' === $dir ? '/' : $dir ) . $location;
	}

	/**
	 * Prefer an IPv4 address (most hosts have working v4 egress).
	 *
	 * @param string[] $ips
	 * @return string
	 */
	private static function preferred_ip( array $ips ) {
		foreach ( $ips as $ip ) {
			if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
				return (string) $ip;
			}
		}
		return (string) reset( $ips );
	}

	/**
	 * Remove a temporary download, if it exists.
	 *
	 * @param mixed $file Temporary file path (validated before deleting).
	 * @return void
	 */
	private static function unlink_quietly( $file ) {
		if ( is_string( $file ) && '' !== $file && file_exists( $file ) ) {
			wp_delete_file( $file );
		}
	}
}
