<?php
/**
 * Plugin Name: Template Audit Log
 * Description: Records when block theme templates and template parts are customized (saved to the database) or reverted to the theme file, and shows the log under Tools.
 * Version: 1.0.0
 *
 * @package template-audit-log
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const TAL_DB_VERSION = '1';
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
 * Create or upgrade the log table.
 */
function tal_maybe_install() {
	if ( get_option( 'tal_db_version' ) === TAL_DB_VERSION ) {
		return;
	}
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$table   = tal_table();
	$charset = $wpdb->get_charset_collate();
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
			content_hash char(32) NOT NULL DEFAULT '',
			differs_from_file tinyint(1) DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY slug (slug),
			KEY logged_at (logged_at)
		) {$charset};"
	);
	update_option( 'tal_db_version', TAL_DB_VERSION, false );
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
 * @param string  $event Event name: created, updated or reverted.
 * @param WP_Post $post  The template post.
 */
function tal_log( $event, $post ) {
	global $wpdb;
	tal_maybe_install();

	$theme = tal_get_theme( $post->ID );
	$differs = null;

	if ( 'reverted' !== $event && $theme ) {
		$file = get_block_file_template( $theme . '//' . $post->post_name, $post->post_type );
		if ( $file ) {
			$differs = md5( $file->content ) !== md5( $post->post_content ) ? 1 : 0;
		}
	}

	$wpdb->insert(
		tal_table(),
		[
			'logged_at'         => current_time( 'mysql', true ),
			'event'             => $event,
			'post_id'           => $post->ID,
			'post_type'         => $post->post_type,
			'slug'              => $post->post_name,
			'theme'             => $theme,
			'user_id'           => get_current_user_id(),
			'content_hash'      => md5( $post->post_content ),
			'differs_from_file' => $differs,
		]
	);
}

/**
 * Log creates and updates. A first save means the template moved to the database.
 *
 * @param int     $post_id Post ID.
 * @param WP_Post $post    Post.
 * @param bool    $update  Whether this is an update.
 */
function tal_on_save( $post_id, $post, $update ) {
	if ( ! in_array( $post->post_type, TAL_POST_TYPES, true ) || wp_is_post_revision( $post_id ) ) {
		return;
	}
	if ( in_array( $post->post_status, [ 'auto-draft', 'trash' ], true ) ) {
		return;
	}
	tal_log( $update ? 'updated' : 'created', $post );
}
add_action( 'wp_after_insert_post', 'tal_on_save', 10, 3 );

/**
 * Log reverts. "Clear customizations" force-deletes the post, so the file version is used again.
 *
 * @param int $post_id Post ID.
 */
function tal_on_delete( $post_id ) {
	$post = get_post( $post_id );
	if ( $post && in_array( $post->post_type, TAL_POST_TYPES, true ) ) {
		tal_log( 'reverted', $post );
	}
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
	$rows     = $wpdb->get_results( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d OFFSET %d", $per_page, ( $paged - 1 ) * $per_page )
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
				<?php $user = $row->user_id ? get_userdata( (int) $row->user_id ) : false; ?>
				<tr>
					<td><?php echo esc_html( $row->logged_at ); ?></td>
					<td><?php echo esc_html( $row->event ); ?></td>
					<td><?php echo esc_html( 'wp_template' === $row->post_type ? 'Template' : 'Template part' ); ?></td>
					<td><code><?php echo esc_html( $row->slug ); ?></code></td>
					<td><?php echo esc_html( $row->theme ); ?></td>
					<td><?php echo esc_html( $user ? $user->user_login : '—' ); ?></td>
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
