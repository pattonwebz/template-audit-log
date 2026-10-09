<?php
/**
 * Plugin Name: Template Audit Log
 * Description: Records when block theme templates and template parts are customized (saved to the database), reverted to the theme file or deleted, and shows the log under Tools.
 * Version: 1.0.0
 *
 * @package template-audit-log
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const TAL_DB_VERSION = '2';
const TAL_POST_TYPES = [ 'wp_template', 'wp_template_part' ];

/**
 * Table name.
 *
 * @return string
 */
function tal_table() {
	global $wpdb;
	return $wpdb->prefix . 'template_audit_log';
}

/**
 * Whether the log table exists.
 *
 * @return bool
 */
function tal_table_exists() {
	global $wpdb;
	$table = tal_table();
	return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
}

/**
 * Whether a column exists on the log table.
 *
 * @param string $table  Table name.
 * @param string $column Column name.
 * @return bool
 */
function tal_column_exists( $table, $column ) {
	global $wpdb;
	return $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $wpdb->esc_like( $column ) ) ) === $column; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifier, and prepared for the value.
}

/**
 * Create or upgrade the log table.
 */
function tal_maybe_install() {
	global $wpdb;
	static $installed = [];

	// Keyed by table: one request can touch more than one site on a network.
	$table = tal_table();

	if ( ! empty( $installed[ $table ] ) ) {
		return;
	}

	// The option alone is not proof: the table can be dropped, or restored without the column a
	// later version added. A failed ALTER must stay retryable, so the column is checked too.
	if ( get_option( 'tal_db_version' ) === TAL_DB_VERSION && tal_table_exists() && tal_column_exists( $table, 'user_login' ) ) {
		$installed[ $table ] = true;
		return;
	}

	$charset = $wpdb->get_charset_collate();
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta(
		"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			logged_at datetime NOT NULL,
			event varchar(20) NOT NULL,
			post_id bigint(20) unsigned NOT NULL,
			post_type varchar(20) NOT NULL,
			slug varchar(200) NOT NULL,
			theme varchar(100) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			user_login varchar(60) NOT NULL DEFAULT '',
			content_hash char(32) NOT NULL DEFAULT '',
			differs_from_file tinyint(1) DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY slug (slug),
			KEY logged_at (logged_at)
		) {$charset};"
	);

	// Advance the version only if the schema is really there, so a failed create or ALTER retries.
	if ( tal_table_exists() && tal_column_exists( $table, 'user_login' ) ) {
		$installed[ $table ] = true;
		update_option( 'tal_db_version', TAL_DB_VERSION, false );
	}
}
add_action( 'admin_init', 'tal_maybe_install' );

/**
 * Get the theme a template post belongs to.
 *
 * @param int $post_id Post ID.
 * @return string
 */
function tal_get_theme( $post_id ) {
	$terms = get_the_terms( $post_id, 'wp_theme' );
	return ( $terms && ! is_wp_error( $terms ) ) ? $terms[0]->name : '';
}

/**
 * Insert a log row.
 *
 * @param string  $event Event name: created, updated, reverted or deleted.
 * @param WP_Post $post  The template post.
 */
function tal_log( $event, $post ) {
	global $wpdb;

	// The REST templates controller calls wp_after_insert_post() itself straight after the call
	// from wp_insert_post()/wp_update_post(), so the same change arrives twice in a row. Remember
	// only that last signature: a real save that repeats an earlier one is still an event.
	static $last = '';

	$content_hash = md5( $post->post_content );
	$signature    = tal_table() . '|' . $post->ID . '|' . $event . '|' . $content_hash . '|' . md5( $post->post_title );

	if ( $last === $signature ) {
		return;
	}

	tal_maybe_install();

	$theme   = tal_get_theme( $post->ID );
	$differs = null;

	// Keep the login as well as the ID: the ID is useless if the user is later deleted.
	$user_id    = get_current_user_id();
	$user       = $user_id ? get_userdata( $user_id ) : false;
	$user_login = $user ? $user->user_login : '';

	if ( 'reverted' !== $event && $theme && function_exists( 'get_block_file_template' ) ) {
		$file = get_block_file_template( $theme . '//' . $post->post_name, $post->post_type );
		if ( $file ) {
			$differs = md5( $file->content ) !== $content_hash ? 1 : 0;
		}
	}

	$inserted = $wpdb->insert(
		tal_table(),
		[
			'logged_at'         => current_time( 'mysql', true ),
			'event'             => $event,
			'post_id'           => $post->ID,
			'post_type'         => $post->post_type,
			'slug'              => $post->post_name,
			'theme'             => $theme,
			'user_id'           => $user_id,
			'user_login'        => $user_login,
			'content_hash'      => $content_hash,
			'differs_from_file' => $differs,
		]
	);

	// A lost audit row should leave a trace rather than fail the save it was recording.
	if ( false === $inserted ) {
		error_log( 'Template Audit Log: could not write a row for post ' . $post->ID . ': ' . $wpdb->last_error ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		return;
	}

	// Only a row that was written suppresses the duplicate call from the controller.
	$last = $signature;
}

/**
 * Log creates and updates. A first save means the template moved to the database.
 *
 * @param int          $post_id     Post ID.
 * @param WP_Post      $post        Post.
 * @param bool         $update      Whether this is an update.
 * @param WP_Post|null $post_before The post as it was before the save.
 */
function tal_on_save( $post_id, $post, $update, $post_before = null ) {
	if ( ! in_array( $post->post_type, TAL_POST_TYPES, true ) || wp_is_post_revision( $post_id ) ) {
		return;
	}
	if ( in_array( $post->post_status, [ 'auto-draft', 'trash' ], true ) ) {
		return;
	}
	// A save that changed nothing is not an event.
	if ( $post_before instanceof WP_Post
		&& $post_before->post_content === $post->post_content
		&& $post_before->post_title === $post->post_title
		&& $post_before->post_status === $post->post_status
	) {
		return;
	}
	tal_log( $update ? 'updated' : 'created', $post );
}
add_action( 'wp_after_insert_post', 'tal_on_save', 10, 4 );

/**
 * Log reverts and deletes.
 *
 * "Clear customizations" force-deletes the post, which puts the theme file back in use. A delete of
 * a template that only ever existed in the database (no theme file to fall back to) is a plain
 * delete, and so is anything else that removes one of these posts.
 *
 * @param int $post_id Post ID.
 */
function tal_on_delete( $post_id ) {
	$post = get_post( $post_id );
	if ( ! $post || ! in_array( $post->post_type, TAL_POST_TYPES, true ) ) {
		return;
	}
	// An auto-draft placeholder was never a customization, but a trashed one still is, so a purge
	// of it is worth recording.
	if ( 'auto-draft' === $post->post_status ) {
		return;
	}
	$theme = tal_get_theme( $post_id );
	$file  = ( $theme && function_exists( 'get_block_file_template' ) )
		? get_block_file_template( $theme . '//' . $post->post_name, $post->post_type )
		: null;

	tal_log( $file ? 'reverted' : 'deleted', $post );
}
add_action( 'before_delete_post', 'tal_on_delete' );

/**
 * Register the Tools page.
 */
function tal_admin_menu() {
	add_management_page( 'Template Audit Log', 'Template Audit Log', 'manage_options', 'template-audit-log', 'tal_render_page' );
}
add_action( 'admin_menu', 'tal_admin_menu' );

/**
 * Render the log.
 */
function tal_render_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	global $wpdb;
	tal_maybe_install();

	$table    = tal_table();
	$per_page = 50;
	$paged    = max( 1, absint( $_GET['paged'] ?? 1 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$total    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$rows     = $wpdb->get_results(
		$wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d OFFSET %d", $per_page, ( $paged - 1 ) * $per_page ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	);
	?>
	<div class="wrap">
		<h1>Template Audit Log</h1>
		<p>Changes to templates and template parts saved from the Site Editor. "Differs from file" compares against the theme's file version at the time of the save.</p>
		<table class="widefat striped">
			<thead>
				<tr>
					<th scope="col">When (UTC)</th>
					<th scope="col">Event</th>
					<th scope="col">Type</th>
					<th scope="col">Slug</th>
					<th scope="col">Theme</th>
					<th scope="col">User</th>
					<th scope="col">Differs from file</th>
				</tr>
			</thead>
			<tbody>
			<?php if ( ! $rows ) : ?>
				<tr><td colspan="7">Nothing logged yet.</td></tr>
			<?php endif; ?>
			<?php foreach ( $rows as $row ) : ?>
				<?php
				$login = isset( $row->user_login ) ? $row->user_login : '';
				if ( '' === $login && $row->user_id ) {
					$user  = get_userdata( (int) $row->user_id );
					$login = $user ? $user->user_login : 'user #' . (int) $row->user_id;
				}
				?>
				<tr>
					<td><?php echo esc_html( $row->logged_at ); ?></td>
					<td><?php echo esc_html( $row->event ); ?></td>
					<td><?php echo esc_html( 'wp_template' === $row->post_type ? 'Template' : 'Template part' ); ?></td>
					<td><code><?php echo esc_html( $row->slug ); ?></code></td>
					<td><?php echo esc_html( $row->theme ); ?></td>
					<td><?php echo esc_html( '' !== $login ? $login : 'system (no user)' ); ?></td>
					<td><?php echo esc_html( null === $row->differs_from_file ? '—' : ( $row->differs_from_file ? 'Yes' : 'No' ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		echo wp_kses_post(
			paginate_links(
				[
					'base'    => add_query_arg( 'paged', '%#%' ),
					'format'  => '',
					'current' => $paged,
					'total'   => (int) ceil( $total / $per_page ),
				]
			)
		);
		?>
	</div>
	<?php
}
