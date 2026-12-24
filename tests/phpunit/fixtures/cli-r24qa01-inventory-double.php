<?php
/**
 * R24QA-01: AI_Site_Connector_CLI subclass whose content-inventory pages
 * come from Service_Calls instead of a WordPress query. Loaded after
 * includes/class-wp-cli.php, in a separate process.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

/** Feeds queued pages to content_inventory(). */
class Cli_Inventory_Pages_R24 extends \AI_Site_Connector_CLI {
	protected static function content_inventory_page( array $query ) {
		return Service_Calls::call( 'Content_Inventory::query', array( $query ) );
	}
}
