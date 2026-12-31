<?php
/**
 * WP-CLI and service doubles for unit tests of AI_Site_Connector_CLI
 * (QA-17). Tests alias these to the real class names in a separate
 * process, then require includes/class-wp-cli.php.
 *
 * Every service double records its calls in Service_Calls::$calls as
 * array( 'Class::method', args ) and returns the next queued value for
 * that method (Service_Calls::$returns['Class::method'] = array( ... )),
 * or an empty array when none is queued.
 *
 * @package AI_Site_Connector_Tests
 */

namespace WP_CLI\Utils {
	if ( ! function_exists( __NAMESPACE__ . '\format_items' ) ) {
		function format_items( $format, $items, $fields ) {
			\AISiteConnector\Tests\Cli_Double::$items[] = array(
				'format' => $format,
				'items'  => $items,
				'fields' => $fields,
			);
		}
	}
	if ( ! function_exists( __NAMESPACE__ . '\get_flag_value' ) ) {
		function get_flag_value( $assoc_args, $flag, $default = null ) {
			return isset( $assoc_args[ $flag ] ) ? $assoc_args[ $flag ] : $default;
		}
	}
}

namespace AISiteConnector\Tests {

	/** WP_CLI::error()/halt() end the command: the double throws instead of exiting PHPUnit. */
	class Cli_Exit extends \RuntimeException {
		/** @var int */
		public $exit_code = 1;
	}

	/** Stand-in for the WP_CLI class; records everything printed. */
	class Cli_Double {
		public static $lines    = array();
		public static $logs     = array();
		public static $warnings = array();
		public static $success  = array();
		public static $printed  = array();
		public static $items    = array();
		public static $confirms = array();

		public static function error( $message ) {
			throw new Cli_Exit( (string) $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test double keeps the CLI error text.
		}

		public static function halt( $code ) {
			$e            = new Cli_Exit( 'halt' );
			$e->exit_code = (int) $code;
			throw $e;
		}

		public static function line( $message = '' ) {
			self::$lines[] = (string) $message;
		}

		public static function log( $message ) {
			self::$logs[] = (string) $message;
		}

		public static function warning( $message ) {
			self::$warnings[] = (string) $message;
		}

		public static function success( $message ) {
			self::$success[] = (string) $message;
		}

		/** WP_CLI::confirm() double: records the prompt and always continues. */
		public static function confirm( $question, $assoc_args = array() ) {
			self::$confirms[] = $question;
		}

		public static function print_value( $value, $assoc_args = array() ) {
			self::$printed[] = array(
				'value'  => $value,
				'format' => isset( $assoc_args['format'] ) ? $assoc_args['format'] : '',
			);
		}

		/** Last JSON document printed with WP_CLI::line(). */
		public static function last_json() {
			return json_decode( (string) end( self::$lines ), true );
		}
	}

	/** Shared call log and queued return values for the service doubles. */
	class Service_Calls {
		public static $calls   = array();
		public static $returns = array();

		public static function call( $name, array $args ) {
			self::$calls[] = array( $name, $args );
			if ( ! empty( self::$returns[ $name ] ) ) {
				return array_shift( self::$returns[ $name ] );
			}
			return array();
		}

		/** Arguments of every call to $name, in order. */
		public static function args_of( $name ) {
			$out = array();
			foreach ( self::$calls as $call ) {
				if ( $call[0] === $name ) {
					$out[] = $call[1];
				}
			}
			return $out;
		}
	}

	class Permissions_Double {
		const TOOL_PURGE_CACHE      = 'purge_cache';
		const TOOL_UPLOAD_MEDIA     = 'upload_media';
		const TOOL_EXPORT_MANIFEST  = 'export_manifest';
		const TOOL_VIEW_DIAGNOSTICS = 'view_diagnostics';
		const TOOL_READ_CONTENT     = 'read_content';

		/** @var array<string, \WP_Error> Tool slug => refusal. */
		public static $deny = array();

		public static function require_permission( $tool ) {
			Service_Calls::$calls[] = array( 'Permissions::require_permission', array( $tool ) );
			return isset( self::$deny[ $tool ] ) ? self::$deny[ $tool ] : true;
		}
	}

	class Cache_Double {
		public static function purge( $opts = array() ) {
			return Service_Calls::call( 'Cache::purge', array( $opts ) );
		}
	}

	class Media_Double {
		public static function sideload( $args ) {
			return Service_Calls::call( 'Media::sideload', array( $args ) );
		}

		public static function update_metadata( $args ) {
			return Service_Calls::call( 'Media::update_metadata', array( $args ) );
		}
	}

	class Export_Double {
		public static function recent_changes( $args = array() ) {
			return Service_Calls::call( 'Export::recent_changes', array( $args ) );
		}
	}

	class Diagnostics_Double {
		public static function generate() {
			return Service_Calls::call( 'Diagnostics::generate', array() );
		}

		public static function redirects( $args = array() ) {
			return Service_Calls::call( 'Diagnostics::redirects', array( $args ) );
		}
	}

	class Content_Update_Double {
		public static function update( $post_id, array $changes, $args = array() ) {
			return Service_Calls::call( 'Content_Update::update', array( $post_id, $changes, $args ) );
		}

		public static function rollback( $post_id, $snapshot_id, $dry_run = true ) {
			return Service_Calls::call( 'Content_Update::rollback', array( $post_id, $snapshot_id, $dry_run ) );
		}

		public static function snapshots( $post_id ) {
			return Service_Calls::call( 'Content_Update::snapshots', array( $post_id ) );
		}

		public static function snapshot_usage() {
			return Service_Calls::call( 'Content_Update::snapshot_usage', array() );
		}

		public static function discard_stuck_snapshot( $snapshot_id ) {
			return Service_Calls::call( 'Content_Update::discard_stuck_snapshot', array( $snapshot_id ) );
		}
	}

	class Content_Trash_Double {
		public static function run( $post_id, $action, $dry_run = true ) {
			return Service_Calls::call( 'Content_Trash::run', array( $post_id, $action, $dry_run ) );
		}
	}

	class Search_Replace_Double {
		const DEFAULT_LIMIT = 20;

		public static function run( array $args ) {
			return Service_Calls::call( 'Search_Replace::run', array( $args ) );
		}
	}

	class Redirects_Double {
		public static function create( array $args ) {
			return Service_Calls::call( 'Redirects::create', array( $args ) );
		}

		public static function delete( array $args ) {
			return Service_Calls::call( 'Redirects::delete', array( $args ) );
		}
	}

	class Taxonomies_Double {
		const DEFAULT_LIMIT = 100;

		public static function list_taxonomies( $args = array() ) {
			return Service_Calls::call( 'Taxonomies::list_taxonomies', array( $args ) );
		}

		public static function list_terms( $args = array() ) {
			return Service_Calls::call( 'Taxonomies::list_terms', array( $args ) );
		}
	}

	class Url_Resolver_Double {
		public static function resolve( $url ) {
			return Service_Calls::call( 'URL_Resolver::resolve', array( $url ) );
		}
	}

	class Admin_App_Passwords_Double {
		public static function refresh_stale_mcp_preset_passwords( $dry_run = true ) {
			return Service_Calls::call( 'Admin_App_Passwords::refresh_stale_mcp_preset_passwords', array( $dry_run ) );
		}
	}

	class Application_Passwords_Double {
		public static function suggested_name() {
			return 'TEST_FAKE_NAME';
		}

		public static function create_for_user( $user_id, $name ) {
			return Service_Calls::call( 'Application_Passwords::create_for_user', array( $user_id, $name ) );
		}

		public static function rotate( $user_id, $uuid, $new_name = null ) {
			return Service_Calls::call( 'Application_Passwords::rotate', array( $user_id, $uuid, $new_name ) );
		}

		/** R25QA-01: true unless a test queues a WP_Error. */
		public static function ensure_extras_saved( $user_id, $uuid, array $requested, $site_lock = null ) {
			$res = Service_Calls::call( 'Application_Passwords::ensure_extras_saved', array( $user_id, $uuid, $requested, $site_lock ) );
			return array() === $res ? true : $res;
		}
	}
}
