<?php
/**
 * In-memory $wpdb for the rate limiter's option-row counters (R5SEC-18).
 * It understands exactly the statements AI_Site_Connector_Rate_Limiter
 * runs. Each statement is atomic, like a single SQL statement; the
 * $before_update and $after_update hooks run just before / after the next
 * UPDATE so a test can interleave a second, concurrent request there.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

class Rate_Limit_Fake_WPDB {

	/** @var string */
	public $options = 'wp_options';

	/** @var array<string,string> option_name => option_value, in insert order. */
	public $rows = array();

	/** @var string[] Statement kinds run, in order. */
	public $log = array();

	/** @var callable|null Runs once, before the next UPDATE. */
	public $before_update = null;

	/** @var callable|null Runs once, after the next UPDATE. */
	public $after_update = null;

	public function prepare( $sql, ...$args ) {
		return array( $sql, $args );
	}

	public function esc_like( $text ) {
		return addcslashes( $text, '_%\\' );
	}

	public function query( $prepared ) {
		list( $sql, $args ) = $prepared;
		if ( 0 === strpos( $sql, 'INSERT IGNORE INTO wp_options' ) ) {
			$this->log[] = 'insert';
			if ( isset( $this->rows[ $args[0] ] ) ) {
				return 0;
			}
			$this->rows[ $args[0] ] = (string) $args[1];
			return 1;
		}
		if ( 0 === strpos( $sql, 'UPDATE wp_options SET option_value = ' ) ) {
			if ( $this->before_update ) {
				$hook                = $this->before_update;
				$this->before_update = null;
				$hook();
			}
			$this->log[] = 'update';
			$result      = $this->update( $sql, $args );
			if ( $this->after_update ) {
				$hook               = $this->after_update;
				$this->after_update = null;
				$hook();
			}
			return $result;
		}
		if ( 0 === strpos( $sql, 'DELETE FROM wp_options WHERE option_name LIKE %s AND option_name < %s' ) ) {
			$this->log[] = 'sweep';
			$prefix      = stripslashes( substr( $args[0], 0, -1 ) );
			$deleted     = 0;
			foreach ( array_keys( $this->rows ) as $name ) {
				if ( 0 === strpos( $name, $prefix ) && strcmp( $name, $args[1] ) < 0 ) {
					unset( $this->rows[ $name ] );
					++$deleted;
				}
			}
			return $deleted;
		}
		throw new \RuntimeException( 'Unexpected query: ' . $sql ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test double.
	}

	public function get_var( $prepared ) {
		list( $sql, $args ) = $prepared;
		if ( 0 === strpos( $sql, 'SELECT option_value FROM wp_options WHERE option_name = %s' ) ) {
			return isset( $this->rows[ $args[0] ] ) ? $this->rows[ $args[0] ] : null;
		}
		throw new \RuntimeException( 'Unexpected get_var: ' . $sql ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test double.
	}

	/** Compare-and-swap SET value WHERE value = old, or the plain increment. */
	private function update( $sql, $args ) {
		if ( false !== strpos( $sql, 'SET option_value = %s WHERE option_name = %s AND option_value = %s' ) ) {
			if ( ! isset( $this->rows[ $args[1] ] ) || $this->rows[ $args[1] ] !== (string) $args[2] ) {
				return 0;
			}
			$this->rows[ $args[1] ] = (string) $args[0];
			return 1;
		}
		if ( false !== strpos( $sql, 'SET option_value = option_value + %d WHERE option_name = %s' ) ) {
			if ( ! isset( $this->rows[ $args[1] ] ) ) {
				return 0;
			}
			$this->rows[ $args[1] ] = (string) ( (int) $this->rows[ $args[1] ] + (int) $args[0] );
			return 1;
		}
		throw new \RuntimeException( 'Unexpected update: ' . $sql ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test double.
	}
}
