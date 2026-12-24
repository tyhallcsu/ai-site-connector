<?php
/**
 * API Explorer tab: the route list with an in-page Try it console.
 *
 * Tab renderer of AI_Site_Connector_Admin_Page (QAL-11). The facade keeps
 * a delegating wrapper for every public method; shared helpers (nonce
 * fields, flash notices, tab URLs) stay on the facade.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Admin_API {

	public static function render_api_explorer() {
		$routes = AI_Site_Connector_API_Explorer::discoverable_routes();
		?>
		<div class="asc-card">
			<h2><?php esc_html_e( 'REST API Explorer', 'ai-site-connector' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Browse the REST routes most relevant to AI tools and "Try it" inline. Requests are dispatched in-process via rest_do_request() — no HTTP loopback, so WAF / SSL / Authorization-stripping issues never apply here.', 'ai-site-connector' ); ?>
			</p>
			<p class="description"><?php esc_html_e( 'GET is selected by default. Any other method runs a real action and asks you to confirm first.', 'ai-site-connector' ); ?></p>
			<div class="notice notice-info inline asc-admin-perspective">
				<p>
					<strong><?php esc_html_e( 'Try it runs as your administrator account, not as the AI user.', 'ai-site-connector' ); ?></strong>
					<?php esc_html_e( 'A response here does not mean an AI credential gets the same result: its role, route scopes, IP allowlist and expiry still apply.', 'ai-site-connector' ); ?>
					<a href="<?php echo esc_url( AI_Site_Connector_Admin_Page::tab_url( 'credentials' ) . '#asc-access-preview' ); ?>"><?php esc_html_e( 'Check an AI credential in Effective access preview', 'ai-site-connector' ); ?></a>
				</p>
			</div>
			<table class="widefat striped asc-explorer-table">
				<thead>
					<tr>
						<th class="asc-col-namespace"><?php esc_html_e( 'Namespace', 'ai-site-connector' ); ?></th>
						<th class="asc-col-methods"><?php esc_html_e( 'Methods', 'ai-site-connector' ); ?></th>
						<th><?php esc_html_e( 'Route', 'ai-site-connector' ); ?></th>
						<th class="asc-col-action"><?php esc_html_e( 'Action', 'ai-site-connector' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $routes as $row ) : ?>
						<tr class="asc-explorer-row" data-route="<?php echo esc_attr( $row['route'] ); ?>" data-methods="<?php echo esc_attr( implode( ',', $row['methods'] ) ); ?>">
							<td><span class="asc-badge <?php echo 'ai-site-connector' === $row['namespace'] ? 'asc-ok' : ''; ?>"><?php echo esc_html( $row['namespace'] ); ?></span></td>
							<td><code><?php echo esc_html( implode( ' ', $row['methods'] ) ); ?></code></td>
							<td><code><?php echo esc_html( $row['route'] ); ?></code><?php if ( ! empty( $row['description'] ) ) : ?><br><span class="description"><?php echo esc_html( $row['description'] ); ?></span><?php endif; ?></td>
							<td class="asc-try-cell">
								<?php
								// GET first and preselected: a write method is never the default (UX-04).
								$try_methods = array_values( array_intersect( AI_Site_Connector_API_Explorer::METHODS, $row['methods'] ) );
								?>
								<?php if ( $try_methods ) : ?>
									<?php // R15UX-04: these controls need admin.js, which un-hides them. ?>
									<span class="asc-try-controls" data-asc-js-only hidden>
									<?php foreach ( AI_Site_Connector_API_Explorer::route_params( $row['route'] ) as $param ) : ?>
										<input type="text" class="small-text asc-try-param" data-param="<?php echo esc_attr( $param ); ?>" placeholder="<?php echo esc_attr( $param ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: 1: path parameter name, 2: REST route. */ __( 'Path parameter %1$s for %2$s', 'ai-site-connector' ), $param, $row['route'] ) ); ?>" />
									<?php endforeach; ?>
									<select class="asc-try-method" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: REST route. */ __( 'HTTP method for %s', 'ai-site-connector' ), $row['route'] ) ); ?>">
										<?php foreach ( $try_methods as $m ) : ?>
											<option value="<?php echo esc_attr( $m ); ?>"><?php echo esc_html( $m ); ?></option>
										<?php endforeach; ?>
									</select>
									<button type="button" class="button button-secondary asc-try-it" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: REST route. */ __( 'Try it: %s', 'ai-site-connector' ), $row['route'] ) ); ?>"><?php esc_html_e( 'Try it', 'ai-site-connector' ); ?></button>
									</span>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<noscript>
				<p class="description asc-try-noscript"><?php esc_html_e( 'Try it needs JavaScript. Turn on JavaScript, or allow scripts on this page, to send test requests from here.', 'ai-site-connector' ); ?></p>
			</noscript>
			<div class="asc-try-fields" data-asc-js-only hidden>
			<p>
				<label for="asc-try-query"><strong><?php esc_html_e( 'Query arguments (optional)', 'ai-site-connector' ); ?></strong></label><br />
				<input type="text" id="asc-try-query" class="large-text code" aria-describedby="asc-try-query-desc" placeholder="per_page=5&amp;search=hello&amp;status=draft" />
				<span class="description" id="asc-try-query-desc"><?php esc_html_e( 'Sent with every Try it as the query string, for example to page, search or filter a list. Only the route path is checked against the explorer allowlist.', 'ai-site-connector' ); ?></span>
			</p>
			<p>
				<label for="asc-try-body"><strong><?php esc_html_e( 'JSON body for POST, PUT, PATCH and DELETE (optional)', 'ai-site-connector' ); ?></strong></label><br />
				<textarea id="asc-try-body" class="large-text code" aria-describedby="asc-try-body-desc" rows="4" placeholder="{&quot;dry_run&quot;: true}"></textarea>
				<span class="description" id="asc-try-body-desc"><?php esc_html_e( 'Sent with any non-GET Try it. It must be a JSON object: an invalid body is refused and nothing is sent. Routes with path parameters such as (?P<id>…) need a value in the box next to Try it.', 'ai-site-connector' ); ?></span>
			</p>
			</div>
			<p id="asc-try-it-status" class="screen-reader-text" role="status" aria-live="polite"></p>
			<div id="asc-try-it-result" class="asc-try-it-result" role="region" tabindex="-1" aria-labelledby="asc-try-it-heading" aria-describedby="asc-try-it-meta" hidden>
				<h3 id="asc-try-it-heading"><?php esc_html_e( 'Response', 'ai-site-connector' ); ?></h3>
				<p class="description"><span id="asc-try-it-meta"></span></p>
				<pre class="asc-codeblock" id="asc-try-it-body" tabindex="0" role="group" aria-labelledby="asc-try-it-heading"></pre>
			</div>
		</div>
		<?php
	}
}
