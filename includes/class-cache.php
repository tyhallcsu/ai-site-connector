<?php
/**
 * Cache purge tool — detects supported cache layers and flushes safely.
 *
 * Designed to be a no-op for everything that isn't actively installed:
 * each layer is feature-detected before invocation so a site with WP
 * Rocket but no LiteSpeed runs only Rocket's flush.
 *
 * Returns a structured report ({ success, purged[], skipped[], warnings[],
 * warning_details[] })
 * so callers can present the result without guessing.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Cache {

	/** Report warning when only the runtime object cache was cleared. */
	const OBJECT_RUNTIME_WARNING = 'Only runtime object cache was cleared; persistent entries were preserved. Set object_global=true only if flushing every site sharing this cache is intended.';

	/** Report warning when the persistent object cache was left untouched. */
	const OBJECT_PRESERVED_WARNING = 'Persistent object cache was preserved because a safe runtime flush is unavailable. Set object_global=true only if flushing every site sharing this cache is intended.';

	public static function register_hooks() {
		add_action( 'admin_post_ai_site_connector_purge_cache', array( __CLASS__, 'handle_admin_purge' ) );
	}

	/** Default seconds between agent-triggered purges (SEC2-17). */
	const PURGE_COOLDOWN_SECONDS = 30;

	/** Transient holding the time the current cooldown ends. */
	const COOLDOWN_TRANSIENT = 'ai_site_connector_purge_cooldown';

	/**
	 * Claim the per-site purge slot for an agent request (REST and MCP).
	 *
	 * A purge can empty the CDN (Cloudflare purge_everything) and shared
	 * object caches, so a looping agent could keep the origin cold. Agent
	 * purges are limited to one per cooldown window; the admin button and
	 * WP-CLI are not limited.
	 *
	 * @return true|WP_Error 429 ai_site_connector_rate_limited while cooling down.
	 */
	public static function claim_purge_slot() {
		/**
		 * Filter the minimum seconds between agent cache purges. 0 disables it.
		 *
		 * @param int $seconds Default 30.
		 */
		$seconds = (int) apply_filters( 'ai_site_connector_cache_purge_cooldown', self::PURGE_COOLDOWN_SECONDS );
		if ( $seconds <= 0 ) {
			return true;
		}
		$now   = time();
		$until = (int) get_transient( self::COOLDOWN_TRANSIENT );
		if ( $until > $now ) {
			$retry = $until - $now;
			return new WP_Error(
				'ai_site_connector_rate_limited',
				sprintf(
					/* translators: %d: seconds to wait. */
					__( 'Caches were purged moments ago. Retry in %d seconds.', 'ai-site-connector' ),
					$retry
				),
				array(
					'status'      => 429,
					'bucket'      => 'cache_purge',
					'retry_after' => $retry,
				)
			);
		}
		set_transient( self::COOLDOWN_TRANSIENT, $now + $seconds, $seconds );
		return true;
	}

	/**
	 * Remaining agent purge cooldown to carry across a global purge (SEC2-17).
	 *
	 * With a persistent object cache, transients live in that cache, so a
	 * global purge (wp_cache_flush(), LiteSpeed purge_all, w3tc_flush_all or a
	 * third-party hook) would erase the cooldown the purge itself just set and
	 * let a looping agent purge again immediately.
	 *
	 * @param array $opts Parsed purge() options.
	 * @return int Cooldown end time to restore, or 0 when nothing needs keeping.
	 */
	private static function cooldown_to_keep( $opts ) {
		if ( ! $opts['object'] || true !== $opts['object_global'] || ! wp_using_ext_object_cache() ) {
			// Without an external object cache transients live in the options table.
			return 0;
		}
		return (int) get_transient( self::COOLDOWN_TRANSIENT );
	}

	/**
	 * Re-store the cooldown after every purge layer has run.
	 *
	 * @param int $until Value from cooldown_to_keep().
	 */
	private static function restore_cooldown( $until ) {
		$left = $until - time();
		if ( $left > 0 && (int) get_transient( self::COOLDOWN_TRANSIENT ) !== $until ) {
			set_transient( self::COOLDOWN_TRANSIENT, $until, $left );
		}
	}

	/**
	 * Run the multi-layer purge. Safe to call from REST, CLI, admin-post.
	 *
	 * @param array $opts {
	 *     @type bool $object  Clear safe WP object cache scope (default true).
	 *     @type bool $object_global Explicitly allow a full persistent object-cache flush (default false).
	 *     @type bool $rocket  Try WP Rocket (default true).
	 *     @type bool $litespeed Try LiteSpeed (default true).
	 *     @type bool $w3tc    Try W3 Total Cache (default true).
	 *     @type bool $elementor Try Elementor file cache (default true).
	 *     @type bool $siteground Try SiteGround Speed Optimizer (default true).
	 *     @type bool $super_cache Try WP Super Cache (default true).
	 *     @type bool $breeze Try Breeze page/minification/Varnish caches (default true).
	 *     @type bool $nginx_helper Try Nginx Helper (default true).
	 *     @type bool $kinsta Try Kinsta page cache (default true).
	 *     @type bool $wp_engine Try WP Engine page cache (default true).
	 *     @type bool $cloudflare Try Cloudflare (default true — but only fires when zone/token configured).
	 * }
	 * @return array { success, purged, skipped, warnings, warning_details }. warnings are
	 *               English text; warning_details[ n ] is the stable { code, args } of
	 *               warnings[ n ], for callers that word it themselves (R61UX-04).
	 */
	public static function purge( $opts = array() ) {
		$opts = wp_parse_args(
			$opts,
			array(
				'object'         => true,
				'object_global'  => false,
				'rocket'         => true,
				'litespeed'      => true,
				'w3tc'           => true,
				'elementor'      => true,
				'cloudflare'     => true,
				'siteground'     => true,
				'super_cache'    => true,
				'breeze'         => true,
				'nginx_helper'   => true,
				'kinsta'         => true,
				'wp_engine'      => true,
			)
		);

		$report = array(
			'success'         => true,
			'purged'          => array(),
			'skipped'         => array(),
			'warnings'        => array(),
			'warning_details' => array(),
		);

		$cooldown_until = self::cooldown_to_keep( $opts );

		if ( $opts['object'] ) {
			$ok    = false;
			$layer = 'object_cache';
			if ( true === $opts['object_global'] || ! wp_using_ext_object_cache() ) {
				$ok = wp_cache_flush();
			} elseif ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) && function_exists( 'wp_cache_flush_runtime' ) ) {
				// Core polyfills may flush everything: the feature check is essential.
				$layer = 'object_cache_runtime';
				$ok    = wp_cache_flush_runtime();
				self::warn( $report, 'object_cache_runtime_only', self::OBJECT_RUNTIME_WARNING );
			} else {
				self::warn( $report, 'object_cache_preserved', self::OBJECT_PRESERVED_WARNING );
			}
			$report[ $ok ? 'purged' : 'skipped' ][] = $layer;
			if ( ! $ok && empty( $report['warnings'] ) ) {
				self::warn( $report, 'object_cache_failed', 'Object cache flush returned false.' );
			} elseif ( ! $ok && 'object_cache_runtime' === $layer ) {
				self::warn( $report, 'object_cache_runtime_failed', 'Runtime object cache flush returned false.' );
			}
		} else {
			$report['skipped'][] = 'object_cache';
		}

		if ( $opts['rocket'] ) {
			// Through purge_adapter so an exception from WP Rocket is reported
			// instead of aborting the later layers and the audit row (SEC2-22).
			$callback = function_exists( 'rocket_clean_domain' ) ? static function () {
				rocket_clean_domain();
				if ( function_exists( 'rocket_clean_minify' ) ) {
					rocket_clean_minify();
				}
				return true;
			} : null;
			self::purge_adapter( 'wp_rocket', $callback, array(), $report );
		}

		if ( $opts['litespeed'] ) {
			// The broad purge_all API can also flush shared Redis/Memcached.
			$callback = array( '\\LiteSpeed\\Purge', 'purge_all_lscache' );
			if ( $opts['object'] && true === $opts['object_global'] ) {
				if ( is_callable( array( 'LiteSpeed_Cache_API', 'purge_all' ) ) ) {
					$callback = array( 'LiteSpeed_Cache_API', 'purge_all' );
				} elseif ( is_callable( array( '\\LiteSpeed\\Purge', 'purge_all' ) ) ) {
					$callback = array( '\\LiteSpeed\\Purge', 'purge_all' );
				} elseif ( false !== has_action( 'litespeed_purge_all' ) ) {
					$callback = static function () { do_action( 'litespeed_purge_all' ); };
				}
			}
			if ( ! is_callable( $callback ) && ( class_exists( 'LiteSpeed_Cache_API' ) || false !== has_action( 'litespeed_purge_all' ) ) ) {
				self::warn( $report, 'litespeed_no_page_api', 'LiteSpeed purge skipped: this version has no safe page-cache API. A broad purge requires object=true and object_global=true.' );
			}
			self::purge_adapter( 'litespeed', $callback, array(), $report );
		}

		if ( $opts['w3tc'] ) {
			// Keep object storage under the object_global opt-in, even when W3TC
			// is installed. Its flush_all routine also clears object/database caches.
			$callback = $opts['object'] && true === $opts['object_global'] ? 'w3tc_flush_all' : 'w3tc_flush_posts';
			if ( ! is_callable( $callback ) && 'w3tc_flush_posts' === $callback ) {
				$callback = 'w3tc_pgcache_flush';
			}
			self::purge_adapter( 'w3_total_cache', $callback, array(), $report );
		}

		if ( $opts['elementor'] ) {
			$done = false;
			if ( class_exists( '\Elementor\Plugin' ) ) {
				try {
					/** @noinspection PhpUndefinedMethodInspection */
					$inst = \Elementor\Plugin::$instance ?? null;
					if ( $inst && isset( $inst->files_manager ) && method_exists( $inst->files_manager, 'clear_cache' ) ) {
						$inst->files_manager->clear_cache();
						$done = true;
					}
				} catch ( \Throwable $e ) {
					self::warn( $report, 'elementor_failed', 'Elementor file cache clear threw: ' . $e->getMessage(), array( $e->getMessage() ) );
				}
			}
			$report[ $done ? 'purged' : 'skipped' ][] = 'elementor';
		}

		if ( $opts['siteground'] ) {
			self::purge_adapter( 'siteground', 'sg_cachepress_purge_cache', array(), $report );
		}
		if ( $opts['super_cache'] ) {
			self::purge_adapter( 'wp_super_cache', 'wp_cache_clear_cache', array( is_multisite() ? get_current_blog_id() : 0 ), $report );
		}
		if ( $opts['breeze'] ) {
			// Breeze's all-cache hook also flushes shared object storage. Use its
			// page/minification and Varnish APIs without that side effect.
			$callback = is_callable( array( 'Breeze_PurgeCache', 'breeze_cache_flush' ) ) ? static function () {
				$result = Breeze_PurgeCache::breeze_cache_flush( true, false, true );
				if ( false === $result || is_wp_error( $result ) ) {
					return $result;
				}
				if ( is_callable( array( 'Breeze_MinificationCache', 'clear_minification' ) ) ) {
					Breeze_MinificationCache::clear_minification( is_multisite() ? get_current_blog_id() : null );
				}
				if ( class_exists( 'Breeze_PurgeVarnish' ) ) {
					$varnish = new Breeze_PurgeVarnish();
					if ( is_callable( array( $varnish, 'purge_cache' ) ) ) {
						return $varnish->purge_cache( home_url( '/?breeze' ) );
					}
				}
				return $result;
			} : null;
			self::purge_adapter( 'breeze', $callback, array(), $report );
		}
		if ( $opts['nginx_helper'] ) {
			$callback = false !== has_action( 'rt_nginx_helper_purge_all' ) ? static function () {
				do_action( 'rt_nginx_helper_purge_all' );
			} : null;
			self::purge_adapter( 'nginx_helper', $callback, array(), $report );
		}
		if ( $opts['kinsta'] ) {
			// purge_complete_caches() also flushes Redis; request only page cache.
			$purger = $GLOBALS['kinsta_cache']->kinsta_cache_purge ?? null;
			self::purge_adapter( 'kinsta', array( $purger, 'purge_complete_site_cache' ), array(), $report );
		}
		if ( $opts['wp_engine'] ) {
			self::purge_adapter( 'wp_engine', array( 'WpeCommon', 'purge_varnish_cache' ), array(), $report );
		}

		if ( $opts['cloudflare'] ) {
			$cf = self::purge_cloudflare();
			if ( null === $cf ) {
				$report['skipped'][] = 'cloudflare';
			} elseif ( true === $cf ) {
				$report['purged'][] = 'cloudflare';
			} else {
				$report['skipped'][] = 'cloudflare';
				self::warn( $report, $cf['code'], $cf['message'], $cf['args'] );
			}
		}

		if ( $cooldown_until > 0 ) {
			self::restore_cooldown( $cooldown_until );
		}

		AI_Site_Connector_Audit_Log::record(
			'cache_purged',
			array(
				'tool'    => AI_Site_Connector_Permissions::TOOL_PURGE_CACHE,
				'status'  => empty( $report['warnings'] ) ? AI_Site_Connector_Audit_Log::STATUS_SUCCESS : AI_Site_Connector_Audit_Log::STATUS_INFO,
				'summary' => sprintf(
					'Cache purge: %d layer(s) purged, %d skipped, %d warning(s).',
					count( $report['purged'] ),
					count( $report['skipped'] ),
					count( $report['warnings'] )
				),
				// The codes only repeat the warnings.
				'meta'    => array_diff_key( $report, array( 'warning_details' => true ) ),
			)
		);

		return $report;
	}

	/**
	 * Add a warning to a purge() report: English text plus its code (R61UX-04).
	 *
	 * @param array  $report  purge() report.
	 * @param string $code    Stable code; admin_warning() words it for wp-admin.
	 * @param string $message English text for REST, MCP, WP-CLI and the audit log.
	 * @param array  $args    Values the message contains, in order.
	 */
	private static function warn( array &$report, $code, $message, array $args = array() ) {
		$report['warnings'][]        = $message;
		$report['warning_details'][] = array(
			'code' => $code,
			'args' => $args,
		);
	}

	/**
	 * Invoke an installed host adapter and retain explicit failures in the report.
	 * Void APIs and action hooks acknowledge dispatch, not edge-cache freshness.
	 */
	private static function purge_adapter( $layer, $callback, $args, &$report ) {
		if ( ! is_callable( $callback ) ) {
			$report['skipped'][] = $layer;
			return;
		}
		try {
			$result = call_user_func_array( $callback, $args );
			if ( false === $result || is_wp_error( $result ) ) {
				throw new \RuntimeException( 'Purge API reported failure.' );
			}
			if ( is_array( $result ) && isset( $result['response']['code'] ) && ( $result['response']['code'] < 200 || $result['response']['code'] >= 300 ) ) {
				throw new \RuntimeException( 'Purge API returned a non-success HTTP status.' );
			}
			$report['purged'][] = $layer;
		} catch ( \Throwable $e ) {
			// Third-party exception messages may contain credentials or paths.
			$report['success']   = false;
			$report['skipped'][] = $layer;
			self::warn( $report, 'layer_failed', $layer . ': purge failed; check the cache provider logs.', array( $layer ) );
		}
	}

	/**
	 * Cloudflare API token and zone ID, constants first (see purge_cloudflare()).
	 *
	 * @return array{0: string, 1: string} Token and zone; '' when unset.
	 */
	private static function cloudflare_credentials() {
		$token = defined( 'AI_SITE_CONNECTOR_CLOUDFLARE_TOKEN' ) && '' !== (string) AI_SITE_CONNECTOR_CLOUDFLARE_TOKEN
			? (string) AI_SITE_CONNECTOR_CLOUDFLARE_TOKEN
			: trim( (string) get_option( 'ai_site_connector_cloudflare_api_token', '' ) );
		$zone  = defined( 'AI_SITE_CONNECTOR_CLOUDFLARE_ZONE_ID' ) && '' !== (string) AI_SITE_CONNECTOR_CLOUDFLARE_ZONE_ID
			? (string) AI_SITE_CONNECTOR_CLOUDFLARE_ZONE_ID
			: trim( (string) get_option( 'ai_site_connector_cloudflare_zone_id', '' ) );
		return array( $token, $zone );
	}

	/**
	 * Are both a Cloudflare API token and zone ID set (R23UX-03)?
	 *
	 * @return bool
	 */
	public static function cloudflare_configured() {
		list( $token, $zone ) = self::cloudflare_credentials();
		return '' !== $token && '' !== $zone;
	}

	/**
	 * Reword a purge() report for the admin button (R23UX-02, R23UX-03, R61UX-04).
	 *
	 * The button cannot set object_global, so the REST advice about it is
	 * not actionable there: the object-cache warnings become neutral notes
	 * in admin words, and an unconfigured Cloudflare gets a note naming the
	 * wp-config.php constants. Every other warning is replaced by a
	 * translated sentence chosen by its code.
	 *
	 * @param array $report purge() result.
	 * @return array Same report plus a notes list, without warning_details.
	 */
	public static function admin_report( array $report ) {
		$notes    = array();
		$warnings = array();
		foreach ( (array) $report['warnings'] as $i => $warning ) {
			$code = (string) ( $report['warning_details'][ $i ]['code'] ?? '' );
			if ( 'object_cache_runtime_only' === $code ) {
				$notes[] = __( 'A persistent object cache (such as Redis or Memcached) is in use, so only the runtime object cache was cleared. Its stored entries were kept because other sites may share that cache; flush it from your host or object-cache plugin if you need to.', 'ai-site-connector' );
			} elseif ( 'object_cache_preserved' === $code ) {
				$notes[] = __( 'A persistent object cache (such as Redis or Memcached) is in use and this WordPress version cannot clear only its runtime part, so the object cache was left as is. Flush it from your host or object-cache plugin if you need to.', 'ai-site-connector' );
			} else {
				$text       = self::admin_warning( $code, (array) ( $report['warning_details'][ $i ]['args'] ?? array() ) );
				$warnings[] = '' !== $text ? $text : $warning;
			}
		}
		if ( in_array( 'cloudflare', (array) $report['skipped'], true ) && ! self::cloudflare_configured() ) {
			$notes[] = AI_Site_Connector_Admin_Diagnostics::cloudflare_setup_message();
		}
		unset( $report['warning_details'] );
		$report['warnings'] = $warnings;
		$report['notes']    = $notes;
		return $report;
	}

	/**
	 * Translated wp-admin sentence for a purge() warning code (R61UX-04).
	 *
	 * @param string $code Code from warning_details.
	 * @param array  $args Its arguments.
	 * @return string '' for an unknown code.
	 */
	private static function admin_warning( $code, array $args ) {
		$first = (string) ( $args[0] ?? '' );
		switch ( $code ) {
			case 'object_cache_failed':
				return __( 'The object cache could not be cleared. Clear it from your host or object-cache plugin.', 'ai-site-connector' );
			case 'object_cache_runtime_failed':
				return __( 'The runtime object cache could not be cleared. Check your object-cache plugin.', 'ai-site-connector' );
			case 'litespeed_no_page_api':
				return __( 'LiteSpeed Cache was not purged: the installed version cannot clear only its page cache. Purge it from the LiteSpeed Cache plugin, or update that plugin and try again.', 'ai-site-connector' );
			case 'elementor_failed':
				/* translators: %s: error message from Elementor. */
				return sprintf( __( 'The Elementor file cache could not be cleared: %s', 'ai-site-connector' ), $first );
			case 'layer_failed':
				/* translators: %s: cache layer name as listed in the report, e.g. wp_rocket. */
				return sprintf( __( '%s: the purge failed. Check the logs of that cache plugin or host.', 'ai-site-connector' ), $first );
			case 'cloudflare_http_error':
				/* translators: %s: connection error message. */
				return sprintf( __( 'Cloudflare could not be reached, so its cache was not purged: %s', 'ai-site-connector' ), $first );
			case 'cloudflare_rejected':
				/* translators: 1: HTTP status code, 2: error details from Cloudflare. */
				return sprintf( __( 'Cloudflare refused the purge (HTTP %1$d): %2$s', 'ai-site-connector' ), (int) $first, (string) ( $args[1] ?? '' ) );
		}
		return '';
	}

	/**
	 * Best-effort Cloudflare zone purge. Returns:
	 *  - null  → no token/zone configured; caller should skip
	 *  - true  → purge accepted by CF API
	 *  - array { code, args, message } → token/zone present but API said no; see warn()
	 *
	 * Both the API token and the zone ID can be supplied via wp-config.php
	 * constants (`AI_SITE_CONNECTOR_CLOUDFLARE_TOKEN`,
	 * `AI_SITE_CONNECTOR_CLOUDFLARE_ZONE_ID`) which override the plugin
	 * options. Constant-first keeps the secret out of wp_options, which is
	 * the preferred posture for backups, dumps, and SQLi blast radius.
	 */
	private static function purge_cloudflare() {
		list( $token, $zone ) = self::cloudflare_credentials();
		if ( '' === $token || '' === $zone ) {
			return null;
		}

		$res = wp_remote_post(
			'https://api.cloudflare.com/client/v4/zones/' . rawurlencode( $zone ) . '/purge_cache',
			array(
				'timeout' => 12,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( array( 'purge_everything' => true ) ),
			)
		);

		if ( is_wp_error( $res ) ) {
			return array(
				'code'    => 'cloudflare_http_error',
				'args'    => array( $res->get_error_message() ),
				'message' => 'Cloudflare purge HTTP error: ' . $res->get_error_message(),
			);
		}
		$code = wp_remote_retrieve_response_code( $res );
		if ( $code >= 200 && $code < 300 ) {
			return true;
		}
		$body = wp_remote_retrieve_body( $res );
		$decoded = json_decode( (string) $body, true );
		$msg = is_array( $decoded ) && ! empty( $decoded['errors'] )
			? wp_json_encode( $decoded['errors'] )
			: substr( (string) $body, 0, 200 );
		return array(
			'code'    => 'cloudflare_rejected',
			'args'    => array( (int) $code, $msg ),
			'message' => sprintf( 'Cloudflare purge rejected (HTTP %d): %s', (int) $code, $msg ),
		);
	}

	public static function handle_admin_purge() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_purge_cache', AI_Site_Connector_Admin_Page::NONCE_FIELD );

		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_PURGE_CACHE );
		if ( is_wp_error( $check ) ) {
			// R23UX-01: say which setting blocks the admin, not the AI-facing message.
			$data    = $check->get_error_data();
			$message = is_array( $data ) && isset( $data['reason'] ) ? AI_Site_Connector_Admin_Diagnostics::purge_blocked_message( (string) $data['reason'] ) : '';
			AI_Site_Connector_Admin_Page::flash_public( '' !== $message ? $message : $check->get_error_message(), 'error' );
			AI_Site_Connector_Admin_Page::redirect_back_public( 'diagnostics' );
		}

		$report = self::admin_report( self::purge() );
		AI_Site_Connector_Admin_Page::flash_public(
			sprintf(
				/* translators: 1: count purged, 2: count skipped, 3: count warnings. The plural form follows the warning count. */
				_n( 'Cache purge complete: %1$d purged, %2$d skipped, %3$d warning.', 'Cache purge complete: %1$d purged, %2$d skipped, %3$d warnings.', count( $report['warnings'] ), 'ai-site-connector' ),
				count( $report['purged'] ),
				count( $report['skipped'] ),
				count( $report['warnings'] )
			),
			// Partial purge: a warning, not a hard error (UX-20).
			empty( $report['warnings'] ) ? 'success' : 'warning',
			array( 'cache_report' => $report )
		);
		AI_Site_Connector_Admin_Page::redirect_back_public( 'diagnostics' );
	}
}
