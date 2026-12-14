<?php
/**
 * Runs when QA Kit is deleted from the Plugins screen, after WordPress asks
 * "delete QA Kit and its data?". Removes everything QA Kit saved:
 *
 * - The Flexible layout test page and its placeholder images and PDF.
 * - The Site Structure Proposal, its reviewed marks and the saved comparison.
 * - Notices waiting to be shown after a button press.
 * - The update checker's state.
 *
 * It runs on production too, where QA Kit is inert, so deleting it there also
 * clears test content copied over with the database.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// For their option names and the test page clean-up. Another copy of QA Kit may be loaded.
if ( ! class_exists( 'QA_Kit_Test_Page' ) ) {
	require_once __DIR__ . '/includes/class-qa-kit-test-page.php';
}
if ( ! class_exists( 'QA_Kit_Site_Structure' ) ) {
	require_once __DIR__ . '/includes/class-qa-kit-site-structure.php';
}

/**
 * Remove QA Kit's data from the current site.
 */
function qa_kit_uninstall_site() {
	global $wpdb;

	QA_Kit_Test_Page::delete();
	delete_option( QA_Kit_Site_Structure::OPTION );
	delete_option( QA_Kit_Site_Structure::CACHE );

	// Notices are transients named per user. With an object cache they are not in the
	// options table, but they expire within a minute anyway.
	$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_qa_kit_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_qa_kit_' ) . '%'
		)
	);
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $qa_kit_site_id ) {
		switch_to_blog( $qa_kit_site_id );
		qa_kit_uninstall_site();
		restore_current_blog();
	}
} else {
	qa_kit_uninstall_site();
}

// Plugin Update Checker keeps its last check in a network-wide option named after the slug.
delete_site_option( 'external_updates-qa-kit' );
