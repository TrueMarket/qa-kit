<?php
/**
 * Site structure check.
 *
 * Compares a Site Structure Proposal (SSP), the planning sheet that lists a
 * site's pages, menus, post types and features, with what is built: pages and
 * other posts, menu items, post types, taxonomy terms and page templates. Lists
 * the rows it could not find, found with problems, or cannot check by itself.
 *
 * The SSP is a Google Sheet downloaded as CSV, or its cells copied and pasted.
 * Every column before the notes column is a level of the site tree (Top Level
 * Menu, Drop Downs, 1 Click Deeper...), so a row's depth is the column its name
 * is in. Rows under an "Overall website notes" or "Custom Features" heading are
 * listed to verify by hand. Rows under "Custom Post Types" are matched with post
 * types.
 */

defined( 'ABSPATH' ) || exit;

class QA_Kit_Site_Structure {

	const ACTION = 'qa_kit_site_structure';
	const OPTION = 'qa_kit_site_structure';

	/** The last comparison with the site, reused until the SSP or the site changes. */
	const CACHE = 'qa_kit_site_structure_report';

	/**
	 * Changes to what the check reads, which make the saved comparison out of date: pages
	 * and other posts, menus, terms, the theme and the front page settings. Theme code and
	 * ACF options are not tracked, so the page has a Check again button.
	 */
	const CHANGES = array(
		'save_post',
		'deleted_post',
		'trashed_post',
		'untrashed_post',
		'wp_update_nav_menu',
		'wp_delete_nav_menu',
		'created_term',
		'edited_term',
		'delete_term',
		'switch_theme',
		'update_option_show_on_front',
		'update_option_page_on_front',
		'update_option_page_for_posts',
	);

	/** Largest SSP accepted, in bytes. */
	const MAX_BYTES = 2097152;

	/** Headings in the first column that start a section of rows that are not pages. */
	const SECTIONS = array(
		'sitewide' => '/^overall website/i',
		'features' => '/^custom features/i',
		'types'    => '/^(custom )?post types\b/i',
	);

	const SECTION_LABELS = array(
		'sitewide' => 'Site-wide',
		'pages'    => 'Pages and menus',
		'features' => 'Features and integrations',
		'types'    => 'Post types',
	);

	/** In a row's name, status or first line of notes, these put it out of scope. */
	const OUT_OF_SCOPE = '/\b(future|not including|leaving (this|it) out|not possible|not a page|client (is )?completing|phase (2|two))\b/i';

	/** Words ignored when comparing names, so "Contact Us" matches "Contact". */
	const FILLER = array( 'a', 'an', 'the', 'and', 'our', 'us', 'page' );

	/** British spellings compared as American ones. */
	const SPELLING = array(
		'centre'     => 'center',
		'centres'    => 'centers',
		'colour'     => 'color',
		'colours'    => 'colors',
		'catalogue'  => 'catalog',
		'favourite'  => 'favorite',
		'favourites' => 'favorites',
		'licence'    => 'license',
		'programme'  => 'program',
		'programmes' => 'programs',
		'theatre'    => 'theater',
		'jewellery'  => 'jewelry',
	);

	const STATUSES = array(
		'missing'  => 'Missing',
		'check'    => 'To check',
		'manual'   => 'Verify by hand',
		'found'    => 'Found',
		'reviewed' => 'Reviewed',
		'skipped'  => 'Out of scope',
	);

	const KIND_LABELS = array(
		'page'     => 'Page',
		'type'     => 'Post type',
		'menu'     => 'Menu item',
		'link'     => 'Menu link',
		'template' => 'Template',
		'manual'   => 'Note',
		'group'    => 'Group',
	);

	/** What a row can match, best first, by the kind of row. */
	const PREFER = array(
		'page' => array( 'page', 'post', 'term', 'post_type', 'taxonomy', 'menu', 'template' ),
		'type' => array( 'post_type', 'taxonomy', 'page', 'post', 'term', 'menu', 'template' ),
		'menu' => array( 'menu', 'page', 'post', 'term', 'post_type', 'taxonomy', 'template' ),
	);

	public static function init() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );

		// Menu locations are theme mods.
		foreach ( array_merge( self::CHANGES, array( 'update_option_theme_mods_' . get_option( 'stylesheet' ) ) ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'forget' ) );
		}
	}

	/**
	 * Drop the saved comparison, so the next visit compares again.
	 */
	public static function forget() {
		delete_option( self::CACHE );
	}

	/**
	 * The uploaded SSP, if there is one.
	 *
	 * @return array|null File name, upload time, rows and reviewed row keys.
	 */
	public static function stored() {
		$data = get_option( self::OPTION );
		if ( ! is_array( $data ) || empty( $data['items'] ) ) {
			return null;
		}
		return $data + array(
			'file'     => '',
			'uploaded' => 0,
			'reviewed' => array(),
		);
	}

	/**
	 * Form handler for the site structure buttons on Tools > QA Kit.
	 */
	public static function handle() {
		if ( ! current_user_can( qa_kit_capability() ) ) {
			wp_die( 'You are not allowed to do that.', 403 );
		}
		check_admin_referer( self::ACTION );

		$do = isset( $_POST['qa_kit_do'] ) ? sanitize_key( wp_unslash( $_POST['qa_kit_do'] ) ) : '';
		if ( 'remove' === $do ) {
			delete_option( self::OPTION );
			self::forget();
			$notice = self::notice( 'success', 'Removed the Site Structure Proposal.' );
		} elseif ( 'review' === $do ) {
			$notice = self::save_reviewed();
		} elseif ( 'recheck' === $do ) {
			$data = self::stored();
			if ( $data ) {
				self::report( $data, true );
				$notice = self::notice( 'success', 'Compared the SSP with the site again.' );
			} else {
				$notice = self::notice( 'error', 'Upload a Site Structure Proposal first.' );
			}
		} else {
			$notice = self::upload();
		}

		set_transient( self::notice_key(), $notice, MINUTE_IN_SECONDS );
		wp_safe_redirect( QA_Kit_Admin::url( 'site-structure' ) );
		exit;
	}

	/**
	 * The result of the last button press, shown once.
	 *
	 * @return array|null
	 */
	public static function pull_notice() {
		$notice = get_transient( self::notice_key() );
		if ( ! $notice ) {
			return null;
		}
		delete_transient( self::notice_key() );
		return $notice;
	}

	private static function notice_key() {
		return 'qa_kit_ssp_notice_' . get_current_user_id();
	}

	private static function notice( $type, $message ) {
		return array(
			'type'    => $type,
			'message' => $message,
		);
	}

	/**
	 * Read an uploaded CSV, or pasted cells, and store its rows.
	 * Reviewed marks carry over to the new version for rows that kept their place.
	 */
	private static function upload() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in handle().
		$text = '';
		$name = '';
		if ( ! empty( $_FILES['qa_kit_ssp']['name'] ) ) {
			$file = $_FILES['qa_kit_ssp']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			if ( UPLOAD_ERR_INI_SIZE === (int) $file['error'] || UPLOAD_ERR_FORM_SIZE === (int) $file['error'] || (int) $file['size'] > self::MAX_BYTES ) {
				return self::notice( 'error', 'That file is too big. An SSP downloaded as CSV is usually under 100 KB.' );
			}
			if ( UPLOAD_ERR_OK !== (int) $file['error'] || ! is_uploaded_file( $file['tmp_name'] ) ) {
				return self::notice( 'error', 'The file did not upload. Try again.' );
			}
			$text = (string) file_get_contents( $file['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$name = sanitize_file_name( wp_unslash( $file['name'] ) );
		} elseif ( isset( $_POST['qa_kit_ssp_text'] ) ) {
			$text = (string) wp_unslash( $_POST['qa_kit_ssp_text'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Parsed as data and escaped on output.
			$name = 'Pasted cells';
		}
		// phpcs:enable

		if ( '' === trim( $text ) ) {
			return self::notice( 'error', 'Choose a CSV file or paste the sheet first.' );
		}
		if ( strlen( $text ) > self::MAX_BYTES ) {
			return self::notice( 'error', 'That is too much text. An SSP is usually under 100 KB.' );
		}

		$items = self::parse( $text );
		if ( is_wp_error( $items ) ) {
			return self::notice( 'error', $items->get_error_message() );
		}

		$old = self::stored();
		update_option(
			self::OPTION,
			array(
				'file'     => $name,
				'uploaded' => time(),
				'items'    => $items,
				'reviewed' => $old ? $old['reviewed'] : array(),
			),
			false
		);
		return self::notice( 'success', sprintf( 'Read %d rows from %s.', count( $items ), $name ) );
	}

	/**
	 * Save the Reviewed checkboxes. Rows not shown with a checkbox keep their mark.
	 */
	private static function save_reviewed() {
		$data = self::stored();
		if ( ! $data ) {
			return self::notice( 'error', 'Upload a Site Structure Proposal first.' );
		}
		$shown              = self::posted_keys( 'qa_kit_shown' );
		$checked            = self::posted_keys( 'qa_kit_reviewed' );
		$data['reviewed']   = array_values( array_unique( array_merge( array_diff( $data['reviewed'], $shown ), $checked ) ) );
		update_option( self::OPTION, $data, false );
		$count = count( $data['reviewed'] );
		return self::notice( 'success', sprintf( 'Saved. %d %s marked as reviewed.', $count, 1 === $count ? 'row is' : 'rows are' ) );
	}

	private static function posted_keys( $field ) {
		$raw = isset( $_POST[ $field ] ) ? (array) wp_unslash( $_POST[ $field ] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- Checked in handle(), sanitized below.
		$out = array();
		foreach ( $raw as $key ) {
			if ( is_string( $key ) && preg_match( '/^[a-f0-9]{12}$/', $key ) ) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/*
	 * Reading the sheet.
	 */

	/**
	 * Read SSP rows from CSV, or from cells copied out of the sheet (tab separated).
	 *
	 * A row can hold a parent and its first child ("Heading: Services,Body
	 * Formulation"). A cell after an empty level column on the same row is a
	 * note, not a child ("Heading: Products,,Showing links underneath").
	 *
	 * @param string $text File contents.
	 * @return array|WP_Error Items in sheet order.
	 */
	public static function parse( $text ) {
		$rows = self::rows( self::to_utf8( $text ) );

		// The header row is the first with a notes column. Every column before it is a level.
		$header = null;
		$cols   = array();
		foreach ( array_slice( $rows, 0, 20, true ) as $i => $row ) {
			foreach ( $row as $c => $cell ) {
				if ( preg_match( '/notes|functionality/i', $cell ) ) {
					$header        = $i;
					$cols['notes'] = $c;
					break 2;
				}
			}
		}
		if ( null === $header || 0 === $cols['notes'] ) {
			return new WP_Error( 'qa_kit_ssp_header', 'Could not find the header row. QA Kit looks for a notes column, such as "Sections & Functionality Notes", with the menu level columns before it.' );
		}
		foreach ( $rows[ $header ] as $c => $cell ) {
			if ( $c <= $cols['notes'] ) {
				continue;
			}
			foreach ( array(
				'editor' => '/editor|template/i',
				'status' => '/status/i',
				'links'  => '/link|mock/i',
			) as $role => $pattern ) {
				if ( ! isset( $cols[ $role ] ) && preg_match( $pattern, $cell ) ) {
					$cols[ $role ] = $c;
					break;
				}
			}
		}
		$levels = $cols['notes'];

		$items   = array();
		$keys    = array();
		$section = 'pages';
		$stack   = array(); // Level => index in $items of the latest row at that level.

		foreach ( array_slice( $rows, $header + 1 ) as $row ) {
			$cell = function ( $role ) use ( $row, $cols ) {
				return isset( $cols[ $role ], $row[ $cols[ $role ] ] ) ? trim( $row[ $cols[ $role ] ] ) : '';
			};

			$names = array();
			$notes = array();
			$next  = null;
			for ( $c = 0; $c < $levels; $c++ ) {
				$value = isset( $row[ $c ] ) ? trim( $row[ $c ] ) : '';
				if ( '' === $value ) {
					continue;
				}
				if ( ! $notes && ( null === $next || $c === $next ) ) {
					$names[ $c ] = $value;
					$next        = $c + 1;
				} else {
					$notes[] = $value;
				}
			}

			$editor = $cell( 'editor' );
			$editor = '-' === $editor ? '' : $editor;

			// A blank row, or a row with a page editor, ends a section of non-page rows.
			if ( ! $names || '' !== $editor ) {
				if ( 'types' !== $section || ! $names ) {
					$section = 'pages';
				}
				if ( ! $names ) {
					continue;
				}
			}

			$first = reset( $names );
			if ( 1 === count( $names ) && 0 === key( $names ) && '' === $editor ) {
				foreach ( self::SECTIONS as $kind => $pattern ) {
					if ( preg_match( $pattern, $first ) ) {
						$section = $kind;
						$stack   = array();
						continue 2;
					}
				}
			}

			if ( '' !== $cell( 'notes' ) ) {
				$notes[] = $cell( 'notes' );
			}
			$last = max( array_keys( $names ) );

			foreach ( $names as $level => $name ) {
				foreach ( array_keys( $stack ) as $l ) {
					if ( $l >= $level ) {
						unset( $stack[ $l ] );
					}
				}
				$parent = $stack ? $items[ end( $stack ) ] : null;
				$lines  = array_map( 'trim', explode( "\n", $name ) );
				$title  = array_shift( $lines );
				$path   = $parent ? array_merge( $parent['path'], array( $title ) ) : array( $title );
				$key    = substr( md5( $section . '|' . implode( '|', $path ) ), 0, 12 );
				while ( isset( $keys[ $key ] ) ) {
					$key = substr( md5( $key . '+' ), 0, 12 );
				}
				$keys[ $key ] = true;

				$own     = $level === $last;
				$items[] = array(
					'key'     => $key,
					'section' => $section,
					'level'   => $level,
					'name'    => $title,
					'extra'   => trim( implode( ' ', $lines ) ),
					'parent'  => $parent ? $parent['key'] : '',
					'path'    => $path,
					'notes'   => $own ? trim( implode( "\n", $notes ) ) : '',
					'editor'  => $own ? $editor : '',
					'status'  => $own ? $cell( 'status' ) : '',
					'links'   => $own ? $cell( 'links' ) : '',
				);
				$stack[ $level ] = count( $items ) - 1;
			}
		}

		if ( ! $items ) {
			return new WP_Error( 'qa_kit_ssp_empty', 'Found the header row but no rows under it.' );
		}
		return $items;
	}

	/**
	 * Split CSV or tab-separated text into rows of trimmed cells.
	 */
	private static function rows( $text ) {
		$text  = str_replace( array( "\r\n", "\r" ), "\n", $text );
		$first = strtok( ltrim( $text, "\n" ), "\n" );
		$delim = ',';
		$most  = substr_count( (string) $first, ',' );
		foreach ( array( "\t", ';' ) as $candidate ) {
			if ( substr_count( (string) $first, $candidate ) > $most ) {
				$delim = $candidate;
				$most  = substr_count( (string) $first, $candidate );
			}
		}

		$handle = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fwrite( $handle, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		rewind( $handle );
		$rows = array();
		while ( false !== ( $row = fgetcsv( $handle, 0, $delim, '"', '' ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition
			$rows[] = array_map(
				function ( $value ) {
					return (string) preg_replace( '/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', (string) $value );
				},
				$row
			);
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return $rows;
	}

	/**
	 * Drop a byte order mark, and convert from Windows-1252 if the text is not UTF-8 (Excel CSV).
	 */
	private static function to_utf8( $text ) {
		if ( 0 === strpos( $text, "\xEF\xBB\xBF" ) ) {
			$text = substr( $text, 3 );
		}
		if ( preg_match( '//u', $text ) ) {
			return $text;
		}
		if ( function_exists( 'mb_convert_encoding' ) ) {
			return mb_convert_encoding( $text, 'UTF-8', 'Windows-1252' );
		}
		return wp_check_invalid_utf8( $text, true );
	}

	/**
	 * Numbered sections in a row's notes ("1. Banner - Displaying the name..."),
	 * which the page should have.
	 *
	 * @param string $notes Notes.
	 * @return array[] Each with the section's short title and its full line.
	 */
	public static function sections( $notes ) {
		$out = array();
		if ( ! preg_match_all( '/^\s*(\d{1,2})[.)]\s+(\S.*)$/m', (string) $notes, $matches, PREG_SET_ORDER ) ) {
			return $out;
		}
		foreach ( $matches as $match ) {
			$line  = trim( $match[2] );
			$parts = preg_split( '/\s+[-–—]\s+|:(?:\s|$)/u', $line, 2 );
			$title = trim( preg_replace( '/\s*\([^)]*\)?\s*$/', '', $parts[0] ) );
			$out[] = array(
				'title' => wp_html_excerpt( '' !== $title ? $title : $line, 60, '...' ),
				'line'  => $match[1] . '. ' . wp_html_excerpt( $line, 300, '...' ),
			);
		}
		return $out;
	}

	/*
	 * Comparing with the site.
	 */

	/**
	 * Compare the SSP with the site.
	 *
	 * Comparing reads every page, menu and term and loads the home page, which can take
	 * seconds, so the comparison is saved. It is reused until the SSP or QA Kit changes,
	 * something it reads changes (see CHANGES), or Check again is clicked. Reviewed marks
	 * are applied on top, so saving them does not compare again.
	 *
	 * @param array $data    From stored().
	 * @param bool  $refresh Compare again even if the saved comparison is current.
	 * @return array Rows, summary counts, page editors, pages that are not in the SSP, and
	 *               when the site was read ('checked').
	 */
	public static function report( $data, $refresh = false ) {
		// This file's time too, so a change to how rows are compared shows without a new version.
		$key   = md5( QA_KIT_VERSION . '|' . filemtime( __FILE__ ) . '|' . $data['uploaded'] . '|' . wp_json_encode( $data['items'] ) );
		$saved = $refresh ? null : get_option( self::CACHE );
		if ( ! is_array( $saved ) || ! isset( $saved['key'], $saved['checked'], $saved['report'] ) || $key !== $saved['key'] ) {
			$saved = array(
				'key'     => $key,
				'checked' => time(),
				'report'  => self::compare( $data['items'] ),
			);
			update_option( self::CACHE, $saved, false );
		}
		return self::with_reviewed( $saved['report'], $data ) + array( 'checked' => $saved['checked'] );
	}

	/**
	 * Mark the rows the team has reviewed, and count the rows by status.
	 *
	 * @param array $report From compare().
	 * @param array $data   From stored().
	 */
	private static function with_reviewed( $report, $data ) {
		$reviewed = array_flip( $data['reviewed'] );
		$summary  = array_fill_keys( array_keys( self::STATUSES ), 0 );
		foreach ( $report['rows'] as &$row ) {
			if ( isset( $reviewed[ $row['key'] ] ) && in_array( $row['status'], array( 'missing', 'check', 'manual' ), true ) ) {
				$row['was']    = $row['status'];
				$row['status'] = 'reviewed';
			}
			if ( isset( $summary[ $row['status'] ] ) ) {
				$summary[ $row['status'] ]++;
			}
		}
		unset( $row );
		return array(
			'file'     => $data['file'],
			'uploaded' => $data['uploaded'],
			'summary'  => $summary,
		) + $report;
	}

	/**
	 * Compare SSP rows with the site, without the reviewed marks.
	 *
	 * @param array[] $items From parse().
	 * @return array Rows, notes, page editors and pages that are not in the SSP.
	 */
	private static function compare( $items ) {
		$site    = self::site();
		$rows    = array();
		$by_key  = array();
		$skipped = array(); // Row key => reason, passed on to its children.

		// A name put out of scope in one place is out of scope everywhere ("Guides & Tutorials").
		$out_names = array();
		foreach ( $items as $item ) {
			$reason = self::out_of_scope( $item );
			if ( $reason ) {
				$out_names[ self::norm( self::clean( $item['name'] ) ) ] = $reason;
			}
		}

		foreach ( $items as $item ) {
			$parent = isset( $by_key[ $item['parent'] ] ) ? $by_key[ $item['parent'] ] : null;
			$row    = self::check( $item, $parent, $site );

			$reason = self::out_of_scope( $item );
			if ( ! $reason && $parent && isset( $skipped[ $parent['key'] ] ) ) {
				$reason = $skipped[ $parent['key'] ];
			}
			$norm = self::norm( self::clean( $item['name'] ) );
			if ( ! $reason && 'template' !== $row['kind'] && isset( $out_names[ $norm ] ) ) {
				$reason = $out_names[ $norm ];
			}

			if ( $reason ) {
				$skipped[ $item['key'] ] = $reason;
				if ( ! in_array( $row['status'], array( 'found', 'group' ), true ) ) {
					$row['status'] = 'skipped';
					$row['issues'] = array( $reason );
				}
			}

			$rows[]                 = $row;
			$by_key[ $item['key'] ] = $row;
		}

		$rows    = self::merge_duplicates( $rows );
		$matched = array();
		foreach ( $rows as $row ) {
			if ( $row['match'] && ! empty( $row['match']['post_id'] ) ) {
				$matched[ $row['match']['post_id'] ] = true;
			}
		}

		$unlisted = array();
		foreach ( $site['by_id'] as $id => $i ) {
			$c = $site['candidates'][ $i ];
			if ( 'page' === $c['type'] && 'publish' === $c['status'] && ! isset( $matched[ $id ] ) ) {
				$unlisted[] = self::describe( $c, $site );
			}
		}

		$notes = array();
		if ( is_wp_error( $site['nav_error'] ) ) {
			$notes[] = sprintf(
				'Could not read the links in the home page\'s header and footer (%s), so only Appearance > Menus was checked for navigation.',
				$site['nav_error']->get_error_message()
			);
		}
		if ( ! $site['menus_checked'] ) {
			$notes[] = 'This block theme has no classic menus (Appearance > Menus), so menu placement was not checked.';
		}

		return array(
			'notes'    => $notes,
			'rows'     => $rows,
			'editors'  => self::editors( $rows, $site ),
			'unlisted' => $unlisted,
		);
	}

	/**
	 * Show each thing once. An SSP often names the same page, menu item or
	 * template in more than one place ("[Products Drop Down]" and "Heading:
	 * Products", a page and its post type). The first row stays and lists where
	 * else it appears. The others get the status "duplicate" and are not shown.
	 *
	 * @param array[] $rows Checked rows in sheet order.
	 */
	private static function merge_duplicates( $rows ) {
		$first = array(); // Duplicate key => index of the row that stays.
		foreach ( $rows as $i => $row ) {
			if ( in_array( $row['kind'], array( 'group', 'manual' ), true ) ) {
				continue;
			}
			if ( 'menu' === $row['kind'] || 'link' === $row['kind'] ) {
				$group = 'menu';
			} elseif ( 'template' === $row['kind'] ) {
				$group = 'template:' . self::norm( self::editor_name( $row['item']['editor'] ) );
			} else {
				$group = 'content';
			}
			$key = $group . '|' . self::stem( self::norm( self::clean( $row['item']['name'] ) ) );

			if ( ! isset( $first[ $key ] ) ) {
				$first[ $key ] = $i;
				continue;
			}
			$keep    = $first[ $key ];
			$section = $row['item']['section'] !== $rows[ $keep ]['item']['section'] ? self::SECTION_LABELS[ $row['item']['section'] ] . ': ' : '';

			$rows[ $keep ]['also'][] = $section . implode( ' > ', $row['item']['path'] );
			if ( '' === $rows[ $keep ]['item']['notes'] && '' !== $row['item']['notes'] ) {
				$rows[ $keep ]['item']['notes'] = $row['item']['notes'];
				$rows[ $keep ]['sections']      = $row['sections'];
			}
			$rows[ $i ]['status'] = 'duplicate';
		}
		return $rows;
	}

	/**
	 * Check one row.
	 *
	 * @param array      $item   SSP row.
	 * @param array|null $parent Checked parent row.
	 * @param array      $site   From site().
	 */
	private static function check( $item, $parent, $site ) {
		$kind = self::kind( $item, $parent ? $parent['item'] : null );
		$row  = array(
			'key'      => $item['key'],
			'item'     => $item,
			'kind'     => $kind,
			'status'   => 'found',
			'match'    => null,
			'issues'   => array(),
			'menus'    => array(),
			'also'     => array(),
			'sections' => self::sections( $item['notes'] ),
		);
		$name = self::clean( $item['name'] );

		if ( 'group' === $kind ) {
			$row['status'] = 'group';
			return $row;
		}
		if ( 'manual' === $kind ) {
			$row['status']   = 'manual';
			$row['issues'][] = 'sitewide' === $item['section'] ? 'Site-wide: check the notes by hand.' : 'Feature or integration: check the notes by hand.';
			return $row;
		}
		if ( 'template' === $kind ) {
			return self::check_template( $row, $site );
		}
		if ( 'menu' === $kind || 'link' === $kind ) {
			return self::check_menu_row( $row, $name, $site );
		}
		if ( 'page' === $kind && self::is_home( $item ) ) {
			return self::check_home( $row, $site );
		}

		$found = self::find( $name, $site, self::PREFER[ $kind ] );
		if ( ! $found ) {
			$row['status']   = 'missing';
			$row['issues'][] = 'type' === $kind
				? sprintf( 'No post type, taxonomy, page or menu item named "%s".', $name )
				: sprintf( 'No page, post, term, post type or menu item named "%s".', $name );
			return $row;
		}

		list( $c, $score, $matched_name, $via, $twins ) = $found;
		$row['match'] = self::describe( $c, $site );
		if ( $via ) {
			$row['match']['via'] = $via;
		}
		if ( $score < 0.95 ) {
			$row['issues'][] = sprintf( 'Closest name on the site is "%s".', $matched_name );
		}
		if ( $twins ) {
			$row['issues'][] = sprintf( 'Another %s has the same name: %s.', strtolower( $row['match']['kind'] ), implode( ', ', $twins ) );
		}

		if ( 'type' === $kind && ! in_array( $c['type'], array( 'post_type', 'taxonomy' ), true ) ) {
			$row['issues'][] = sprintf( 'Found as a %s, not as a post type.', strtolower( $row['match']['kind'] ) );
		}

		if ( 'page' === $kind ) {
			if ( 'page' === $c['type'] || 'post' === $c['type'] ) {
				$row['issues'] = array_merge( $row['issues'], self::post_issues( $c, $item, $site ) );
			} elseif ( 'term' === $c['type'] && $c['weak'] ) {
				$row['issues'][] = sprintf( 'Only found as a blog %s.', strtolower( $c['tax_label'] ) );
			} elseif ( 'template' === $c['type'] ) {
				$row['issues'][] = 'Only found as a page template. No page has this name.';
			} elseif ( 'menu' === $c['type'] ) {
				$row['issues'][] = sprintf( 'Only found as a menu link to %s.', $c['url'] );
			}

			if ( 'menu' === $c['type'] ) {
				$row['menus'] = array( $site['menu_items'][ $c['id'] ]['path'] );
			} elseif ( $item['level'] <= 1 && $site['menus_checked'] ) {
				$row = self::check_navigation( $row, $c, $name, $parent, $site );
			}
		}

		$row['status'] = $row['issues'] ? 'check' : 'found';
		return $row;
	}

	/**
	 * Where a page is linked from: menu items, then links in the home page's
	 * header and footer, which catch menus built in code or ACF. Flags pages
	 * that are not linked, linked to "#", or not under their drop-down.
	 */
	private static function check_navigation( $row, $c, $name, $parent, $site ) {
		$items = self::menu_items_for( $c, $name, $site );
		$links = self::nav_links_for( $c, $name, $site );

		$row['menus'] = self::menu_paths( $items, $site );
		if ( ! $items ) {
			$row['menus'] = self::link_paths( $links );
		}

		// Menu items for pages and terms always link somewhere. Only custom links can be "#".
		$live = false;
		foreach ( $items as $id ) {
			$mi   = $site['menu_items'][ $id ];
			$live = $live || 'custom' !== $mi['type'] || ! self::is_placeholder( $mi['url'] );
		}
		foreach ( $links as $link ) {
			$live = $live || ! $link['placeholder'];
		}

		$parent_name = $parent && in_array( $parent['kind'], array( 'menu', 'page' ), true ) ? self::clean( $parent['item']['name'] ) : '';
		if ( ! $items && ! $links ) {
			$row['issues'][] = 'Not in any menu, and not linked from the header or footer.';
		} elseif ( ! $live ) {
			$row['issues'][] = 'In the navigation, but its link goes nowhere (#).';
		} elseif ( $items && $parent_name && ! self::under( $items, $parent_name, $site ) ) {
			$row['issues'][] = sprintf( 'In a menu, but not under "%s".', $parent_name );
		}
		return $row;
	}

	/**
	 * What a row is: a page (or anything a visitor reaches), a post type, a menu
	 * item, a link to another site, a template, a group label or a note to check by hand.
	 *
	 * @param array      $item   SSP row.
	 * @param array|null $parent Its parent SSP row.
	 */
	private static function kind( $item, $parent = null ) {
		$name = $item['name'];
		if ( in_array( $item['section'], array( 'sitewide', 'features' ), true ) ) {
			return 'manual';
		}
		if ( preg_match( '/^\[(.*)\]$/s', $name, $m ) ) {
			return preg_match( '/drop\s*-?\s*down/i', $m[1] ) ? 'menu' : 'group';
		}
		if ( preg_match( '/^heading\s*:/i', $name ) ) {
			return 'menu';
		}
		if ( preg_match( '/^\s*\[?\s*(external\s+)?link(s|ing)?\s+to\b/i', $item['notes'] ) ) {
			return 'link';
		}
		if ( preg_match( '/\btemplate\b/i', $name ) ) {
			return 'template';
		}
		// "Safety Data Sheet" under "Safety Data Sheets" is the page each entry gets.
		if ( $parent && self::stem( self::norm( self::clean( $name ) ) ) === self::stem( self::norm( self::clean( $parent['name'] ) ) ) ) {
			return 'template';
		}
		return 'types' === $item['section'] ? 'type' : 'page';
	}

	/**
	 * Name to look for: "[Products Drop Down]" is "Products", "Heading: Learn" is "Learn".
	 */
	private static function clean( $name ) {
		$name = preg_replace( '/^\[(.*)\]$/s', '$1', trim( $name ) );
		$name = preg_replace( '/^heading\s*:\s*/i', '', $name );
		$name = preg_replace( '/\s*\bdrop\s*-?\s*down\b\s*/i', ' ', $name );
		return trim( $name );
	}

	private static function is_home( $item ) {
		$home = array( 'home', 'homepage', 'front' );
		return in_array( self::norm( $item['name'] ), $home, true ) || in_array( self::norm( self::editor_name( $item['editor'] ) ), $home, true );
	}

	/**
	 * Why the SSP puts a row out of scope, from its name, status or first line of notes.
	 */
	private static function out_of_scope( $item ) {
		$lines   = explode( "\n", $item['notes'] );
		$sources = array( trim( $item['name'] . ' ' . $item['extra'] ), $item['status'], wp_html_excerpt( $lines[0], 160 ) );
		foreach ( $sources as $source ) {
			if ( preg_match( self::OUT_OF_SCOPE, $source ) ) {
				return sprintf( 'Out of scope in the SSP: "%s"', wp_html_excerpt( $source, 120, '...' ) );
			}
		}
		return '';
	}

	private static function check_home( $row, $site ) {
		if ( ! $site['front'] || ! isset( $site['by_id'][ $site['front'] ] ) ) {
			$row['status']   = 'check';
			$row['issues'][] = 'No static front page is set (Settings > Reading).';
			return $row;
		}
		$c                     = $site['candidates'][ $site['by_id'][ $site['front'] ] ];
		$row['match']          = self::describe( $c, $site );
		$row['match']['label'] = sprintf( 'Front page "%s"', $c['title'] );
		$row['issues']         = self::post_issues( $c, $row['item'], $site );
		$row['status']         = $row['issues'] ? 'check' : 'found';
		return $row;
	}

	private static function check_template( $row, $site ) {
		$target = self::editor_target( $row['item']['editor'], $site );
		if ( $target && 'template' === $target['type'] ) {
			$row['match'] = array(
				'kind'   => 'Page template',
				'label'  => sprintf( 'Page template "%s"', $target['label'] ),
				'detail' => $target['file'],
				'edit'   => '',
				'view'   => '',
			);
			return $row;
		}
		$row['status'] = 'manual';
		if ( '' === $row['item']['editor'] ) {
			$row['issues'][] = 'Template: check by hand.';
			return $row;
		}
		$hints           = self::theme_hints( $row['item']['editor'], $site );
		$row['issues'][] = $hints
			? sprintf( 'Template: no page template matches the page editor "%s". Theme files that may build it: %s.', $row['item']['editor'], implode( ', ', $hints ) )
			: sprintf( 'Template: no page template or theme file matches the page editor "%s", so check by hand.', $row['item']['editor'] );
		return $row;
	}

	/**
	 * A drop-down, menu heading or link to another site: look for a menu item with its name.
	 */
	private static function check_menu_row( $row, $name, $site ) {
		if ( ! $site['menus_checked'] ) {
			$row['status']   = 'manual';
			$row['issues'][] = 'Menu: check the navigation by hand.';
			return $row;
		}
		$want = self::stem( self::norm( $name ) );
		$ids  = array();
		foreach ( $site['menu_items'] as $id => $mi ) {
			if ( '' !== $want && $mi['stem'] === $want ) {
				$ids[] = $id;
			}
		}
		if ( $ids ) {
			$first        = $site['candidates'][ $site['by_menu'][ $ids[0] ] ];
			$row['match'] = self::describe( $first, $site );
			$row['menus'] = self::menu_paths( $ids, $site );
			$live         = false;
			foreach ( $ids as $id ) {
				$live = $live || ! self::is_placeholder( $site['menu_items'][ $id ]['url'] );
			}
			return self::check_link_target( $row, $live );
		}
		$links = self::nav_links_for( null, $name, $site );
		if ( $links ) {
			$row['match'] = array(
				'kind'   => 'Link',
				'label'  => sprintf( 'Link "%s"', $links[0]['text'] ),
				'detail' => 'In the home page\'s header or footer, not in Appearance > Menus',
				'edit'   => '',
				'view'   => $links[0]['placeholder'] ? '' : $links[0]['url'],
			);
			$row['menus'] = self::link_paths( $links );
			$live         = false;
			foreach ( $links as $link ) {
				$live = $live || ! $link['placeholder'];
			}
			return self::check_link_target( $row, $live );
		}

		$missing = sprintf( 'No menu item or header or footer link named "%s".', $name );
		if ( 'link' === $row['kind'] ) {
			$missing .= ' The SSP says it links to another site.';
		}
		$found = self::find( $name, $site, self::PREFER['menu'] );
		if ( $found ) {
			$row['match']  = self::describe( $found[0], $site );
			$row['status'] = 'check';
		} else {
			$row['status'] = 'missing';
		}
		$row['issues'][] = $missing;
		return $row;
	}

	/**
	 * A drop-down or heading can link nowhere, but a link to another site must go somewhere.
	 */
	private static function check_link_target( $row, $live ) {
		if ( 'link' === $row['kind'] && ! $live ) {
			$row['status']   = 'check';
			$row['issues'][] = 'Its link goes nowhere (#). The SSP says it links to another site.';
		}
		return $row;
	}

	/**
	 * Problems with a page or post that matched: not published, wrong template, empty.
	 */
	private static function post_issues( $c, $item, $site ) {
		$issues = array();
		if ( 'publish' !== $c['status'] ) {
			$status   = get_post_status_object( $c['status'] );
			$issues[] = sprintf( 'Status is %s.', $status ? $status->label : $c['status'] );
		}

		if ( 'page' === $c['type'] ) {
			$target = self::editor_target( $item['editor'], $site );
			$type   = $target ? $target['type'] : '';
			if ( 'template' === $type ) {
				$current = isset( $site['page_templates'][ $c['id'] ] ) ? $site['page_templates'][ $c['id'] ] : '';
				if ( $current !== $target['file'] ) {
					$label    = isset( $site['templates'][ $current ] ) ? $site['templates'][ $current ] : ( '' === $current || 'default' === $current ? 'Default' : $current );
					$issues[] = sprintf( 'Uses the %s template. The SSP page editor is "%s".', $label, $item['editor'] );
				}
			} elseif ( 'front' === $type && $c['id'] !== $site['front'] ) {
				$issues[] = 'Not set as the front page (Settings > Reading).';
			} elseif ( 'posts' === $type && $c['id'] !== $site['posts_page'] ) {
				$issues[] = 'Not set as the posts page (Settings > Reading).';
			}
		}

		if ( preg_match( '/populat/i', $item['status'] ) && self::looks_empty( $c['id'] ) ) {
			$issues[] = sprintf( 'Looks empty, but the SSP status is "%s".', $item['status'] );
		}
		return $issues;
	}

	/**
	 * No text, media or ACF values. ACF stores a "_name" => "field_..." reference
	 * beside every value, which tells its values apart from other plugins' meta.
	 */
	private static function looks_empty( $id ) {
		$post = get_post( $id );
		if ( ! $post ) {
			return false;
		}
		$content = preg_replace( '/<!--.*?-->/s', '', $post->post_content );
		if ( '' !== trim( wp_strip_all_tags( $content ) ) || preg_match( '/<(img|iframe|video|embed|object)\b/i', $content ) ) {
			return false;
		}
		$meta = get_post_meta( $id );
		foreach ( (array) $meta as $key => $values ) {
			$ref = isset( $meta[ '_' . $key ][0] ) ? (string) $meta[ '_' . $key ][0] : '';
			if ( 0 !== strpos( $ref, 'field_' ) ) {
				continue;
			}
			$value = maybe_unserialize( $values[0] );
			if ( '0' !== $value && QA_Kit_Context::has_content( $value ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The page editor without its mockup number: "2-Flexible Layout" is "Flexible Layout".
	 */
	private static function editor_name( $editor ) {
		return trim( preg_replace( '/^\s*\d+\s*[-.):]?\s*/', '', (string) $editor ) );
	}

	/**
	 * What a page editor means on the site: the front page, the posts page or a page template.
	 *
	 * @return array|null Type (front, posts, template or none) and details.
	 */
	private static function editor_target( $editor, $site ) {
		$name = self::editor_name( $editor );
		$norm = self::norm( $name );
		if ( '' === $norm ) {
			return null;
		}
		if ( in_array( $norm, array( 'home', 'homepage', 'front' ), true ) ) {
			return array( 'type' => 'front' );
		}
		if ( in_array( $norm, array( 'blog', 'news', 'posts' ), true ) ) {
			return array( 'type' => 'posts' );
		}
		$stem = self::stem( $norm );
		foreach ( $site['templates'] as $file => $label ) {
			if ( self::stem( self::norm( $label ) ) === $stem ) {
				return array(
					'type'  => 'template',
					'file'  => $file,
					'label' => $label,
				);
			}
		}
		return array(
			'type'  => 'none',
			'label' => $name,
		);
	}

	/**
	 * Each page editor in the SSP and what it is on the site.
	 */
	private static function editors( $rows, $site ) {
		$out = array();
		foreach ( $rows as $row ) {
			$item = $row['item'];
			if ( '' === $item['editor'] || 'duplicate' === $row['status'] ) {
				continue;
			}
			if ( ! isset( $out[ $item['editor'] ] ) ) {
				$out[ $item['editor'] ] = array(
					'editor' => $item['editor'],
					'rows'   => 0,
				);
			}
			$out[ $item['editor'] ]['rows']++;
		}

		foreach ( $out as $editor => $entry ) {
			$target = self::editor_target( $editor, $site );
			if ( ! $target ) {
				unset( $out[ $editor ] );
				continue;
			}
			$ok = true;
			switch ( $target['type'] ) {
				case 'front':
					$ok   = $site['front'] && isset( $site['by_id'][ $site['front'] ] );
					$text = $ok ? sprintf( 'Front page "%s"', $site['candidates'][ $site['by_id'][ $site['front'] ] ]['title'] ) : 'No static front page is set (Settings > Reading).';
					break;
				case 'posts':
					$ok   = $site['posts_page'] && isset( $site['by_id'][ $site['posts_page'] ] );
					$text = $ok ? sprintf( 'Posts page "%s"', $site['candidates'][ $site['by_id'][ $site['posts_page'] ] ]['title'] ) : 'No posts page is set (Settings > Reading).';
					break;
				case 'template':
					$used = isset( $site['template_use'][ $target['file'] ] ) ? $site['template_use'][ $target['file'] ] : 0;
					$ok   = $used > 0;
					$text = sprintf( 'Page template "%s" (%s), used by %d %s', $target['label'], $target['file'], $used, 1 === $used ? 'page' : 'pages' );
					break;
				default:
					$ok    = null;
					$hints = self::theme_hints( $editor, $site );
					$text  = $hints
						? sprintf( 'No page template named "%s". Theme files that may build it: %s.', $target['label'], implode( ', ', $hints ) )
						: sprintf( 'No page template or theme file named like "%s": check by hand.', $target['label'] );
			}
			$out[ $editor ]['ok']   = $ok;
			$out[ $editor ]['text'] = $text;
		}
		return array_values( $out );
	}

	/*
	 * The site's pages, menus, post types, terms and templates.
	 */

	/**
	 * Everything a row can match, indexed by normalized name.
	 */
	private static function site() {
		global $wpdb;

		$site = array(
			'candidates'     => array(),
			'exact'          => array(),
			'stems'          => array(),
			'by_id'          => array(),
			'by_term'        => array(),
			'by_type'        => array(),
			'by_menu'        => array(),
			'menu_items'     => array(),
			'templates'      => wp_get_theme()->get_page_templates( null, 'page' ),
			'page_templates' => array(),
			'template_use'   => array(),
			'theme_files'    => self::theme_files(),
			'nav_links'      => array(),
			'nav_error'      => null,
			'front'          => 0,
			'posts_page'     => 0,
		);
		$links = self::fetch_nav_links();
		if ( is_wp_error( $links ) ) {
			$site['nav_error'] = $links;
		} else {
			$site['nav_links'] = $links;
		}
		if ( 'page' === get_option( 'show_on_front' ) ) {
			$site['front']      = (int) get_option( 'page_on_front' );
			$site['posts_page'] = (int) get_option( 'page_for_posts' );
		}

		// Post types. Entries of public custom post types can be pages in the SSP too ("Industries" as a post type).
		$entry_types = array( 'page' );
		$skip_types  = array( 'page', 'attachment', 'wp_block', 'wp_navigation', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_font_family', 'wp_font_face' );
		foreach ( get_post_types( array( 'show_ui' => true ), 'objects' ) as $type ) {
			if ( in_array( $type->name, $skip_types, true ) || 0 === strpos( $type->name, 'acf-' ) || ( $type->_builtin && 'post' !== $type->name ) ) {
				continue;
			}
			$slug = is_array( $type->rewrite ) && ! empty( $type->rewrite['slug'] ) ? basename( $type->rewrite['slug'] ) : '';

			$site['by_type'][ $type->name ] = self::add(
				$site,
				array(
					'type'  => 'post_type',
					'name'  => $type->name,
					'title' => $type->label,
					'names' => array( $type->label, $type->labels->singular_name, $type->labels->menu_name, str_replace( '-', ' ', $slug ) ),
				)
			);
			if ( $type->public && ! $type->_builtin ) {
				$entry_types[] = $type->name;
			}
		}

		// Pages and entries of public custom post types, in any status but trash.
		$test     = class_exists( 'QA_Kit_Test_Page' ) ? QA_Kit_Test_Page::page() : null;
		$statuses = array( 'publish', 'future', 'draft', 'pending', 'private' );
		$posts    = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT ID, post_title, post_name, post_type, post_status FROM {$wpdb->posts} WHERE post_type IN (" . implode( ',', array_fill( 0, count( $entry_types ), '%s' ) ) . ') AND post_status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ') ORDER BY menu_order, ID', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders
				array_merge( $entry_types, $statuses )
			)
		);
		foreach ( (array) $posts as $post ) {
			if ( $test && (int) $post->ID === $test->ID ) {
				continue;
			}
			$site['by_id'][ (int) $post->ID ] = self::add(
				$site,
				array(
					'type'      => 'page' === $post->post_type ? 'page' : 'post',
					'id'        => (int) $post->ID,
					'post_type' => $post->post_type,
					'title'     => $post->post_title,
					'status'    => $post->post_status,
					'names'     => array( $post->post_title, str_replace( '-', ' ', urldecode( $post->post_name ) ) ),
				)
			);
		}

		$assigned = $wpdb->get_results( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_page_template'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery
		foreach ( (array) $assigned as $meta ) {
			$id = (int) $meta->post_id;
			if ( isset( $site['by_id'][ $id ] ) && 'page' === $site['candidates'][ $site['by_id'][ $id ] ]['type'] ) {
				$site['page_templates'][ $id ] = $meta->meta_value;
				$site['template_use'][ $meta->meta_value ] = ( isset( $site['template_use'][ $meta->meta_value ] ) ? $site['template_use'][ $meta->meta_value ] : 0 ) + 1;
			}
		}

		// Taxonomies, and terms of public ones. Category and tag terms only half count: they are blog filing.
		$taxonomies = array();
		foreach ( get_taxonomies( array( 'show_ui' => true ), 'objects' ) as $tax ) {
			if ( in_array( $tax->name, array( 'nav_menu', 'link_category', 'post_format', 'wp_pattern_category' ), true ) ) {
				continue;
			}
			self::add(
				$site,
				array(
					'type'  => 'taxonomy',
					'name'  => $tax->name,
					'title' => $tax->label,
					'names' => array( $tax->label, $tax->labels->singular_name ),
				)
			);
			if ( $tax->public ) {
				$taxonomies[ $tax->name ] = $tax;
			}
		}
		$terms = $taxonomies ? get_terms(
			array(
				'taxonomy'               => array_keys( $taxonomies ),
				'hide_empty'             => false,
				'number'                 => 5000,
				'update_term_meta_cache' => false,
			)
		) : array();
		foreach ( is_wp_error( $terms ) ? array() : $terms as $term ) {
			$tax = $taxonomies[ $term->taxonomy ];

			$site['by_term'][ $term->taxonomy . ':' . $term->term_id ] = self::add(
				$site,
				array(
					'type'      => 'term',
					'id'        => (int) $term->term_id,
					'taxonomy'  => $term->taxonomy,
					'tax_label' => $tax->labels->singular_name,
					'count'     => (int) $term->count,
					'title'     => $term->name,
					'weak'      => (bool) $tax->_builtin,
					'names'     => array( $term->name, str_replace( '-', ' ', urldecode( $term->slug ) ) ),
				)
			);
		}

		foreach ( $site['templates'] as $file => $label ) {
			self::add(
				$site,
				array(
					'type'  => 'template',
					'file'  => $file,
					'title' => $label,
					'names' => array( $label ),
				)
			);
		}

		// Menu items, with their menu, location and parents.
		$locations  = array();
		$registered = get_registered_nav_menus();
		foreach ( (array) get_nav_menu_locations() as $location => $menu_id ) {
			if ( $menu_id ) {
				$locations[ $menu_id ][] = isset( $registered[ $location ] ) ? $registered[ $location ] : $location;
			}
		}
		foreach ( wp_get_nav_menus() as $menu ) {
			$items = wp_get_nav_menu_items( $menu->term_id );
			if ( ! $items ) {
				continue;
			}
			$label = $menu->name . ( isset( $locations[ $menu->term_id ] ) ? ' (' . implode( ', ', $locations[ $menu->term_id ] ) . ')' : '' );
			foreach ( $items as $mi ) {
				if ( ! empty( $mi->_invalid ) ) {
					continue;
				}
				$title = trim( wp_strip_all_tags( $mi->title ) );

				$site['menu_items'][ (int) $mi->ID ] = array(
					'menu'      => $label,
					'menu_id'   => (int) $menu->term_id,
					'title'     => $title,
					'stem'      => self::stem( self::norm( $title ) ),
					'parent'    => (int) $mi->menu_item_parent,
					'type'      => $mi->type,
					'object'    => $mi->object,
					'object_id' => (int) $mi->object_id,
					'url'       => $mi->url,
				);
			}
		}
		// Block themes keep navigation in blocks: without the home page's links there is nothing to check.
		$site['menus_checked'] = $site['menu_items'] || $site['nav_links'] || ! ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() );

		foreach ( $site['menu_items'] as $id => $mi ) {
			$ancestors = array();
			$parent    = $mi['parent'];
			for ( $depth = 0; $parent && isset( $site['menu_items'][ $parent ] ) && $depth < 10; $depth++ ) {
				$ancestors[] = $site['menu_items'][ $parent ]['title'];
				$parent      = $site['menu_items'][ $parent ]['parent'];
			}
			$site['menu_items'][ $id ]['ancestors'] = $ancestors;
			$site['menu_items'][ $id ]['path']      = implode( ' > ', array_merge( array( $mi['menu'] ), array_reverse( $ancestors ), array( $mi['title'] ) ) );

			$target = null;
			if ( 'post_type' === $mi['type'] && isset( $site['by_id'][ $mi['object_id'] ] ) ) {
				$target = $site['by_id'][ $mi['object_id'] ];
			} elseif ( 'taxonomy' === $mi['type'] && isset( $site['by_term'][ $mi['object'] . ':' . $mi['object_id'] ] ) ) {
				$target = $site['by_term'][ $mi['object'] . ':' . $mi['object_id'] ];
			} elseif ( 'post_type_archive' === $mi['type'] && isset( $site['by_type'][ $mi['object'] ] ) ) {
				$target = $site['by_type'][ $mi['object'] ];
			}

			$site['by_menu'][ $id ] = self::add(
				$site,
				array(
					'type'    => 'menu',
					'id'      => $id,
					'menu_id' => $mi['menu_id'],
					'title'   => $mi['title'],
					'url'     => $mi['url'],
					'target'  => $target,
					'names'   => array( $mi['title'] ),
				)
			);
		}

		return $site;
	}

	/**
	 * Add something a row can match, and index its names.
	 *
	 * @return int Its index in $site['candidates'].
	 */
	private static function add( &$site, $candidate ) {
		$candidate += array(
			'target' => null,
			'weak'   => false,
			'status' => 'publish',
		);
		$norms      = array();
		$stems      = array();
		foreach ( $candidate['names'] as $name ) {
			$norm = self::norm( (string) $name );
			if ( '' !== $norm ) {
				$norms[ $norm ]               = true;
				$stems[ self::stem( $norm ) ] = true;
			}
		}
		unset( $candidate['names'] );
		$candidate['stems'] = array_keys( $stems );

		$i                        = count( $site['candidates'] );
		$site['candidates'][ $i ] = $candidate;
		foreach ( array_keys( $norms ) as $norm ) {
			$site['exact'][ $norm ][] = $i;
		}
		foreach ( $candidate['stems'] as $stem ) {
			$site['stems'][ $stem ][] = $i;
		}
		return $i;
	}

	/**
	 * Best match for a name: the same name, then the same with plurals ignored,
	 * then a close spelling. Ties go to the kind of thing the row expects, then
	 * to published content.
	 *
	 * @param string   $name   Name from the SSP.
	 * @param array    $site   From site().
	 * @param string[] $prefer Candidate types, best first.
	 * @return array|null Candidate, score, the name that matched, and the menu item it was found through.
	 */
	private static function find( $name, $site, $prefer ) {
		$norm = self::norm( $name );
		if ( '' === $norm ) {
			return null;
		}
		$stem   = self::stem( $norm );
		$scores = array();
		foreach ( isset( $site['exact'][ $norm ] ) ? $site['exact'][ $norm ] : array() as $i ) {
			$scores[ $i ] = 1.0;
		}
		foreach ( isset( $site['stems'][ $stem ] ) ? $site['stems'][ $stem ] : array() as $i ) {
			if ( ! isset( $scores[ $i ] ) ) {
				$scores[ $i ] = 0.95;
			}
		}
		if ( ! $scores ) {
			$len = strlen( $stem );
			foreach ( $site['candidates'] as $i => $c ) {
				foreach ( $c['stems'] as $other ) {
					$max = max( $len, strlen( $other ) );
					if ( $max > 255 || abs( $len - strlen( $other ) ) > $max * 0.15 ) {
						continue;
					}
					$score = ( 1 - levenshtein( $stem, $other ) / $max ) * 0.9;
					if ( $score >= 0.765 && ( ! isset( $scores[ $i ] ) || $score > $scores[ $i ] ) ) {
						$scores[ $i ] = $score;
					}
				}
			}
		}
		if ( ! $scores ) {
			return null;
		}

		$rank = array_flip( $prefer );
		$best = null;
		foreach ( $scores as $i => $score ) {
			$c    = $site['candidates'][ $i ];
			$sort = array( -$score, isset( $rank[ $c['type'] ] ) ? $rank[ $c['type'] ] : 99, $c['weak'] ? 1 : 0, 'publish' === $c['status'] ? 0 : 1, $i );
			if ( null === $best || $sort < $best[0] ) {
				$best = array( $sort, $i, $score );
			}
		}

		$c     = $site['candidates'][ $best[1] ];
		$title = $c['title'];
		$via   = '';
		if ( 'menu' === $c['type'] && null !== $c['target'] && 'menu' !== $prefer[0] ) {
			$via = $c['title'];
			$c   = $site['candidates'][ $c['target'] ];
		}

		// Other posts of the same type with this name: often a leftover copy.
		$twins = array();
		if ( 'page' === $c['type'] || 'post' === $c['type'] ) {
			foreach ( $scores as $i => $score ) {
				$other = $site['candidates'][ $i ];
				if ( $score >= 0.95 && $other['type'] === $c['type'] && $other['post_type'] === $c['post_type'] && $other['id'] !== $c['id'] ) {
					$status  = get_post_status_object( $other['status'] );
					$twins[] = sprintf( '#%d "%s"%s', $other['id'], $other['title'], 'publish' === $other['status'] ? '' : ' (' . ( $status ? $status->label : $other['status'] ) . ')' );
				}
			}
		}
		return array( $c, $best[2], $title, $via, $twins );
	}

	/**
	 * Path of a match's URL on this site ("/contact"), for comparing with links.
	 */
	private static function target_path( $c ) {
		$url = '';
		if ( ( 'page' === $c['type'] || 'post' === $c['type'] ) && 'publish' === $c['status'] ) {
			$url = get_permalink( $c['id'] );
		} elseif ( 'term' === $c['type'] ) {
			$url = get_term_link( $c['id'], $c['taxonomy'] );
		} elseif ( 'post_type' === $c['type'] ) {
			$url = get_post_type_archive_link( $c['name'] );
		}
		$path = is_string( $url ) ? self::url_path( $url ) : '';
		return '/' === $path ? '' : $path;
	}

	/**
	 * Path of a URL on this site, lowercase without a trailing slash. Empty for
	 * other sites and for "#" links.
	 */
	private static function url_path( $url ) {
		$url = trim( html_entity_decode( (string) $url, ENT_QUOTES, 'UTF-8' ) );
		if ( self::is_placeholder( $url ) ) {
			return '';
		}
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( $host && strtolower( $host ) !== strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ) {
			return '';
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( '' !== $path && '/' !== $path[0] ) {
			$path = untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ) . '/' . $path;
		}
		return '/' . strtolower( trim( rawurldecode( $path ), '/' ) );
	}

	/**
	 * A link that goes nowhere: empty, "#" or javascript:.
	 */
	private static function is_placeholder( $url ) {
		$url = trim( (string) $url );
		return '' === $url || '#' === $url || 0 === stripos( $url, 'javascript:' );
	}

	/**
	 * Menu items that link to a match, or have the row's name.
	 *
	 * @return int[] Menu item IDs.
	 */
	private static function menu_items_for( $c, $name, $site ) {
		$want = self::stem( self::norm( $name ) );
		$path = self::target_path( $c );

		$ids = array();
		foreach ( $site['menu_items'] as $id => $mi ) {
			switch ( $c['type'] ) {
				case 'page':
				case 'post':
					$hit = 'post_type' === $mi['type'] && $mi['object_id'] === $c['id'];
					break;
				case 'term':
					$hit = 'taxonomy' === $mi['type'] && $mi['object_id'] === $c['id'] && $mi['object'] === $c['taxonomy'];
					break;
				case 'post_type':
					$hit = 'post_type_archive' === $mi['type'] && $mi['object'] === $c['name'];
					break;
				default:
					$hit = false;
			}
			if ( ! $hit && 'custom' === $mi['type'] && '' !== $path ) {
				$hit = self::url_path( $mi['url'] ) === $path;
			}
			if ( ! $hit && '' !== $mi['stem'] ) {
				$hit = $mi['stem'] === $want || in_array( $mi['stem'], $c['stems'], true );
			}
			if ( $hit ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	private static function menu_paths( $ids, $site ) {
		$paths = array();
		foreach ( $ids as $id ) {
			$paths[] = $site['menu_items'][ $id ]['path'];
		}
		return array_values( array_unique( $paths ) );
	}

	/**
	 * Whether any of the menu items sits under an item with this name.
	 */
	private static function under( $ids, $parent_name, $site ) {
		$want = self::stem( self::norm( $parent_name ) );
		foreach ( $ids as $id ) {
			foreach ( $site['menu_items'][ $id ]['ancestors'] as $title ) {
				if ( self::stem( self::norm( $title ) ) === $want ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Links in the home page's header, footer and navigation, as a visitor sees
	 * them. Catches what Appearance > Menus does not: buttons and links set in
	 * ACF or the Customizer, links in theme code, and block theme navigation.
	 *
	 * The page is loaded with the current user's cookies, like Site Health's
	 * loopback test, so it works behind a coming-soon page.
	 *
	 * @return array[]|WP_Error Links with their text, URL, path and where they are.
	 */
	private static function fetch_nav_links() {
		if ( ! class_exists( 'DOMDocument' ) ) {
			return new WP_Error( 'qa_kit_no_dom', 'the PHP DOM extension is missing' );
		}
		// The login cookies and password only go to the host they came from. A home URL on
		// another host (WordPress in a subdomain) is read as a logged-out visitor.
		$same_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) === strtolower( (string) wp_parse_url( admin_url(), PHP_URL_HOST ) );
		$headers   = array( 'Cache-Control' => 'no-cache' );
		if ( $same_host && isset( $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'] ) ) {
			$headers['Authorization'] = 'Basic ' . base64_encode( wp_unslash( $_SERVER['PHP_AUTH_USER'] ) . ':' . wp_unslash( $_SERVER['PHP_AUTH_PW'] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions, WordPress.Security.ValidatedSanitizedInput -- Passed on as is, like Site Health.
		}
		$response = wp_remote_get(
			home_url( '/' ),
			array(
				'timeout'   => 10,
				'cookies'   => $same_host ? wp_unslash( $_COOKIE ) : array(),
				'headers'   => $headers,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core filter.
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return new WP_Error( 'qa_kit_http', sprintf( 'the home page returned HTTP %d', $code ) );
		}
		return self::nav_links( wp_remote_retrieve_body( $response ) );
	}

	/**
	 * Links in a page's header, footer and navigation, outside its main content
	 * and the admin bar.
	 *
	 * @param string $html Page HTML.
	 * @return array[]
	 */
	public static function nav_links( $html ) {
		$errors = libxml_use_internal_errors( true );
		$doc    = new DOMDocument();
		$doc->loadHTML( '<?xml encoding="utf-8"?>' . $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $errors );

		$xpath = new DOMXPath( $doc );
		$areas = '//*[self::header or self::footer or self::nav or @role="navigation" or @role="banner" or @role="contentinfo"]';
		$skip  = '[not(ancestor-or-self::*[@id="wpadminbar"])]';
		$nodes = $xpath->query( $areas . '[not(ancestor::main)]' . $skip . '//a' );
		if ( ! $nodes->length ) {
			$nodes = $xpath->query( $areas . $skip . '//a' );
		}

		$links = array();
		foreach ( $nodes as $a ) {
			$text = trim( preg_replace( '/\s+/u', ' ', $a->textContent ) );
			if ( '' === $text ) {
				$text = trim( $a->getAttribute( 'aria-label' ) );
			}
			if ( '' === $text ) {
				continue;
			}

			// Where it is: the nearest labelled container ("Main menu"), else Footer or Header.
			$where = '';
			$area  = '';
			for ( $node = $a->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
				if ( '' === $where && $node->getAttribute( 'aria-label' ) ) {
					$where = $node->getAttribute( 'aria-label' );
				}
				if ( 'footer' === $node->nodeName || 'contentinfo' === $node->getAttribute( 'role' ) ) {
					$area = 'Footer';
				} elseif ( '' === $area && ( 'header' === $node->nodeName || 'banner' === $node->getAttribute( 'role' ) ) ) {
					$area = 'Header';
				}
			}
			$where = '' !== $where ? $where : ( '' !== $area ? $area : 'Navigation' );
			$href  = trim( $a->getAttribute( 'href' ) );

			$links[ $where . '|' . $text . '|' . $href ] = array(
				'text'        => $text,
				'stem'        => self::stem( self::norm( $text ) ),
				'url'         => $href,
				'path'        => self::url_path( $href ),
				'placeholder' => self::is_placeholder( $href ),
				'where'       => $where,
			);
		}
		return array_values( $links );
	}

	/**
	 * Header and footer links that go to a match, or have the row's name.
	 *
	 * @param array|null $c    Match, or null to look by name only.
	 * @param string     $name Name from the SSP.
	 * @param array      $site From site().
	 */
	private static function nav_links_for( $c, $name, $site ) {
		$want = self::stem( self::norm( $name ) );
		$path = $c ? self::target_path( $c ) : '';
		$hits = array();
		foreach ( $site['nav_links'] as $link ) {
			if ( ( '' !== $path && $link['path'] === $path )
				|| ( '' !== $link['stem'] && ( $link['stem'] === $want || ( $c && in_array( $link['stem'], $c['stems'], true ) ) ) ) ) {
				$hits[] = $link;
			}
		}
		return $hits;
	}

	private static function link_paths( $links ) {
		$paths = array();
		foreach ( $links as $link ) {
			$paths[] = sprintf( 'Home page %s > %s%s', $link['where'], $link['text'], $link['placeholder'] ? sprintf( ' (links to "%s")', $link['url'] ) : '' );
		}
		return array_values( array_unique( $paths ) );
	}

	/**
	 * The theme's template files: root PHP files that are not partials, and page templates.
	 *
	 * @return string[] Relative path => label.
	 */
	private static function theme_files() {
		$files    = array();
		$partials = array( 'functions.php', 'header.php', 'footer.php', 'sidebar.php', 'comments.php', 'searchform.php' );
		foreach ( array_unique( array( get_stylesheet_directory(), get_template_directory() ) ) as $dir ) {
			foreach ( (array) glob( trailingslashit( $dir ) . '*.php' ) as $file ) {
				if ( ! in_array( basename( $file ), $partials, true ) ) {
					$files[ basename( $file ) ] = basename( $file );
				}
			}
		}
		foreach ( wp_get_theme()->get_page_templates( null, 'page' ) as $file => $label ) {
			$files[ $file ] = sprintf( '%s ("%s" template)', $file, $label );
		}
		return $files;
	}

	/**
	 * Theme files that may build a page editor with no page template of its
	 * name: "Product Detail" may be single-product.php, "Product Listing" may be
	 * a "Products" page template, "Article" may be single-post.php.
	 *
	 * @param string $editor Page editor from the SSP.
	 * @param array  $site   From site().
	 * @return string[] Up to three file labels, most specific first.
	 */
	private static function theme_hints( $editor, $site ) {
		$single  = array( 'detail', 'single', 'article', 'post', 'profile', 'entry' );
		$list    = array( 'listing', 'list', 'archive', 'category', 'index', 'grid' );
		$words   = array_filter( explode( ' ', self::stem( self::norm( self::editor_name( $editor ) ) ) ), 'strlen' );
		$role    = array_intersect( $words, $single ) ? 'single' : ( array_intersect( $words, $list ) ? 'list' : '' );
		$subject = array_diff( $words, $single, $list, array( 'page', 'template', 'layout' ) );

		$hints = array();
		foreach ( $site['theme_files'] as $file => $label ) {
			$base      = basename( $file, '.php' );
			$is_single = 0 === strpos( $base, 'single' );
			if ( ( 'single' === $role && ! $is_single ) || ( 'list' === $role && $is_single ) ) {
				continue;
			}
			if ( $subject ) {
				$parts = explode( ' ', self::stem( self::norm( str_replace( array( '-', '_' ), ' ', $base ) . ' ' . $label ) ) );
				if ( array_diff( $subject, $parts ) ) {
					continue;
				}
			} elseif ( 'single' !== $role || ! in_array( $base, array( 'single-post', 'single' ), true ) ) {
				continue;
			}
			$hints[ $label ] = strlen( $base );
		}
		arsort( $hints );
		return array_slice( array_keys( $hints ), 0, 3 );
	}

	/**
	 * Label and links for a match.
	 */
	private static function describe( $c, $site ) {
		$out = array(
			'kind'   => '',
			'label'  => '',
			'detail' => '',
			'edit'   => '',
			'view'   => '',
		);
		switch ( $c['type'] ) {
			case 'page':
			case 'post':
				$type           = get_post_type_object( $c['post_type'] );
				$out['kind']    = $type ? $type->labels->singular_name : $c['post_type'];
				$out['label']   = sprintf( '%s "%s"', $out['kind'], $c['title'] );
				$out['post_id'] = $c['id'];
				$out['edit']    = (string) get_edit_post_link( $c['id'], 'raw' );
				$out['view']    = (string) get_permalink( $c['id'] );
				if ( 'publish' !== $c['status'] ) {
					$status        = get_post_status_object( $c['status'] );
					$out['detail'] = $status ? $status->label : $c['status'];
				}
				if ( 'page' === $c['type'] && ! empty( $site['page_templates'][ $c['id'] ] ) && 'default' !== $site['page_templates'][ $c['id'] ] ) {
					$file          = $site['page_templates'][ $c['id'] ];
					$out['detail'] = trim( $out['detail'] . ', ' . ( isset( $site['templates'][ $file ] ) ? $site['templates'][ $file ] : $file ) . ' template', ', ' );
				}
				break;
			case 'term':
				$link          = get_term_link( $c['id'], $c['taxonomy'] );
				$out['kind']   = $c['tax_label'];
				$out['label']  = sprintf( '%s "%s"', $c['tax_label'], $c['title'] );
				$out['detail'] = sprintf( '%d %s', $c['count'], 1 === $c['count'] ? 'item' : 'items' );
				$out['edit']   = (string) get_edit_term_link( $c['id'], $c['taxonomy'] );
				$out['view']   = is_wp_error( $link ) ? '' : $link;
				break;
			case 'post_type':
				$out['kind']   = 'Post type';
				$out['label']  = sprintf( 'Post type "%s"', $c['title'] );
				$out['detail'] = $c['name'];
				$out['edit']   = admin_url( 'edit.php?post_type=' . $c['name'] );
				$out['view']   = (string) get_post_type_archive_link( $c['name'] );
				break;
			case 'taxonomy':
				$out['kind']   = 'Taxonomy';
				$out['label']  = sprintf( 'Taxonomy "%s"', $c['title'] );
				$out['detail'] = $c['name'];
				$out['edit']   = admin_url( 'edit-tags.php?taxonomy=' . $c['name'] );
				break;
			case 'template':
				$out['kind']   = 'Page template';
				$out['label']  = sprintf( 'Page template "%s"', $c['title'] );
				$out['detail'] = $c['file'];
				break;
			case 'menu':
				$out['kind']  = 'Menu item';
				$out['label'] = sprintf( 'Menu item "%s"', $c['title'] );
				$out['edit']  = admin_url( 'nav-menus.php?action=edit&menu=' . $c['menu_id'] );
				$out['view']  = (string) $c['url'];
				break;
		}
		return $out;
	}

	/*
	 * Comparing names.
	 */

	/**
	 * Lowercase words without accents, punctuation, bracketed asides or filler words.
	 */
	public static function norm( $text ) {
		$text  = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' );
		$text  = strtolower( remove_accents( $text ) );
		$text  = preg_replace( '/\([^)]*\)/', ' ', $text );
		$words = preg_split( '/[^a-z0-9]+/', $text, -1, PREG_SPLIT_NO_EMPTY );
		$kept  = array();
		foreach ( $words as $word ) {
			if ( ! in_array( $word, self::FILLER, true ) ) {
				$kept[] = isset( self::SPELLING[ $word ] ) ? self::SPELLING[ $word ] : $word;
			}
		}
		return implode( ' ', $kept ? $kept : $words );
	}

	/**
	 * Singular form of each word, roughly: "Accessories" and "Accessory" compare equal.
	 */
	public static function stem( $norm ) {
		$words = explode( ' ', $norm );
		foreach ( $words as $i => $word ) {
			$len = strlen( $word );
			if ( $len > 4 && 'ies' === substr( $word, -3 ) ) {
				$words[ $i ] = substr( $word, 0, -3 ) . 'y';
			} elseif ( $len > 3 && 's' === substr( $word, -1 ) && ! in_array( substr( $word, -2 ), array( 'ss', 'us', 'is' ), true ) ) {
				$words[ $i ] = substr( $word, 0, -1 );
			}
		}
		return implode( ' ', $words );
	}

	/*
	 * Prompt for an AI agent.
	 */

	/**
	 * The "Site structure review" prompt from the prompts folder (a theme can
	 * override it), followed by the report, for an AI agent working in the
	 * project's code.
	 *
	 * @param array $report Result of report().
	 */
	public static function prompt( $report ) {
		$prompts = QA_Kit_Prompts::all();
		$body    = isset( $prompts['site-structure'] ) ? $prompts['site-structure']['body'] : '# Site structure review';
		return $body . "\n\n---\n\n" . self::to_markdown( $report );
	}

	/**
	 * Where things are, so an agent can find the code: theme folder, page templates and plugins.
	 */
	private static function site_context() {
		$theme  = wp_get_theme();
		$parent = $theme->parent();
		$lines  = array(
			'- Site: ' . home_url( '/' ),
			sprintf( '- Theme: %s, in `%s`', $theme->get( 'Name' ), QA_Kit_Context::relative_path( get_stylesheet_directory() ) ),
		);
		if ( $parent ) {
			$lines[] = sprintf( '- Parent theme: %s, in `%s`', $parent->get( 'Name' ), QA_Kit_Context::relative_path( get_template_directory() ) );
		}
		$templates = array();
		foreach ( $theme->get_page_templates( null, 'page' ) as $file => $label ) {
			$templates[] = sprintf( '%s (`%s`)', $label, $file );
		}
		if ( $templates ) {
			$lines[] = '- Page templates: ' . implode( ', ', $templates );
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all     = get_plugins();
		$plugins = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			$plugins[] = isset( $all[ $file ]['Name'] ) ? $all[ $file ]['Name'] : $file;
		}
		if ( $plugins ) {
			sort( $plugins );
			$lines[] = '- Active plugins: ' . implode( ', ', $plugins );
		}
		return $lines;
	}

	/**
	 * The report as markdown.
	 *
	 * @param array $report Result of report().
	 */
	public static function to_markdown( $report ) {
		$s   = $report['summary'];
		$out = array(
			'## Site structure check',
			'',
			sprintf(
				'Compared the Site Structure Proposal "%s" (uploaded %s) with %s on %s.',
				$report['file'],
				wp_date( 'Y-m-d', $report['uploaded'] ),
				home_url( '/' ),
				wp_date( 'Y-m-d H:i', isset( $report['checked'] ) ? $report['checked'] : null )
			),
			sprintf(
				'%d missing, %d to check, %d to verify by hand, %d found, %d reviewed, %d out of scope.',
				$s['missing'],
				$s['check'],
				$s['manual'],
				$s['found'],
				$s['reviewed'],
				$s['skipped']
			),
		);
		foreach ( $report['notes'] as $note ) {
			$out[] = '';
			$out[] = 'Note: ' . $note;
		}
		array_push( $out, '', '### Site', '' );
		$out = array_merge( $out, self::site_context() );

		if ( $report['editors'] ) {
			array_push( $out, '', '### Page editors', '', '| Page editor | SSP rows | On the site |', '| --- | --- | --- |' );
			foreach ( $report['editors'] as $editor ) {
				$out[] = self::md_row( array( $editor['editor'], $editor['rows'], ( false === $editor['ok'] ? 'Problem: ' : '' ) . $editor['text'] ) );
			}
		}

		$groups = array(
			'missing'  => array( '### Missing', '| SSP row | Kind | Problem |' ),
			'check'    => array( '### To check', '| SSP row | On the site | Problem |' ),
		);
		foreach ( $groups as $status => $heading ) {
			$rows = self::rows_with( $report['rows'], $status );
			if ( ! $rows ) {
				continue;
			}
			array_push( $out, '', $heading[0], '', $heading[1], '| --- | --- | --- |' );
			foreach ( $rows as $row ) {
				$middle = 'missing' === $status ? self::KIND_LABELS[ $row['kind'] ] : self::md_match( $row );
				$out[]  = self::md_row( array( self::md_path( $row ), $middle, implode( ' ', $row['issues'] ) ) );
			}
		}

		$manual = self::rows_with( $report['rows'], 'manual' );
		if ( $manual ) {
			array_push( $out, '', '### Verify by hand', '' );
			foreach ( $manual as $row ) {
				$out[] = sprintf( '#### %s (%s)', self::md_path( $row ), self::SECTION_LABELS[ $row['item']['section'] ] );
				$out[] = '';
				if ( 'manual' !== $row['kind'] ) {
					$out[] = implode( ' ', $row['issues'] );
					$out[] = '';
				}
				$out[] = '' !== $row['item']['notes'] ? self::md_quote( $row['item']['notes'] ) : '> No notes in the SSP.';
				$out[] = '';
			}
		}

		$pages = array();
		foreach ( $report['rows'] as $row ) {
			if ( $row['sections'] && $row['match'] && in_array( $row['status'], array( 'found', 'check', 'reviewed' ), true ) ) {
				$pages[] = $row;
			}
		}
		if ( $pages ) {
			array_push( $out, '', '### Sections to verify on built pages', '', 'Each page should have the numbered sections its SSP notes describe.', '' );
			foreach ( $pages as $row ) {
				$out[] = sprintf( '#### %s: %s%s', self::md_path( $row ), self::md_match( $row ), $row['match']['view'] ? ' ' . $row['match']['view'] : '' );
				$out[] = '';
				foreach ( $row['sections'] as $section ) {
					$out[] = $section['line'];
				}
				$out[] = '';
			}
		}

		$done = array_merge( self::rows_with( $report['rows'], 'reviewed' ), self::rows_with( $report['rows'], 'skipped' ) );
		if ( $done ) {
			array_push( $out, '', '### Reviewed and out of scope (no action needed)', '' );
			foreach ( $done as $row ) {
				$out[] = '- ' . self::md_path( $row ) . ': ' . ( 'reviewed' === $row['status'] ? 'reviewed by the team (was ' . strtolower( self::STATUSES[ $row['was'] ] ) . ')' : implode( ' ', $row['issues'] ) );
			}
		}

		if ( $report['unlisted'] ) {
			array_push( $out, '', '### Published pages that are not in the SSP', '' );
			foreach ( $report['unlisted'] as $page ) {
				$out[] = '- ' . $page['label'] . ' ' . $page['view'];
			}
		}

		return implode( "\n", $out );
	}

	private static function rows_with( $rows, $status ) {
		return array_values(
			array_filter(
				$rows,
				function ( $row ) use ( $status ) {
					return $status === $row['status'];
				}
			)
		);
	}

	private static function md_path( $row ) {
		$path = implode( ' > ', $row['item']['path'] );
		return $row['also'] ? $path . ' (also in the SSP as ' . implode( '; ', $row['also'] ) . ')' : $path;
	}

	private static function md_match( $row ) {
		if ( ! $row['match'] ) {
			return '';
		}
		$detail = $row['match']['detail'];
		if ( ! empty( $row['match']['post_id'] ) ) {
			$detail = trim( 'ID ' . $row['match']['post_id'] . ', ' . $detail, ', ' );
		}
		return $row['match']['label'] . ( $detail ? ' (' . $detail . ')' : '' );
	}

	private static function md_row( $cells ) {
		return '| ' . implode(
			' | ',
			array_map(
				function ( $value ) {
					return str_replace( array( '|', "\n" ), array( '\|', ' ' ), (string) $value );
				},
				$cells
			)
		) . ' |';
	}

	private static function md_quote( $text ) {
		return '> ' . str_replace( "\n", "\n> ", trim( $text ) );
	}
}
