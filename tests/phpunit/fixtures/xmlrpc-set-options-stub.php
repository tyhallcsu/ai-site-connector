<?php
/**
 * Minimal stand-ins for core's IXR_Error and wp_xmlrpc_server, enough to
 * run wp.setOptions the way core does (R45SEC-01): sign the caller in,
 * then pass each option the caller may write through pre_update_option.
 *
 * @package AI_Site_Connector_Tests
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, PEAR.NamingConventions.ValidClassName, Squiz.Commenting, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- mirrors core class and method names.

if ( ! class_exists( 'IXR_Error' ) ) {
	class IXR_Error {
		public $code;
		public $message;
		public function __construct( $code, $message ) {
			$this->code    = $code;
			$this->message = $message;
		}
	}
}

if ( ! class_exists( 'wp_xmlrpc_server' ) ) {
	class wp_xmlrpc_server {
		/** @var array Core's blog_options subset. */
		public $blog_options = array(
			'software_version'   => array( 'readonly' => true, 'value' => '7.2' ),
			'blog_url'           => array( 'readonly' => true, 'option' => 'siteurl' ),
			'blog_title'         => array( 'readonly' => false, 'option' => 'blogname' ),
			'blog_tagline'       => array( 'readonly' => false, 'option' => 'blogdescription' ),
			'users_can_register' => array( 'readonly' => false, 'option' => 'users_can_register' ),
			'thumbnail_size_w'   => array( 'readonly' => false, 'option' => 'thumbnail_size_w' ),
		);
		/** @var callable|null Signs the caller in, as login() would. */
		public $sign_in = null;
		/** @var array Option writes that went through, name => value. */
		public $written = array();
		/** @var int wp_setOptions() runs. */
		public $calls = 0;

		/** Pass a write through the test's pre_update_option callback, as update_option() would. */
		public function write( $option, $value ) {
			$old  = 'old-' . $option;
			$hook = isset( $GLOBALS['asc_ut_pre_update_option'] ) ? $GLOBALS['asc_ut_pre_update_option'] : null;
			$new  = is_callable( $hook ) ? call_user_func( $hook, $value, $option, $old ) : $value;
			if ( $new !== $old ) {
				$this->written[ $option ] = $new;
			}
		}

		public function wp_setOptions( $args ) {
			++$this->calls;
			// Signing in may write options of its own (a rate-limit transient).
			$this->write( '_transient_asc_ut_signin', 1 );
			if ( is_callable( $this->sign_in ) ) {
				call_user_func( $this->sign_in );
			}
			$names = array();
			foreach ( (array) $args[3] as $name => $value ) {
				$names[] = $name;
				if ( ! array_key_exists( $name, $this->blog_options ) || $this->blog_options[ $name ]['readonly'] ) {
					continue;
				}
				$this->write( $this->blog_options[ $name ]['option'], $value );
			}
			return array( 'core-result' => $names );
		}
	}
}
