<?php
/**
 * Test probe for Template Audit Log. NOT part of the plugin.
 *
 * Installed alongside the plugin as a second mu-plugin by tests/run-tests.sh. Drives the same
 * REST routes the Site Editor uses and reports what the audit log recorded, as JSON checks for
 * tests/playground/assert.py. Request it with ?tal_probe=all.
 *
 * @package template-audit-log
 */

/**
 * Record one expectation.
 *
 * @param string $name     Check name.
 * @param mixed  $expected Expected value.
 * @param mixed  $actual   Observed value.
 */
function tal_test_check( $name, $expected, $actual ) {
	$GLOBALS['tal_test_checks'][] = array(
		'name'     => $name,
		'expected' => $expected,
		'actual'   => $actual,
		'pass'     => $expected === $actual,
	);
}

/**
 * Call a REST route as the given user and return the response status.
 *
 * @param string $method HTTP method.
 * @param string $route  REST route.
 * @param array  $params Request params.
 * @param int    $user   User to act as.
 * @return int|string
 */
function tal_test_request( $method, $route, $params, $user = 1 ) {
	wp_set_current_user( $user );
	$request = new WP_REST_Request( $method, $route );
	foreach ( $params as $key => $value ) {
		$request->set_param( $key, $value );
	}
	$response = rest_do_request( $request );
	return $response->is_error() ? $response->as_error()->get_error_code() : $response->get_status();
}

add_action(
	'init',
	function () {
		if ( empty( $_GET['tal_probe'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- test endpoint.
			return;
		}

		header( 'Content-Type: application/json' );

		if ( ! function_exists( 'tal_maybe_install' ) ) {
			echo wp_json_encode( array( 'error' => 'plugin not loaded' ) );
			exit;
		}

		global $wpdb;
		$table = tal_table();

		// 0. The upgrade path: a version 1 table gains the login column, and its rows survive.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . $table ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- test harness.
		$create_sql = 'CREATE TABLE ' . $table . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				logged_at datetime NOT NULL,
				event varchar(20) NOT NULL,
				post_id bigint(20) unsigned NOT NULL,
				post_type varchar(20) NOT NULL,
				slug varchar(200) NOT NULL,
				theme varchar(100) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				content_hash char(32) NOT NULL DEFAULT '',
				differs_from_file tinyint(1) DEFAULT NULL,
				PRIMARY KEY  (id)
			)";
		$wpdb->query( $create_sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- test harness, our own table.
		$insert_sql = 'INSERT INTO ' . $table . " (logged_at, event, post_id, post_type, slug, user_id, content_hash) VALUES ('2026-01-01 00:00:00', 'created', 1, 'wp_template', 'v1-row', 1, 'abc')";
		$wpdb->query( $insert_sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- test harness.
		update_option( 'tal_db_version', '1', false );
		tal_maybe_install();
		$upgraded = $wpdb->get_row( 'SELECT * FROM ' . $table . ' LIMIT 1', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- test harness.
		tal_test_check( 'upgrade_adds_the_login_column', true, is_array( $upgraded ) && array_key_exists( 'user_login', $upgraded ) );
		tal_test_check( 'upgrade_keeps_existing_rows', 'v1-row', is_array( $upgraded ) ? $upgraded['slug'] : null );
		tal_test_check( 'upgrade_records_the_new_version', TAL_DB_VERSION, get_option( 'tal_db_version' ) );

		$wpdb->query( 'DELETE FROM ' . $table ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- test harness, table name is generated.

		$rows  = function () use ( $wpdb ) {
			return $wpdb->get_results( 'SELECT * FROM ' . tal_table() . ' ORDER BY id ASC', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- test harness.
		};
		$count = function () use ( $wpdb ) {
			return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . tal_table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- test harness.
		};

		$theme = get_stylesheet();

		// A template that exists as a theme file, so "reverted" and "differs from file" apply.
		$file_template = null;
		foreach ( get_block_templates( array(), 'wp_template' ) as $candidate ) {
			if ( 'theme' === $candidate->source ) {
				$file_template = $candidate;
				break;
			}
		}
		$slug = $file_template->slug;
		$file = get_block_file_template( $theme . '//' . $slug, 'wp_template' );

		$file_route = '/wp/v2/templates/' . $theme . '//' . $slug;

		// 1. First customization: the template moves from the file into the database.
		$status  = tal_test_request(
			'POST',
			'/wp/v2/templates',
			array(
				'slug'    => $slug,
				'theme'   => $theme,
				'title'   => 'Probe',
				'content' => $file->content,
			)
		);
		$created = $rows();
		tal_test_check( 'create_status_is_201', 201, $status );
		tal_test_check( 'create_writes_one_row', 1, count( $created ) );
		tal_test_check( 'create_event_is_created', 'created', $created ? $created[0]['event'] : null );
		tal_test_check( 'create_records_theme', $theme, $created ? $created[0]['theme'] : null );
		tal_test_check( 'create_records_differs_from_file', '0', $created ? $created[0]['differs_from_file'] : null );
		tal_test_check( 'create_records_user_id', '1', $created ? $created[0]['user_id'] : null );
		tal_test_check( 'acting_user_recorded', 'admin', $created ? ( $created[0]['user_login'] ?? null ) : null );
		$template_id = $created ? (int) $created[0]['post_id'] : 0;

		// 2. A real edit.
		$status     = tal_test_request( 'PUT', $file_route, array( 'content' => $file->content . '<!-- wp:paragraph --><p>probe</p><!-- /wp:paragraph -->' ) );
		$after_edit = $rows();
		$last_edit  = $after_edit[ count( $after_edit ) - 1 ];
		tal_test_check( 'update_status_is_200', 200, $status );
		tal_test_check( 'update_writes_one_row', 2, count( $after_edit ) );
		tal_test_check( 'update_event_is_updated', 'updated', $last_edit['event'] );
		tal_test_check( 'update_records_differs_from_file', '1', $last_edit['differs_from_file'] );

		// 3. A save that changes nothing is not an audit event.
		$saved  = $wpdb->get_var( $wpdb->prepare( 'SELECT post_content FROM ' . $wpdb->posts . ' WHERE ID = %d', $template_id ) );
		$status = tal_test_request( 'PUT', $file_route, array( 'content' => $saved ) );
		tal_test_check( 'no_op_save_status_is_200', 200, $status );
		tal_test_check( 'no_op_save_not_logged', 2, $count() );

		// 4. Clear customizations: the file version comes back into use.
		$status        = tal_test_request( 'PUT', $file_route, array( 'source' => 'theme' ) );
		$after_revert  = $rows();
		$last_reverted = $after_revert[ count( $after_revert ) - 1 ];
		tal_test_check( 'revert_status_is_200', 200, $status );
		tal_test_check( 'revert_writes_one_row', 3, count( $after_revert ) );
		tal_test_check( 'revert_event_is_reverted', 'reverted', $last_reverted['event'] );

		// 5. Deleting a template that only ever existed in the database reverts nothing.
		wp_set_current_user( 1 );
		$status = tal_test_request(
			'POST',
			'/wp/v2/templates',
			array(
				'slug'    => 'tal-probe-custom',
				'theme'   => $theme,
				'title'   => 'Probe custom',
				'content' => '<!-- wp:paragraph --><p>custom</p><!-- /wp:paragraph -->',
			)
		);
		tal_test_check( 'custom_create_status_is_201', 201, $status );
		$custom_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type = 'wp_template'", 'tal-probe-custom' ) );
		wp_delete_post( $custom_id, true );
		$after_delete = $rows();
		tal_test_check( 'delete_of_database_template_is_not_a_revert', 'deleted', $after_delete ? $after_delete[ count( $after_delete ) - 1 ]['event'] : null );

		// 5c. Trashing keeps the customization; purging the trash is a deletion.
		tal_test_request(
			'POST',
			'/wp/v2/templates',
			array(
				'slug'    => 'tal-probe-trashed',
				'theme'   => $theme,
				'title'   => 'Probe trashed',
				'content' => '<!-- wp:paragraph --><p>trashed</p><!-- /wp:paragraph -->',
			)
		);
		$trashed_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type = 'wp_template'", 'tal-probe-trashed' ) );
		tal_test_check( 'trashed_probe_post_created', true, $trashed_id > 0 );
		$before_purge = $count();
		wp_trash_post( $trashed_id );
		wp_delete_post( $trashed_id, true );
		$after_purge = $rows();
		$last_purged = $after_purge[ count( $after_purge ) - 1 ];
		tal_test_check( 'purged_trash_is_logged_as_a_delete', array( $before_purge + 1, 'deleted' ), array( $count(), $last_purged['event'] ) );

		// 5a. A real save that repeats an earlier one is still an event.
		$cycle_slug  = 'tal-probe-cycle';
		$cycle_route = '/wp/v2/templates/' . $theme . '//' . $cycle_slug;
		tal_test_request(
			'POST',
			'/wp/v2/templates',
			array(
				'slug'    => $cycle_slug,
				'theme'   => $theme,
				'title'   => 'Probe cycle',
				'content' => '<!-- wp:paragraph --><p>start</p><!-- /wp:paragraph -->',
			)
		);
		$before_cycle = $count();
		tal_test_request( 'PUT', $cycle_route, array( 'content' => '<!-- wp:paragraph --><p>A</p><!-- /wp:paragraph -->' ) );
		tal_test_request( 'PUT', $cycle_route, array( 'content' => '<!-- wp:paragraph --><p>B</p><!-- /wp:paragraph -->' ) );
		tal_test_request( 'PUT', $cycle_route, array( 'content' => '<!-- wp:paragraph --><p>A</p><!-- /wp:paragraph -->' ) );
		tal_test_check( 'a_repeated_change_is_still_logged', $before_cycle + 3, $count() );

		// 5b. A differently prefixed table (another site on a network) gets its own table.
		$original_prefix = $wpdb->prefix;
		$wpdb->prefix    = $original_prefix . '2_';
		$second_table    = tal_table();
		wp_insert_post(
			array(
				'post_type'    => 'wp_template',
				'post_status'  => 'publish',
				'post_name'    => 'tal-probe-site2',
				'post_title'   => 'Probe site 2',
				'post_content' => 'z',
			)
		);
		$wpdb->suppress_errors( true );
		$second_rows = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $second_table ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- test harness.
		$wpdb->suppress_errors( false );
		$wpdb->prefix = $original_prefix;
		tal_test_check( 'second_site_prefix_gets_its_own_table', 1, $second_rows );

		// 6. Auto-draft placeholders are not events, on save or on delete.
		$before = $count();
		$draft  = wp_insert_post(
			array(
				'post_type'    => 'wp_template',
				'post_status'  => 'auto-draft',
				'post_name'    => 'tal-probe-draft',
				'post_title'   => 'Probe draft',
				'post_content' => 'x',
			)
		);
		// Guard the check itself: an insert that failed would leave the count unchanged too.
		tal_test_check( 'auto_draft_probe_post_created', true, ! is_wp_error( $draft ) && (int) $draft > 0 );
		wp_set_object_terms( (int) $draft, $theme, 'wp_theme' );
		wp_delete_post( (int) $draft, true );
		tal_test_check( 'auto_draft_not_logged', $before, $count() );

		// 7. Changes made with nobody logged in record no user, not a wrong one.
		wp_set_current_user( 0 );
		$orphan = wp_insert_post(
			array(
				'post_type'    => 'wp_template',
				'post_status'  => 'publish',
				'post_name'    => 'tal-probe-nobody',
				'post_title'   => 'Probe nobody',
				'post_content' => 'y',
			)
		);
		tal_test_check( 'no_user_probe_post_created', true, ! is_wp_error( $orphan ) && (int) $orphan > 0 );
		$orphan_row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . $table . ' WHERE post_id = %d', (int) $orphan ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- test harness.
		tal_test_check( 'no_user_recorded_as_zero', '0', $orphan_row ? $orphan_row['user_id'] : null );
		tal_test_check( 'no_user_has_empty_login', '', $orphan_row ? ( $orphan_row['user_login'] ?? null ) : null );

		// 8. No change is recorded twice in a row (a genuine repeat later in a request is an event).
		$previous   = '';
		$duplicates = array();
		foreach ( $rows() as $row ) {
			$key = $row['post_id'] . '|' . $row['event'] . '|' . $row['content_hash'];
			if ( $key === $previous ) {
				$duplicates[] = $key;
			}
			$previous = $key;
		}
		tal_test_check( 'no_duplicate_rows', array(), $duplicates );

		// 9. Rows written before the login column existed, and rows whose user is gone, still say
		// who acted as far as the site can tell.
		$editor = wp_insert_user(
			array(
				'user_login' => 'editor-probe',
				'user_pass'  => wp_generate_password(),
				'role'       => 'editor',
			)
		);
		$legacy = array(
			'logged_at'         => gmdate( 'Y-m-d H:i:s' ),
			'event'             => 'updated',
			'post_type'         => 'wp_template',
			'theme'             => $theme,
			'content_hash'      => md5( 'legacy' ),
			'differs_from_file' => null,
		);
		$wpdb->insert( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- test harness.
			$table,
			array_merge(
				$legacy,
				array(
					'post_id' => 900001,
					'slug'    => 'legacy-row',
					'user_id' => $editor,
				)
			)
		);
		$wpdb->insert( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- test harness.
			$table,
			array_merge(
				$legacy,
				array(
					'post_id' => 900002,
					'slug'    => 'gone-row',
					'user_id' => 424242,
				)
			)
		);
		$wpdb->insert( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- test harness.
			$table,
			array_merge(
				$legacy,
				array(
					'post_id'    => 900003,
					'slug'       => 'renamed-row',
					'user_id'    => 424243,
					'user_login' => 'ghost-user',
				)
			)
		);
		$wpdb->insert( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- test harness.
			$table,
			array_merge(
				$legacy,
				array(
					'post_id' => 900004,
					'slug'    => 'system-row',
					'user_id' => 0,
				)
			)
		);

		// 10. The Tools page renders what was recorded, escaped.
		wp_set_current_user( 1 );
		$logged = $rows();
		ob_start();
		tal_render_page();
		$page = ob_get_clean();
		tal_test_check( 'admin_page_renders', true, false !== strpos( $page, 'Template Audit Log' ) && false !== strpos( $page, 'widefat striped' ) );
		// The page lists the newest 50 rows, in order, with the slug of each one.
		$listed = array();
		if ( preg_match_all( '#<code>([^<]+)</code>#', $page, $matches ) ) {
			$listed = $matches[1];
		}
		$newest_first = array_map(
			function ( $row ) {
				return $row['slug'];
			},
			array_slice( array_reverse( $logged ), 0, 50 )
		);
		tal_test_check( 'admin_page_lists_the_newest_rows', $newest_first, $listed );
		tal_test_check( 'row_without_login_shows_the_user', 1, substr_count( $page, 'editor-probe' ) );
		tal_test_check( 'row_for_a_deleted_user_shows_the_id', 1, substr_count( $page, 'user #424242' ) );
		tal_test_check( 'row_with_a_stored_login_keeps_it', 1, substr_count( $page, 'ghost-user' ) );
		$no_user_rows = 0;
		foreach ( $logged as $row ) {
			if ( 0 === (int) $row['user_id'] ) {
				$no_user_rows++;
			}
		}
		tal_test_check( 'row_with_no_user_shows_system', $no_user_rows, substr_count( $page, 'system (no user)' ) );

		echo wp_json_encode(
			array(
				'checks' => $GLOBALS['tal_test_checks'],
				'rows'   => $rows(),
			),
			JSON_PRETTY_PRINT
		);
		exit;
	},
	99
);
