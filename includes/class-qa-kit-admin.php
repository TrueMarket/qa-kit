<?php
/**
 * Tools > QA Kit: a tab each for the prompts, ACF audit, Flexible layout test page,
 * site structure check and bookmarklet. Only the open tab does its work, so the site
 * structure check does not slow down opening the page for a prompt.
 */

defined( 'ABSPATH' ) || exit;

class QA_Kit_Admin {

	const SLUG = 'qa-kit';

	/** Tabs: slug => label. The first is the default. */
	const TABS = array(
		'prompts'        => 'Prompts',
		'acf-audit'      => 'ACF audit',
		'test-page'      => 'Test page',
		'site-structure' => 'Site structure',
		'bookmarklet'    => 'Bookmarklet',
	);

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

	/**
	 * Tools > QA Kit, on a tab.
	 *
	 * @param string $tab A key of TABS, or empty for the first tab.
	 */
	public static function url( $tab = '' ) {
		$url = admin_url( 'tools.php?page=' . self::SLUG );
		return $tab ? add_query_arg( 'tab', $tab, $url ) : $url;
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">Tools</a>' );
		return $links;
	}

	public static function assets( $hook ) {
		if ( 'tools_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'qa-kit-admin', QA_KIT_URL . 'assets/css/admin.css', array(), QA_KIT_VERSION );
		wp_enqueue_script( 'qa-kit-admin', QA_KIT_URL . 'assets/js/admin.js', array(), QA_KIT_VERSION, true );
	}

	private static function current_tab() {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		return isset( self::TABS[ $tab ] ) ? $tab : array_keys( self::TABS )[0];
	}

	public static function render() {
		if ( ! current_user_can( qa_kit_capability() ) ) {
			return;
		}
		$tab = self::current_tab();
		?>
		<div class="wrap qa-kit">
			<h1>QA Kit</h1>
			<p class="qa-kit-lead">
				Front-end checks run from the <strong>QA Kit</strong> menu in the admin bar on any page of this site, and on other sites with the <a href="<?php echo esc_url( self::url( 'bookmarklet' ) ); ?>">bookmarklet</a>.
				Environment: <code><?php echo esc_html( wp_get_environment_type() ); ?></code>.
				Delete this plugin before launch: deleting it also removes the test page, the SSP and everything else QA Kit saved.
			</p>
			<nav class="nav-tab-wrapper wp-clearfix" aria-label="QA Kit tools">
				<?php foreach ( self::TABS as $id => $label ) : ?>
					<a href="<?php echo esc_url( self::url( $id ) ); ?>" class="nav-tab<?php echo $tab === $id ? ' nav-tab-active' : ''; ?>"<?php echo $tab === $id ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<?php
			switch ( $tab ) {
				case 'acf-audit':
					self::tab_acf_audit();
					break;
				case 'test-page':
					self::tab_test_page();
					break;
				case 'site-structure':
					self::tab_site_structure();
					break;
				case 'bookmarklet':
					self::tab_bookmarklet();
					break;
				default:
					self::tab_prompts();
			}
			?>
		</div>
		<?php
	}

	private static function tab_prompts() {
		$prompts = QA_Kit_Prompts::all();
		?>
		<h2>Prompts for AI agents</h2>
		<p class="description">
			Each prompt has an AI agent review the theme code for problems. To run one, open the project in your IDE, click <em>Copy command</em> and paste it into Claude Code (or another AI agent).
			This is not the same as <em>Copy for AI</em> in the front-end QA Kit panel, which copies the issues QA Kit found on the page you are viewing, for the AI to fix.
		</p>
		<?php if ( $prompts ) : ?>
			<table class="widefat qa-kit-prompts">
				<thead><tr><th>Prompt</th><th>What it checks</th><th>File</th><th><span class="screen-reader-text">Actions</span></th></tr></thead>
				<tbody>
				<?php
				foreach ( $prompts as $prompt ) :
					$id = 'qa-kit-prompt-' . $prompt['slug'];
					?>
					<tr>
						<td class="qa-kit-prompt-title"><strong><?php echo esc_html( $prompt['title'] ); ?></strong></td>
						<td><?php echo esc_html( $prompt['description'] ); ?></td>
						<td><code><?php echo esc_html( QA_Kit_Context::relative_path( $prompt['file'] ) ); ?></code></td>
						<td class="qa-kit-prompt-actions">
							<button type="button" class="button" data-copy-text="<?php echo esc_attr( self::prompt_command( $prompt['file'] ) ); ?>" aria-label="<?php echo esc_attr( 'Copy command: ' . $prompt['title'] ); ?>">Copy command</button>
							<button type="button" class="button" data-toggle-row aria-controls="<?php echo esc_attr( $id ); ?>" aria-expanded="false" aria-label="<?php echo esc_attr( 'View prompt: ' . $prompt['title'] ); ?>">View</button>
						</td>
					</tr>
					<tr id="<?php echo esc_attr( $id ); ?>" class="qa-kit-prompt-text" hidden>
						<td colspan="4">
							<textarea readonly rows="14" id="<?php echo esc_attr( $id . '-text' ); ?>" aria-label="<?php echo esc_attr( 'Prompt text: ' . $prompt['title'] ); ?>"><?php echo esc_textarea( $prompt['body'] ); ?></textarea>
							<p>
								<button type="button" class="button" data-copy="#<?php echo esc_attr( $id . '-text' ); ?>">Copy prompt text</button>
								<span class="description">Paste it into the chat, then attach or paste the files it asks for.</span>
							</p>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php else : ?>
			<p>No prompts found.</p>
		<?php endif; ?>
		<p class="description">
			To add a prompt for this project, or replace a bundled one, put a markdown file in a <code>qa-prompts</code> folder in the theme. A file with the same name as a bundled prompt replaces it, and the table shows which file wins.
		</p>
		<?php
	}

	/**
	 * What to paste into an AI agent to run a prompt file. The path from the WordPress
	 * root works when the agent is open there. On a local site the full path is added,
	 * for an agent open in just the theme or another folder.
	 *
	 * @param string $file Prompt file.
	 */
	private static function prompt_command( $file ) {
		$command = sprintf( 'Read %s and run it. The path is from the WordPress root', QA_Kit_Context::relative_path( $file ) );
		if ( 'local' === wp_get_environment_type() ) {
			$command .= sprintf( '; the full path is %s', wp_normalize_path( $file ) );
		}
		return $command . '.';
	}

	private static function tab_acf_audit() {
		// An expired link (a tab left open overnight) shows the Run button again instead of an error page.
		$run_audit = isset( $_GET['qa_kit_audit'], $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ), 'qa_kit_audit' );
		$audit_url = wp_nonce_url( add_query_arg( 'qa_kit_audit', 1, self::url( 'acf-audit' ) ), 'qa_kit_audit' );
		?>
		<h2>ACF wiring audit</h2>
		<p class="description">
			Checks that the site's ACF fields and the theme code match, by looking for each field's name in <code>get_field()</code>, <code>the_field()</code>, <code>have_rows()</code> and similar calls.
			It lists fields the theme calls that do not exist (<em>missing</em>, often a typo or a renamed field) and fields that exist but the theme never uses (<em>unused</em>).
			It only reads the code and changes nothing. A field whose name is put together in code can show as unused, so check before deleting one.
		</p>
		<p class="description">
			This is not the same as the <em>ACF</em> check in the front-end QA Kit panel, which shows the fields on the page you are viewing and which ones are empty.
		</p>
		<?php
		if ( $run_audit ) {
			self::render_audit( QA_Kit_ACF_Audit::run(), $audit_url );
		} else {
			echo '<p><a class="button button-primary" href="' . esc_url( $audit_url ) . '">Run ACF audit</a></p>';
		}
	}

	private static function tab_test_page() {
		?>
		<h2>Flexible layout test page</h2>
		<p class="description">
			Builds a private page on the theme's Flexible layout template with a section for every block, block option and section option, read from the template's ACF field group.
			Options change one at a time from a baseline, so every choice appears at least once. Open the page and run the QA Kit checks to test them all at once.
		</p>
		<?php
		self::render_test_page();
	}

	private static function tab_site_structure() {
		?>
		<h2>Site structure check</h2>
		<p class="description">
			Compares the Site Structure Proposal (SSP) with the pages, menus, post types, terms and page templates on this site, and lists anything that looks missed.
			In Google Sheets, use <em>File &gt; Download &gt; Comma-separated values</em> on the SSP tab, or select all its cells and paste them below.
		</p>
		<?php
		self::render_site_structure();
	}

	private static function tab_bookmarklet() {
		?>
		<h2>Bookmarklet for other sites</h2>
		<p class="description">
			Runs the front-end checks on any site, WordPress or not, without installing anything on it: live sites, sites built with Webflow, Shopify or Squarespace, or a prospect's site.
			Drag the button to your bookmarks bar, open the site, and click the bookmark. Click it again to hide the panel.
		</p>
		<p><a class="button qa-kit-bookmarklet" href="<?php echo esc_attr( self::BOOKMARKLET ); ?>">QA Kit</a></p>
		<p class="description">
			It has no ACF check, and it only catches JS errors from the moment it opens. It always loads the latest GitHub release, so there is nothing to update.
			Some sites block scripts from other domains, and it does not load on those.
		</p>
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
			<p><label for="qa-kit-ssp-file">CSV file</label> <input type="file" id="qa-kit-ssp-file" name="qa_kit_ssp" accept=".csv,.tsv,.txt,text/csv,text/tab-separated-values"></p>
			<details>
				<summary>Or paste the sheet's cells</summary>
				<textarea name="qa_kit_ssp_text" rows="6" aria-label="The SSP's cells, pasted from the sheet" placeholder="In the sheet, select all cells (Ctrl+A or Cmd+A), copy, and paste here."></textarea>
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

		$report  = QA_Kit_Site_Structure::report( $data );
		$s       = $report['summary'];
		$format  = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$elapsed = time() - $report['checked'];
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="qa-kit-ssp-checked">
			<input type="hidden" name="action" value="<?php echo esc_attr( QA_Kit_Site_Structure::ACTION ); ?>">
			<?php wp_nonce_field( QA_Kit_Site_Structure::ACTION ); ?>
			<p>
				Comparing <strong><?php echo esc_html( $report['file'] ); ?></strong>,
				uploaded <?php echo esc_html( wp_date( $format, $report['uploaded'] ) ); ?>
				(<?php echo (int) count( $report['rows'] ); ?> rows), with the site as it was
				<time datetime="<?php echo esc_attr( gmdate( 'c', $report['checked'] ) ); ?>" title="<?php echo esc_attr( wp_date( $format, $report['checked'] ) ); ?>"><?php echo esc_html( $elapsed < MINUTE_IN_SECONDS ? 'a moment ago' : human_time_diff( $report['checked'] ) . ' ago' ); ?></time>.
				<button type="submit" name="qa_kit_do" value="recheck" class="button button-small">Check again</button>
			</p>
			<p class="description">
				The comparison is saved, and updates by itself when pages, menus, terms or the front page settings change. Check again after changing theme code or ACF options.
				Rows marked as reviewed stay reviewed when you upload a new version.
			</p>
		</form>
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
				<a class="button" href="<?php echo esc_url( get_permalink( $page ) ); ?>" target="_blank" rel="noopener">View<span class="screen-reader-text"> (opens in a new tab)</span></a>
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

	/**
	 * @param array  $result    From QA_Kit_ACF_Audit::run().
	 * @param string $audit_url Link that runs the audit again.
	 */
	private static function render_audit( $result, $audit_url ) {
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
		<p class="qa-kit-actions">
			<button type="button" class="button" data-copy="#qa-kit-audit-md">Copy audit as markdown</button>
			<a class="button" href="<?php echo esc_url( $audit_url ); ?>">Run again</a>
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
