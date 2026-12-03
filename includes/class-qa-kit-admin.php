<?php
/**
 * Tools > QA Kit: prompt library and ACF audit.
 */

defined( 'ABSPATH' ) || exit;

class QA_Kit_Admin {

	const SLUG = 'qa-kit';

	/**
	 * Bookmark that opens the QA Kit panel on any site. It loads the toolbar from the
	 * latest GitHub release through jsDelivr. The hour number in the query string makes
	 * browsers fetch it again each hour instead of keeping it for a week, so a release
	 * reaches everyone within the hour. It alerts when the script is blocked, and when it
	 * loads but does not start (an error, or an old copy that only runs in WordPress).
	 * Keep the copy in README.md the same.
	 */
	const BOOKMARKLET = "javascript:(function(){if(window.qaKit){qaKit.toggle();return}var s=document.createElement('script');s.src='https://cdn.jsdelivr.net/gh/TrueMarket/qa-kit/assets/js/toolbar.js?h='+Math.floor(Date.now()/36e5);s.onload=function(){window.qaKit||alert('QA Kit loaded but did not start. Try again in an hour, or check the browser console for errors.')};s.onerror=function(){alert('QA Kit could not load on this page. The site probably blocks scripts from other domains.')};document.body.appendChild(s)})()";

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( QA_KIT_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function menu() {
		add_management_page( 'QA Kit', 'QA Kit', qa_kit_capability(), self::SLUG, array( __CLASS__, 'render' ) );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'tools.php?page=' . self::SLUG ) ) . '">Prompt library</a>' );
		return $links;
	}

	public static function assets( $hook ) {
		if ( 'tools_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'qa-kit-admin', QA_KIT_URL . 'assets/css/admin.css', array(), QA_KIT_VERSION );
		wp_enqueue_script( 'qa-kit-admin', QA_KIT_URL . 'assets/js/admin.js', array(), QA_KIT_VERSION, true );
	}

	public static function render() {
		if ( ! current_user_can( qa_kit_capability() ) ) {
			return;
		}
		$prompts   = QA_Kit_Prompts::all();
		$run_audit = isset( $_GET['qa_kit_audit'] ) && check_admin_referer( 'qa_kit_audit' ); // phpcs:ignore WordPress.Security.NonceVerification
		$audit_url = wp_nonce_url( admin_url( 'tools.php?page=' . self::SLUG . '&qa_kit_audit=1#acf-audit' ), 'qa_kit_audit' );
		?>
		<div class="wrap qa-kit">
			<h1>QA Kit</h1>
			<p class="qa-kit-lead">
				Front-end checks run from the <strong>QA Kit</strong> menu in the admin bar on any page of the site, and on other sites with the <a href="#bookmarklet">bookmarklet</a>.
				This page holds the prompt library for code-level QA with an AI agent, plus an ACF audit, a Flexible layout test page and a site structure check.
				Environment: <code><?php echo esc_html( wp_get_environment_type() ); ?></code>.
				Remove this plugin before launch.
			</p>

			<h2>How to use the prompts</h2>
			<ol class="qa-kit-steps">
				<li><strong>AI agent in the repo (best):</strong> open the project in your IDE and ask Claude code to: <code>Read wp-content/plugins/qa-kit/prompts/acf.md and run it</code>.</li>
				<li><strong>Chat:</strong> click <em>Copy prompt</em>, paste into the chat, then attach or paste the template files it asks for.</li>
				<li><strong>Page findings:</strong> on any front-end page, use <em>QA Kit &gt; Copy full report for AI</em> and paste that report alongside the code. To share one check only, open its tab in the QA Kit panel and click <em>Copy for AI</em>.</li>
			</ol>

			<h2>Prompt library</h2>
			<p class="description">
				Bundled prompts live in <code><?php echo esc_html( QA_Kit_Context::relative_path( QA_KIT_DIR . 'prompts' ) ); ?></code>.
				Add project-specific prompts (or override a bundled one by file name) in a <code>qa-prompts</code> folder in the theme.
			</p>
			<div class="qa-kit-prompts">
				<?php foreach ( $prompts as $prompt ) : ?>
					<article class="qa-kit-card">
						<h3><?php echo esc_html( $prompt['title'] ); ?></h3>
						<?php if ( $prompt['description'] ) : ?>
							<p><?php echo esc_html( $prompt['description'] ); ?></p>
						<?php endif; ?>
						<p class="qa-kit-meta"><code><?php echo esc_html( $prompt['slug'] ); ?>.md</code></p>
						<div class="qa-kit-actions">
							<button type="button" class="button button-primary" data-copy="#qa-kit-prompt-<?php echo esc_attr( $prompt['slug'] ); ?>">Copy prompt</button>
						</div>
						<details>
							<summary>Preview</summary>
							<textarea readonly rows="14" id="qa-kit-prompt-<?php echo esc_attr( $prompt['slug'] ); ?>"><?php echo esc_textarea( $prompt['body'] ); ?></textarea>
						</details>
					</article>
				<?php endforeach; ?>
				<?php if ( ! $prompts ) : ?>
					<p>No prompts found.</p>
				<?php endif; ?>
			</div>

			<h2 id="acf-audit">ACF wiring audit</h2>
			<p class="description">
				Compares every registered ACF field with <code>get_field()</code>, <code>the_field()</code>, <code>have_rows()</code> and similar calls in the theme.
				Add plugin folders with the <code>qa_kit_scan_paths</code> filter.
			</p>
			<?php
			if ( $run_audit ) {
				self::render_audit( QA_Kit_ACF_Audit::run() );
			} else {
				echo '<p><a class="button button-primary" href="' . esc_url( $audit_url ) . '">Run ACF audit</a></p>';
			}
			?>

			<h2 id="test-page">Flexible layout test page</h2>
			<p class="description">
				Builds a private page on the theme's Flexible layout template with a section for every block, block option and section option, read from the template's ACF field group.
				Options change one at a time from a baseline, so every choice appears at least once. Open the page and run the QA Kit checks to test them all at once.
			</p>
			<?php self::render_test_page(); ?>

			<h2 id="site-structure">Site structure check</h2>
			<p class="description">
				Compares the Site Structure Proposal (SSP) with the pages, menus, post types, terms and page templates on this site, and lists anything that looks missed.
				In Google Sheets, use <em>File &gt; Download &gt; Comma-separated values</em> on the SSP tab, or select all its cells and paste them below.
			</p>
			<?php self::render_site_structure(); ?>

			<h2 id="bookmarklet">Bookmarklet for other sites</h2>
			<p class="description">
				Runs the front-end checks on any site, WordPress or not, without installing anything on it: live sites, sites built with Webflow, Shopify or Squarespace, or a prospect's site.
				Drag the button to your bookmarks bar, open the site, and click the bookmark. Click it again to hide the panel.
			</p>
			<p><a class="button qa-kit-bookmarklet" href="<?php echo esc_attr( self::BOOKMARKLET ); ?>">QA Kit</a></p>
			<p class="description">
				It has no ACF check, and it only catches JS errors from the moment it opens. It always loads the latest GitHub release, so there is nothing to update.
				Some sites block scripts from other domains, and it does not load on those.
			</p>
		</div>
		<?php
	}

	private static function render_site_structure() {
		$notice = QA_Kit_Site_Structure::pull_notice();
		if ( $notice ) {
			echo '<div class="notice notice-' . esc_attr( $notice['type'] ) . ' inline"><p>' . esc_html( $notice['message'] ) . '</p></div>';
		}
		$data = QA_Kit_Site_Structure::stored();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" class="qa-kit-ssp-upload">
			<input type="hidden" name="action" value="<?php echo esc_attr( QA_Kit_Site_Structure::ACTION ); ?>">
			<?php wp_nonce_field( QA_Kit_Site_Structure::ACTION ); ?>
			<p><input type="file" name="qa_kit_ssp" accept=".csv,.tsv,.txt,text/csv,text/tab-separated-values"></p>
			<details>
				<summary>Or paste the sheet's cells</summary>
				<textarea name="qa_kit_ssp_text" rows="6" placeholder="In the sheet, select all cells (Ctrl+A or Cmd+A), copy, and paste here."></textarea>
			</details>
			<p class="qa-kit-actions">
				<button type="submit" name="qa_kit_do" value="upload" class="button button-primary"><?php echo $data ? 'Upload a new version' : 'Upload and compare'; ?></button>
				<?php if ( $data ) : ?>
					<button type="submit" name="qa_kit_do" value="remove" class="button button-link-delete" data-confirm="Remove the Site Structure Proposal and its reviewed marks?">Remove SSP</button>
				<?php endif; ?>
			</p>
		</form>
		<?php
		if ( ! $data ) {
			return;
		}

		$report = QA_Kit_Site_Structure::run( $data );
		$s      = $report['summary'];
		?>
		<p>
			Comparing <strong><?php echo esc_html( $report['file'] ); ?></strong>,
			uploaded <?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $report['uploaded'] ) ); ?>
			(<?php echo (int) count( $report['rows'] ); ?> rows). Rows marked as reviewed stay reviewed when you upload a new version.
		</p>
		<ul class="qa-kit-summary">
			<li class="missing"><strong><?php echo (int) $s['missing']; ?></strong> missing</li>
			<li class="unused"><strong><?php echo (int) $s['check']; ?></strong> to check</li>
			<li class="mentioned"><strong><?php echo (int) $s['manual']; ?></strong> to verify by hand</li>
			<li class="used"><strong><?php echo (int) $s['found']; ?></strong> found</li>
			<li><strong><?php echo (int) $s['reviewed']; ?></strong> reviewed</li>
			<li><strong><?php echo (int) $s['skipped']; ?></strong> out of scope</li>
		</ul>
		<?php foreach ( $report['notes'] as $note ) : ?>
			<div class="notice notice-info inline"><p><?php echo esc_html( $note ); ?></p></div>
		<?php endforeach; ?>

		<?php if ( $report['editors'] ) : ?>
			<h3>Page editors</h3>
			<table class="widefat striped qa-kit-ssp-editors">
				<thead><tr><th>Page editor</th><th>SSP rows</th><th>On the site</th></tr></thead>
				<tbody>
				<?php foreach ( $report['editors'] as $editor ) : ?>
					<tr>
						<td><?php echo esc_html( $editor['editor'] ); ?></td>
						<td><?php echo (int) $editor['rows']; ?></td>
						<td>
							<?php if ( null !== $editor['ok'] ) : ?>
								<span class="qa-kit-pill <?php echo $editor['ok'] ? 'found' : 'check'; ?>"><?php echo $editor['ok'] ? 'OK' : 'Check'; ?></span>
							<?php endif; ?>
							<?php echo esc_html( $editor['text'] ); ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<h3>Check it in the code</h3>
		<p class="description">
			This check reads the database and the home page. To confirm what it flagged, and to check each page's sections, features and templates against the theme code,
			open the project in your IDE, paste this prompt into Claude Code (or another AI agent) and let it work through the code.
			It holds the review instructions, where the theme lives, and every finding below.
		</p>
		<p><button type="button" class="button button-primary" data-copy="#qa-kit-ssp-prompt">Copy prompt for AI agent</button></p>
		<textarea hidden id="qa-kit-ssp-prompt"><?php echo esc_textarea( QA_Kit_Site_Structure::prompt( $report ) ); ?></textarea>

		<h3>SSP rows</h3>
		<p>
			<label><input type="checkbox" id="qa-kit-ssp-show-all"> Show found, reviewed and out-of-scope rows</label>
		</p>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( QA_Kit_Site_Structure::ACTION ); ?>">
			<input type="hidden" name="qa_kit_do" value="review">
			<?php wp_nonce_field( QA_Kit_Site_Structure::ACTION ); ?>
			<table class="widefat qa-kit-ssp">
				<thead><tr><th class="qa-kit-ssp-review" title="Reviewed: hide this row from the list of things to fix">Reviewed</th><th>Status</th><th>SSP row</th><th>On the site</th><th>Notes</th></tr></thead>
				<tbody>
				<?php
				$section = '';
				foreach ( $report['rows'] as $row ) {
					if ( 'duplicate' === $row['status'] ) {
						continue;
					}
					if ( $row['item']['section'] !== $section ) {
						$section = $row['item']['section'];
						echo '<tr class="qa-kit-ssp-section"><th colspan="5">' . esc_html( QA_Kit_Site_Structure::SECTION_LABELS[ $section ] ) . '</th></tr>';
					}
					self::render_site_structure_row( $row );
				}
				?>
				</tbody>
			</table>
			<p><button type="submit" class="button">Save reviewed rows</button></p>
		</form>

		<?php if ( $report['unlisted'] ) : ?>
			<details class="qa-kit-ssp-unlisted">
				<summary><?php echo esc_html( sprintf( '%d published pages are not in the SSP', count( $report['unlisted'] ) ) ); ?></summary>
				<ul>
					<?php foreach ( $report['unlisted'] as $page ) : ?>
						<li>
							<?php self::render_link( $page['label'], $page['edit'] ); ?>
							<?php if ( $page['view'] ) : ?>
								&middot; <a href="<?php echo esc_url( $page['view'] ); ?>">View</a>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			</details>
			<?php
		endif;
	}

	private static function render_site_structure_row( $row ) {
		$item   = $row['item'];
		$status = $row['status'];
		$match  = $row['match'];
		$review = in_array( $status, array( 'missing', 'check', 'manual', 'reviewed' ), true );
		$labels = QA_Kit_Site_Structure::STATUSES;
		?>
		<tr class="status-<?php echo esc_attr( $status ); ?>">
			<td class="qa-kit-ssp-review">
				<?php if ( $review ) : ?>
					<input type="hidden" name="qa_kit_shown[]" value="<?php echo esc_attr( $row['key'] ); ?>">
					<input type="checkbox" name="qa_kit_reviewed[]" value="<?php echo esc_attr( $row['key'] ); ?>" aria-label="<?php echo esc_attr( 'Reviewed: ' . $item['name'] ); ?>" <?php checked( 'reviewed', $status ); ?>>
				<?php endif; ?>
			</td>
			<td>
				<?php if ( isset( $labels[ $status ] ) ) : ?>
					<span class="qa-kit-pill <?php echo esc_attr( $status ); ?>"><?php echo esc_html( $labels[ $status ] ); ?></span>
				<?php endif; ?>
			</td>
			<td class="qa-kit-ssp-name" style="padding-left: <?php echo (int) ( 10 + 16 * $item['level'] ); ?>px">
				<strong><?php echo esc_html( $item['name'] ); ?></strong>
				<?php if ( $item['extra'] ) : ?>
					<span class="description"><?php echo esc_html( $item['extra'] ); ?></span>
				<?php endif; ?>
				<?php if ( count( $item['path'] ) > 1 ) : ?>
					<br><span class="description"><?php echo esc_html( implode( ' > ', array_slice( $item['path'], 0, -1 ) ) ); ?></span>
				<?php endif; ?>
				<?php if ( $row['also'] ) : ?>
					<br><span class="description"><?php echo esc_html( 'Also in the SSP as ' . implode( '; ', $row['also'] ) ); ?></span>
				<?php endif; ?>
				<?php
				$meta = array();
				if ( $item['editor'] ) {
					$meta[] = 'Page editor: ' . $item['editor'];
				}
				if ( $item['status'] ) {
					$meta[] = 'SSP status: ' . $item['status'];
				}
				if ( $meta ) {
					echo '<br><span class="description">' . esc_html( implode( ' · ', $meta ) ) . '</span>';
				}
				if ( preg_match( '#^https?://\S+$#', $item['links'] ) ) {
					echo '<br><a href="' . esc_url( $item['links'] ) . '" target="_blank" rel="noopener">Content or mockup</a>';
				}
				?>
			</td>
			<td>
				<?php if ( $match ) : ?>
					<?php self::render_link( $match['label'], $match['edit'] ); ?>
					<?php if ( $match['view'] ) : ?>
						&middot; <a href="<?php echo esc_url( $match['view'] ); ?>">View</a>
					<?php endif; ?>
					<?php if ( $match['detail'] ) : ?>
						<br><span class="description"><?php echo esc_html( $match['detail'] ); ?></span>
					<?php endif; ?>
					<?php if ( ! empty( $match['via'] ) ) : ?>
						<br><span class="description"><?php echo esc_html( sprintf( 'Found through the menu item "%s"', $match['via'] ) ); ?></span>
					<?php endif; ?>
				<?php endif; ?>
				<?php if ( $row['menus'] ) : ?>
					<ul class="qa-kit-ssp-menus">
						<?php foreach ( $row['menus'] as $path ) : ?>
							<li><?php echo esc_html( $path ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</td>
			<td>
				<?php if ( 'reviewed' === $status ) : ?>
					<p><?php echo esc_html( sprintf( 'Marked as reviewed. It was: %s.', strtolower( $labels[ $row['was'] ] ) ) ); ?></p>
				<?php endif; ?>
				<?php if ( $row['issues'] ) : ?>
					<ul class="qa-kit-notes">
						<?php foreach ( $row['issues'] as $issue ) : ?>
							<li><?php echo esc_html( $issue ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<?php if ( $row['sections'] ) : ?>
					<p class="description"><?php echo esc_html( 'Sections: ' . implode( ' · ', wp_list_pluck( $row['sections'], 'title' ) ) ); ?></p>
				<?php endif; ?>
				<?php if ( '' !== $item['notes'] ) : ?>
					<details>
						<summary>SSP notes</summary>
						<div class="qa-kit-ssp-notes"><?php echo esc_html( $item['notes'] ); ?></div>
					</details>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	private static function render_link( $label, $url ) {
		if ( $url ) {
			echo '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
		} else {
			echo esc_html( $label );
		}
	}

	private static function render_test_page() {
		$notice = QA_Kit_Test_Page::pull_notice();
		if ( $notice ) {
			echo '<div class="notice notice-' . esc_attr( $notice['type'] ) . ' inline"><p>' . esc_html( $notice['message'] ) . '</p>';
			if ( ! empty( $notice['notes'] ) ) {
				echo '<ul class="qa-kit-notes">';
				foreach ( $notice['notes'] as $note ) {
					echo '<li>' . esc_html( $note ) . '</li>';
				}
				echo '</ul>';
			}
			echo '</div>';
		}

		$schema = QA_Kit_Test_Page::schema();
		if ( is_wp_error( $schema ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $schema->get_error_message() ) . '</p></div>';
			return;
		}
		$page    = QA_Kit_Test_Page::page();
		$layouts = wp_list_pluck( array_values( $schema['blocks']['layouts'] ), 'label' );
		?>
		<p>
			Reads the <strong><?php echo esc_html( $schema['group']['title'] ); ?></strong> field group:
			<?php echo esc_html( count( $layouts ) . ' blocks (' . implode( ', ', $layouts ) . ')' ); ?>.
		</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="qa-kit-actions">
			<input type="hidden" name="action" value="<?php echo esc_attr( QA_Kit_Test_Page::ACTION ); ?>">
			<?php wp_nonce_field( QA_Kit_Test_Page::ACTION ); ?>
			<button type="submit" name="qa_kit_do" value="build" class="button button-primary"><?php echo $page ? 'Rebuild test page' : 'Create test page'; ?></button>
			<?php if ( $page ) : ?>
				<a class="button" href="<?php echo esc_url( get_permalink( $page ) ); ?>">View</a>
				<a class="button" href="<?php echo esc_url( get_edit_post_link( $page->ID ) ); ?>">Edit</a>
				<button type="submit" name="qa_kit_do" value="delete" class="button button-link-delete" data-confirm="Delete the test page and its placeholder media?">Delete page and test media</button>
			<?php endif; ?>
		</form>
		<?php if ( $page ) : ?>
			<p class="description">
				Last built <?php echo esc_html( get_the_modified_date( '', $page ) . ' ' . get_the_modified_time( '', $page ) ); ?>.
				Rebuilding replaces any edits made to the page. Delete it before the database moves to production.
			</p>
			<?php
		endif;
	}

	private static function render_audit( $result ) {
		if ( ! empty( $result['error'] ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $result['error'] ) . '</p></div>';
			return;
		}
		$s = $result['summary'];
		?>
		<ul class="qa-kit-summary">
			<li class="missing"><strong><?php echo (int) $s['missing']; ?></strong> missing</li>
			<li class="unused"><strong><?php echo (int) $s['unused']; ?></strong> unused</li>
			<li class="mentioned"><strong><?php echo (int) $s['mentioned']; ?></strong> mentioned only</li>
			<li class="used"><strong><?php echo (int) $s['used']; ?></strong> used</li>
			<li><?php echo (int) $result['files']; ?> files scanned</li>
		</ul>
		<p>
			<button type="button" class="button" data-copy="#qa-kit-audit-md">Copy audit as markdown</button>
			<label class="qa-kit-toggle"><input type="checkbox" id="qa-kit-show-used"> Show used fields</label>
		</p>
		<textarea hidden id="qa-kit-audit-md"><?php echo esc_textarea( QA_Kit_ACF_Audit::to_markdown( $result ) ); ?></textarea>
		<table class="widefat striped qa-kit-audit">
			<thead><tr><th>Status</th><th>Field</th><th>Type</th><th>Group</th><th>Note</th></tr></thead>
			<tbody>
			<?php foreach ( $result['rows'] as $row ) : ?>
				<tr class="status-<?php echo esc_attr( $row['status'] . ( $row['flag'] ? ' flagged' : '' ) ); ?>">
					<td><span class="qa-kit-pill <?php echo esc_attr( $row['status'] ); ?>"><?php echo esc_html( $row['status'] ); ?></span></td>
					<td><code><?php echo esc_html( $row['field'] ); ?></code><?php echo $row['label'] ? '<br><span class="description">' . esc_html( $row['label'] ) . '</span>' : ''; ?></td>
					<td><?php echo esc_html( $row['type'] ); ?></td>
					<td><?php echo esc_html( $row['group'] ); ?></td>
					<td><?php echo esc_html( $row['note'] ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}
}
