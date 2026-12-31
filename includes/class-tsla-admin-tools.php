<?php
/**
 * Administrator controls for bulk actions, CSV export and page builder links.
 *
 * @package TessaraSiteLinkAudit
 */
defined( 'ABSPATH' ) || exit;

class TSLA_Admin_Tools {

	/** Register the builder script. */
	public static function init(): void {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Enqueue builder controls on the plugin screen.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function enqueue( string $hook ): void {
		if ( false === strpos( $hook, TSLA_Admin::PAGE_SLUG ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_enqueue_script( 'tsla-admin-tools', TSLA_PLUGIN_URL . 'assets/js/admin-tools.js', array(), TSLA_VERSION, true );
		wp_localize_script(
			'tsla-admin-tools',
			'tslaTools',
			array(
				'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
				'elementor' => wp_create_nonce( 'tsla_elementor_nonce' ),
				'text'      => array(
					'working' => __( 'Working…', 'tessara-site-link-audit' ),
					'failed'  => __( 'The action could not be completed. Check the post and URLs and try again.', 'tessara-site-link-audit' ),
					'none'    => __( 'No links found.', 'tessara-site-link-audit' ),
					'replaced'=> __( 'Links replaced:', 'tessara-site-link-audit' ),
					'unlinked'=> __( 'Links removed:', 'tessara-site-link-audit' ),
					'restored'=> __( 'The previous content was restored.', 'tessara-site-link-audit' ),
				),
			)
		);
	}

	/** Render the controls. */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		global $wpdb;

		echo '<div class="tsla-card tsla-link-tools">';
		echo '<h2>' . esc_html__( 'Link tools', 'tessara-site-link-audit' ) . '</h2>';

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only display of a fixed notice and page number.
		$bulk_done  = isset( $_GET['tsla_bulk_done'] );
		$bulk_error = isset( $_GET['tsla_bulk_error'] );
		$page       = isset( $_GET['tsla_tools_page'] ) && is_string( $_GET['tsla_tools_page'] ) ? max( 1, absint( wp_unslash( $_GET['tsla_tools_page'] ) ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( $bulk_done ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'The bulk action was applied.', 'tessara-site-link-audit' ) . '</p></div>';
		} elseif ( $bulk_error ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The bulk action was not applied.', 'tessara-site-link-audit' ) . '</p></div>';
		}

		$plan    = (string) get_option( 'tsla_plan', 'free' );
		$site_id = absint( get_option( 'tsla_site_id', 0 ) );
		echo '<h3>' . esc_html__( 'CSV export', 'tessara-site-link-audit' ) . '</h3><p>';
		if ( ! TSLA_Full_CSV_Export::can_export( $plan ) ) {
			echo esc_html__( 'CSV export is available on the Pro and Agency plans.', 'tessara-site-link-audit' );
		} elseif ( $site_id < 1 || '' === (string) get_option( 'tsla_site_key', '' ) ) {
			echo esc_html__( 'Connect this site to the hosted service to export its full link history.', 'tessara-site-link-audit' );
		} else {
			// The renderer returns an anchor with escaped attributes and text.
			echo wp_kses(
				TSLA_Full_CSV_Export::render_export_button( $site_id, $plan ),
				array(
					'a' => array(
						'class' => true,
						'href'  => true,
					),
				)
			);
		}
		echo '</p>';

		echo '<h3>' . esc_html__( 'Bulk link status', 'tessara-site-link-audit' ) . '</h3>';

		$table  = $wpdb->prefix . 'tsla_links';
		$limit  = TSLA_Bulk_Ignore::MAX_BATCH_SIZE;
		$total  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
		$pages  = max( 1, (int) ceil( $total / $limit ) );
		$page   = min( $page, $pages );
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, url, status FROM %i ORDER BY id DESC LIMIT %d OFFSET %d',
				$table,
				$limit,
				( $page - 1 ) * $limit
			)
		);
		if ( empty( $rows ) ) {
			echo '<p>' . esc_html__( 'No links have been recorded yet.', 'tessara-site-link-audit' ) . '</p>';
		} else {
			$bulk = new TSLA_Bulk_Ignore();
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="tsla-bulk-form">';
			wp_nonce_field( TSLA_Bulk_Ignore::NONCE_ACTION, TSLA_Bulk_Ignore::NONCE_FIELD, false );
			$back = add_query_arg(
				array(
					'page'              => TSLA_Admin::PAGE_SLUG,
					'tsla_tools_page' => $page,
				),
				admin_url( 'admin.php' )
			);
			echo '<input type="hidden" name="_wp_http_referer" value="' . esc_attr( wp_make_link_relative( $back ) ) . '" />';
			echo '<input type="hidden" name="action" value="tsla_bulk_ignore" />';
			echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Select', 'tessara-site-link-audit' ) . '</th><th scope="col">' . esc_html__( 'URL', 'tessara-site-link-audit' ) . '</th><th scope="col">' . esc_html__( 'Status', 'tessara-site-link-audit' ) . '</th></tr></thead><tbody>';
			foreach ( $rows as $row ) {
				echo '<tr><td><input type="checkbox" name="tsla_link_ids[]" value="' . esc_attr( (string) $row->id ) . '" aria-label="' . esc_attr( (string) $row->url ) . '" /></td>';
				echo '<td>' . esc_html( (string) $row->url ) . '</td><td>' . esc_html( (string) $row->status ) . '</td></tr>';
			}
			echo '</tbody></table>';
			echo '<p><label>' . esc_html__( 'Action', 'tessara-site-link-audit' ) . ' <select name="tsla_action" required>';
			echo '<option value="">' . esc_html__( 'Choose an action', 'tessara-site-link-audit' ) . '</option>';
			echo '<option value="mark_fixed">' . esc_html__( 'Mark as fixed', 'tessara-site-link-audit' ) . '</option>';
			echo '<option value="ignore">' . esc_html__( 'Ignore', 'tessara-site-link-audit' ) . '</option>';
			echo '<option value="unignore">' . esc_html__( 'Stop ignoring and check again', 'tessara-site-link-audit' ) . '</option>';
			echo '<option value="acknowledge">' . esc_html__( 'Acknowledge', 'tessara-site-link-audit' ) . '</option>';
			echo '</select></label></p>';
			echo '<p><label>' . esc_html__( 'Reason (required when ignoring)', 'tessara-site-link-audit' ) . ' <select name="tsla_reason_code"><option value="">' . esc_html__( 'Choose a reason', 'tessara-site-link-audit' ) . '</option>';
			$bulk->render_reason_options();
			echo '</select></label></p>';
			echo '<p><label>' . esc_html__( 'Note (required for Other)', 'tessara-site-link-audit' ) . ' <input type="text" class="regular-text" maxlength="240" name="tsla_reason_note" /></label></p>';
			submit_button( __( 'Apply to selected links', 'tessara-site-link-audit' ), 'secondary', 'submit', false );
			echo '</form>';
			if ( $pages > 1 ) {
				echo '<p class="tsla-tools-pages">';
				for ( $delta = -1; $delta <= 1; $delta += 2 ) {
					$target = $page + $delta;
					if ( $target >= 1 && $target <= $pages ) {
						$url = add_query_arg(
							array(
								'page'              => TSLA_Admin::PAGE_SLUG,
								'tsla_tools_page' => $target,
							),
							admin_url( 'admin.php' )
						);
						echo '<a class="button" href="' . esc_url( $url ) . '">' . esc_html( $delta < 0 ? __( 'Previous links', 'tessara-site-link-audit' ) : __( 'More links', 'tessara-site-link-audit' ) ) . '</a> ';
					}
				}
				echo '</p>';
			}
		}

				$elementor = get_posts(
			array(
				'post_type'      => get_post_types( array( 'public' => true ) ),
				'post_status'    => 'publish',
				'numberposts'    => 100,
				'meta_key'       => TSLA_Elementor::META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Locate builder posts for the administrator.
			)
		);
		$divi = get_posts(
			array(
				'post_type'   => get_post_types( array( 'public' => true ) ),
				'post_status' => 'publish',
				'numberposts' => 100,
				'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Locate builder posts for the administrator.
					array(
						'key'   => '_et_pb_use_builder',
						'value' => 'on',
					),
				),
			)
		);
		// Include Divi shortcode content that does not carry the builder flag.
		$divi_ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT ID FROM %i WHERE post_status = %s AND post_content LIKE %s ORDER BY ID DESC LIMIT 100',
				$wpdb->posts,
				'publish',
				'%' . $wpdb->esc_like( '[et_pb_' ) . '%'
			)
		);
		$seen = wp_list_pluck( $divi, 'ID' );
		foreach ( (array) $divi_ids as $id ) {
			if ( ! in_array( (int) $id, array_map( 'intval', $seen ), true ) ) {
				$post = get_post( (int) $id );
				if ( $post && is_post_type_viewable( $post->post_type ) ) {
					$divi[] = $post;
				}
			}
		}

		echo '<h3>' . esc_html__( 'Elementor links', 'tessara-site-link-audit' ) . '</h3>';
		if ( empty( $elementor ) ) {
			echo '<p>' . esc_html__( 'No published Elementor posts were found.', 'tessara-site-link-audit' ) . '</p>';
		} else {
			echo '<div class="tsla-elementor-tool">';
			echo '<p><label>' . esc_html__( 'Post', 'tessara-site-link-audit' ) . ' <select class="tsla-tool-post">';
			self::post_options( $elementor );
			echo '</select></label> <button type="button" class="button tsla-elementor-scan">' . esc_html__( 'Extract Elementor links', 'tessara-site-link-audit' ) . '</button></p>';
			echo '<p class="tsla-tool-status" role="status"></p><ul class="tsla-tool-links"></ul></div>';
		}

		echo '<h3>' . esc_html__( 'Divi links', 'tessara-site-link-audit' ) . '</h3>';
		if ( empty( $divi ) ) {
			echo '<p>' . esc_html__( 'No published Divi posts were found.', 'tessara-site-link-audit' ) . '</p>';
		} else {
			echo '<div class="tsla-divi-tool">';
			echo '<p><label>' . esc_html__( 'Post', 'tessara-site-link-audit' ) . ' <select class="tsla-tool-post">';
			self::post_options( $divi, true );
			echo '</select></label></p>';
			echo '<p><label>' . esc_html__( 'Existing URL', 'tessara-site-link-audit' ) . ' <input type="url" class="regular-text tsla-divi-old" /></label></p>';
			echo '<p><label>' . esc_html__( 'Replacement URL', 'tessara-site-link-audit' ) . ' <input type="url" class="regular-text tsla-divi-new" /></label></p>';
			echo '<p><button type="button" class="button" data-tsla-divi="replace_url">' . esc_html__( 'Replace Divi URL', 'tessara-site-link-audit' ) . '</button> ';
			echo '<button type="button" class="button" data-tsla-divi="unlink_url">' . esc_html__( 'Unlink Divi URL', 'tessara-site-link-audit' ) . '</button> ';
			echo '<button type="button" class="button" data-tsla-divi="undo">' . esc_html__( 'Undo last Divi change', 'tessara-site-link-audit' ) . '</button></p>';
			echo '<p class="tsla-tool-status" role="status"></p></div>';
		}
		echo '</div>';
	}

	/**
	 * Print options for posts.
	 *
	 * @param WP_Post[] $posts Posts.
	 */
	private static function post_options( array $posts, bool $divi = false ): void {
		foreach ( $posts as $post ) {
			if ( current_user_can( 'edit_post', $post->ID ) ) {
				$extra = '';
				if ( $divi ) {
					foreach ( array( 'replace_url', 'unlink_url', 'undo' ) as $op ) {
						$extra .= ' data-nonce-' . esc_attr( str_replace( '_', '-', $op ) ) . '="' . esc_attr( wp_create_nonce( TSLA_Divi::nonce_action( $op, $post->ID ) ) ) . '"';
					}
					$backup = TSLA_Content_Writer::get_backup( (int) $post->ID );
					if ( null !== $backup ) {
						$extra .= ' data-backup="' . esc_attr( $backup['id'] ) . '"';
					}
				}
				echo '<option value="' . esc_attr( (string) $post->ID ) . '"' . $extra . '>' . esc_html( get_the_title( $post ) ) . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $extra is built from escaped attributes above.
			}
		}
	}
}
