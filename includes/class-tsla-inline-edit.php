<?php
/**
 * TSLA_Inline_Edit - handles inline URL edit from the Broken Links screen.
 * No nopriv, no ajax, no cron, no bulk actions, no switch_to_blog.
 *
 * @package TessaraSiteLinkAudit
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */
defined( 'ABSPATH' ) || exit;

class TSLA_Inline_Edit {

	private const ARGS = array( 'tsla_ie_status', 'tsla_ie_post', 'tsla_ie_rev', 'tsla_ie_hash', 'tsla_ie_backup', '_tsla_ie_nonce', 'tsla_ul_status', 'tsla_ul_post', 'tsla_ul_rev', 'tsla_ul_hash', 'tsla_ul_backup', '_tsla_ul_nonce' );

	public static function init(): void {
		add_action( 'admin_post_tsla_inline_edit', array( __CLASS__, 'handle_edit' ) );
		add_action( 'admin_post_tsla_inline_edit_undo', array( __CLASS__, 'handle_undo' ) ); // IE1-INIT-UNDO
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) ); // IE1-NOTICE-HOOK
	}

	/**
	 * Redirect back with a status.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $status  Status code.
	 * @param string $backup  Backup ID.
	 */
	private static function finish( int $post_id, string $status, string $backup = '' ): void {
		$status_args = array(
			'tsla_ie_status' => rawurlencode( $status ),
			'tsla_ie_post'   => $post_id,
			'_tsla_ie_nonce' => wp_create_nonce( 'tsla_ie_notice' ),
		);
		if ( '' !== $backup ) {
			$status_args['tsla_ie_backup'] = rawurlencode( $backup );
		}
		$redirect = add_query_arg(
			array(
				'page' => TSLA_Admin::PAGE_SLUG,
				'tab'  => 'links',
			),
			admin_url( 'admin.php' )
		);
		$referer = wp_get_referer();
		$target  = $referer ? remove_query_arg( self::ARGS, $referer ) : $redirect;
		wp_safe_redirect( add_query_arg( $status_args, $target ), 302 ); // IE1-REDIRECT-STATUS-EDIT
		exit;
	}

	/**
	 * Handle the inline edit form submission.
	 */
	public static function handle_edit(): void {
		$post_id = TSLA_Content_Writer::guard_request(); // IE1-CAP-EDIT
		TSLA_Content_Writer::verify_request_nonce( array( 'tsla_inline_edit_' . $post_id ) );
		TSLA_Content_Writer::require_post( $post_id );

		// The existing URL is matched byte-for-byte against the href in the post, so it is kept
		// exactly as submitted after wp_unslash(). sanitize_text_field() would delete every
		// percent-encoded sequence (for example %20), so an encoded link would no longer match.
		$url_raw = TSLA_Content_Writer::post_field( 'url' );
		// The replacement URL keeps its percent-encoding: TSLA_Content_Writer::validate_url() rejects
		// whitespace, control characters and scheme-less or non-http(s) values, then applies esc_url_raw().
		$new_raw = TSLA_Content_Writer::post_field( 'new_url' );
		$hash    = TSLA_Content_Writer::post_field( 'hash' );
		$el_hash = TSLA_Content_Writer::post_field( 'elementor_hash' );

		if ( null === $url_raw || null === $new_raw || null === $hash || null === $el_hash ) {
			self::finish( $post_id, 'invalid_request' );
		}
		if ( strlen( $url_raw ) < 1 || strlen( $url_raw ) > 2048 ) {
			self::finish( $post_id, 'invalid_url' );
		}
		$new_url = TSLA_Content_Writer::validate_url( trim( $new_raw, ' ' ) );
		if ( '' === $new_url ) {
			self::finish( $post_id, 'invalid_url' );
		}
		if ( ! preg_match( '/^[0-9a-f]{64}$/', $hash ) || ( '' !== $el_hash && ! preg_match( '/^[0-9a-f]{64}$/', $el_hash ) ) ) {
			self::finish( $post_id, 'invalid_request' );
		}

		$result = TSLA_Content_Writer::apply( $post_id, 'edit', $url_raw, $hash, $new_url, $el_hash );
		self::finish( $post_id, $result['status'] ?? 'stale', $result['backup_id'] ?? '' );
	}

	/**
	 * Nonce action for undoing one backup record.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $backup  Backup ID.
	 * @return string
	 */
	private static function undo_action( int $post_id, string $backup ): string {
		return 'tsla_inline_edit_undo_' . $post_id . '_' . $backup;
	}

	/**
	 * Handle the undo form submission.
	 */
	public static function handle_undo(): void {
		$post_id = TSLA_Content_Writer::guard_request(); // IE1-CAP-UNDO
		$backup  = TSLA_Content_Writer::post_field( 'backup_id' );
		$backup  = ( null !== $backup && preg_match( '/^[0-9a-f]{24}$/', $backup ) ) ? $backup : '';
		$actions = '' !== $backup ? array( self::undo_action( $post_id, $backup ) ) : array( 'tsla_inline_edit_undo_' . $post_id );
		TSLA_Content_Writer::verify_request_nonce( $actions );
		TSLA_Content_Writer::require_post( $post_id );

		if ( '' !== $backup ) {
			$result = TSLA_Content_Writer::undo_backup( $post_id, $backup );
		} else {
			$rev  = TSLA_Content_Writer::post_field( 'revision_id' );
			$hash = TSLA_Content_Writer::post_field( 'hash' );
			if ( null === $rev || null === $hash || ( '' !== $rev && ! ctype_digit( $rev ) ) || ! preg_match( '/^[0-9a-f]{64}$/', $hash ) ) {
				self::finish( $post_id, 'invalid_request' );
			}
			$result = TSLA_Content_Writer::undo( $post_id, (int) $rev, $hash );
		}
		$status = ( 'ok' === ( $result['status'] ?? '' ) ) ? 'undo_ok' : ( $result['status'] ?? 'stale' ); // IE1-UNDO-RESTORED
		self::finish( $post_id, $status );
	}

	/**
	 * Return a small inline-edit form for a row in the broken links table.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $url     Broken link URL.
	 * @return string
	 */
	public static function row_form( int $post_id, string $url ): string {
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return '';
		}
		$post = get_post( $post_id );
		if ( ! $post ) {
			return '';
		}
		$state = TSLA_Content_Writer::availability( $post_id, $url, 'edit' );
		if ( 'ok' !== $state ) {
			return '<p class="tsla-row-note">' . esc_html( self::row_note( $state ) ) . '</p>';
		}
		$hash    = hash( 'sha256', $post->post_content );
		$el_hash = TSLA_Content_Writer::elementor_hash( $post_id );
		$field   = 'tsla-new-url-' . $post_id . '-' . substr( md5( $url ), 0, 8 );
		ob_start();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="tsla-replace-form">
			<input type="hidden" name="action" value="tsla_inline_edit" />
			<?php wp_nonce_field( 'tsla_inline_edit_' . $post_id ); ?>
			<input type="hidden" name="post_id" value="<?php echo esc_attr( (string) $post_id ); ?>" />
			<input type="hidden" name="url" value="<?php echo esc_attr( $url ); ?>" />
			<input type="hidden" name="hash" value="<?php echo esc_attr( $hash ); ?>" />
			<input type="hidden" name="elementor_hash" value="<?php echo esc_attr( $el_hash ); ?>" />
			<label for="<?php echo esc_attr( $field ); ?>" class="screen-reader-text"><?php esc_html_e( 'Replacement URL', 'tessara-site-link-audit' ); ?></label>
			<input type="text" id="<?php echo esc_attr( $field ); ?>" name="new_url" value="<?php echo esc_attr( $url ); ?>" class="tsla-new-url" />
			<button type="submit" class="button button-small"><?php esc_html_e( 'Replace URL', 'tessara-site-link-audit' ); ?></button>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Short explanation for a row that cannot be edited here.
	 *
	 * @param string $state Reason code.
	 * @return string
	 */
	public static function row_note( string $state ): string {
		switch ( $state ) {
			case 'media':
				return __( 'Image and embed sources are not changed here. Use Edit Post.', 'tessara-site-link-audit' );
			case 'no_change':
				return __( 'This link was not found in the post content. Use Edit Post.', 'tessara-site-link-audit' );
			case 'not_found':
				return __( 'Only published posts and pages can be changed here.', 'tessara-site-link-audit' );
			case 'plan_required':
				return TSLA_Divi::plan_message();
			default:
				return __( 'This link cannot be changed safely here. Use Edit Post.', 'tessara-site-link-audit' );
		}
	}

	/**
	 * Undo form for the backup stored on a post.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $backup  Backup ID.
	 * @return string
	 */
	private static function undo_form( int $post_id, string $backup ): string {
		ob_start();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="tsla-undo-form">
			<input type="hidden" name="action" value="tsla_inline_edit_undo" />
			<?php wp_nonce_field( self::undo_action( $post_id, $backup ) ); ?>
			<input type="hidden" name="post_id" value="<?php echo esc_attr( (string) $post_id ); ?>" />
			<input type="hidden" name="backup_id" value="<?php echo esc_attr( $backup ); ?>" />
			<button type="submit" class="button button-small"><?php esc_html_e( 'Undo', 'tessara-site-link-audit' ); ?></button>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Markup allowed in undo notices and the recent changes list.
	 *
	 * @return array
	 */
	public static function allowed_markup(): array {
		return array(
			'form'   => array(
				'method' => true,
				'action' => true,
				'class'  => true,
				'style'  => true,
			),
			'input'  => array(
				'type'  => true,
				'name'  => true,
				'value' => true,
				'class' => true,
			),
			'button' => array(
				'type'  => true,
				'class' => true,
				'name'  => true,
			),
			'label'  => array(
				'for'   => true,
				'class' => true,
			),
			'p'      => array( 'class' => true ),
			'span'   => array( 'class' => true ),
		);
	}

	/**
	 * Render an admin notice based on a redirect status parameter.
	 */
	public static function render_notice(): void {
		if ( ! isset( $_GET['tsla_ie_status'], $_GET['_tsla_ie_nonce'] ) || ! is_string( $_GET['tsla_ie_status'] ) || ! is_string( $_GET['_tsla_ie_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_tsla_ie_nonce'] ) ), 'tsla_ie_notice' ) ) {
			return;
		}
		$status = sanitize_key( wp_unslash( $_GET['tsla_ie_status'] ) );
		if ( '' === $status ) {
			return;
		}

		$post_id = isset( $_GET['tsla_ie_post'] ) && is_string( $_GET['tsla_ie_post'] ) ? absint( wp_unslash( $_GET['tsla_ie_post'] ) ) : 0;
		if ( $post_id <= 0 ) { // IE1-NOTICE-POSTID
			return;
		}
		$post = get_post( $post_id );
		if ( ! ( $post instanceof WP_Post ) ) { // IE1-NOTICE-WPPOST
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) { // IE1-NOTICE-CAP
			return;
		}
		$backup = isset( $_GET['tsla_ie_backup'] ) && is_string( $_GET['tsla_ie_backup'] ) ? sanitize_key( wp_unslash( $_GET['tsla_ie_backup'] ) ) : '';
		$form   = '';
		if ( in_array( $status, array( 'ok', 'partial_failure' ), true ) && '' !== $backup ) {
			$record = TSLA_Content_Writer::get_backup( $post_id );
			if ( null !== $record && hash_equals( $record['id'], $backup ) ) {
				$form = self::undo_form( $post_id, $backup );
			}
		}
		$notice_class = in_array( $status, array( 'ok', 'undo_ok' ), true ) ? 'notice-success' : 'notice-warning'; // IE1-F2-SUCCESS
		printf(
			'<div class="notice %s is-dismissible tsla-link-notice"><p>%s</p>%s</div>',
			esc_attr( $notice_class ),
			esc_html( TSLA_Content_Writer::message( $status ) ),
			wp_kses( $form, self::allowed_markup() )
		);
	}

	/**
	 * Persistent list of link changes that can still be undone.
	 */
	public static function render_recent(): void {
		$items = '';
		foreach ( TSLA_Content_Writer::recent_changes() as $post_id ) {
			if ( ! current_user_can( 'edit_post', $post_id ) ) {
				continue;
			}
			$post = get_post( $post_id );
			if ( ! ( $post instanceof WP_Post ) ) {
				continue;
			}
			$record = TSLA_Content_Writer::get_backup( $post_id );
			if ( null !== $record ) {
				$url   = TSLA_Content_Writer::backup_url( $record );
				if ( 'unlink' === ( $record['op'] ?? '' ) ) {
					/* translators: 1: post title, 2: link URL */
					$label = sprintf( __( '%1$s: removed link %2$s', 'tessara-site-link-audit' ), get_the_title( $post ), $url );
				} else {
					/* translators: 1: post title, 2: link URL */
					$label = sprintf( __( '%1$s: replaced link %2$s', 'tessara-site-link-audit' ), get_the_title( $post ), $url );
				}
				$form  = 'unlink' === ( $record['op'] ?? '' ) ? TSLA_Unlink::undo_form( $post_id, $record['id'] ) : self::undo_form( $post_id, $record['id'] );
			} elseif ( TSLA_Content_Writer::has_legacy( $post_id ) ) {
				/* translators: %s: post title */
				$label = sprintf( __( '%s: earlier link change', 'tessara-site-link-audit' ), get_the_title( $post ) );
				$form  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="tsla-undo-form">'
					. '<input type="hidden" name="action" value="tsla_inline_edit_undo" />'
					. wp_nonce_field( 'tsla_inline_edit_undo_' . $post_id, '_wpnonce', true, false )
					. '<input type="hidden" name="post_id" value="' . esc_attr( (string) $post_id ) . '" />'
					. '<input type="hidden" name="revision_id" value="0" />'
					. '<input type="hidden" name="hash" value="' . esc_attr( hash( 'sha256', $post->post_content ) ) . '" />'
					. '<button type="submit" class="button button-small">' . esc_html__( 'Undo', 'tessara-site-link-audit' ) . '</button></form>';
			} else {
				continue;
			}
			$items .= '<li><span>' . esc_html( $label ) . '</span> ' . wp_kses( $form, self::allowed_markup() ) . '</li>';
		}
		if ( '' === $items ) {
			return;
		}
		echo '<div class="tsla-card tsla-recent-changes"><h2>' . esc_html__( 'Recent link changes', 'tessara-site-link-audit' ) . '</h2><ul>';
		echo wp_kses( $items, array_merge( self::allowed_markup(), array( 'li' => array() ) ) );
		echo '</ul></div>';
	}
}
