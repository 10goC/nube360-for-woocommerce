<?php
/**
 * Admin side of the outgoing-event queue: a notice while there are events
 * that Nube360 did not receive, the log on the settings screen, the delivery
 * status on each order and the "Resend" actions.
 *
 * @package Nube360\WooCommerce
 */

namespace Nube360\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin screens for the Deliveries queue.
 */
class DeliveriesAdmin {

	/**
	 * The admin-post action of the "Resend" buttons.
	 *
	 * @var string
	 */
	const ACTION = 'nube360_wc_resend';

	/**
	 * The admin-post action of the "Dismiss" buttons.
	 *
	 * @var string
	 */
	const ACTION_DISMISS = 'nube360_wc_dismiss';

	/**
	 * Hooks the notice, the order box and the resend action.
	 */
	public function __construct() {
		add_action( 'admin_notices', array( $this, 'render_notice' ) );
		add_action( 'add_meta_boxes', array( $this, 'add_order_box' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_resend' ) );
		add_action( 'admin_post_' . self::ACTION_DISMISS, array( $this, 'handle_dismiss' ) );
	}

	/**
	 * Whether the current user manages the store.
	 *
	 * @return bool
	 */
	private static function can_manage() {
		return current_user_can( Admin::CAPABILITY ) || current_user_can( 'manage_options' );
	}

	/**
	 * Notice shown in the admin while there are events Nube360 did not receive.
	 */
	public function render_notice() {
		$entries = Deliveries::entries();
		if ( empty( $entries ) || ! self::can_manage() ) {
			return;
		}

		$failed = count(
			array_filter(
				$entries,
				function ( $entry ) {
					return 'failed' === $entry['status'];
				}
			)
		);
		?>
		<div class="notice notice-error">
			<p>
				<strong><?php esc_html_e( 'Nube360 for WooCommerce:', 'nube360-for-woocommerce' ); ?></strong>
				<?php
				printf(
					/* translators: 1: number of events that Nube360 has not received, 2: number of them that ran out of attempts */
					esc_html__( '%1$d notice(s) have not reached Nube360 (%2$d out of attempts). Orders and stock changes may be missing there.', 'nube360-for-woocommerce' ),
					count( $entries ),
					(int) $failed
				);
				?>
				<a href="<?php echo esc_url( admin_url( 'options-general.php?page=' . Admin::PAGE_SLUG ) ); ?>">
					<?php esc_html_e( 'View the log', 'nube360-for-woocommerce' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * The log of undelivered events, for the settings screen.
	 */
	public static function render_log() {
		$entries = Deliveries::entries();
		if ( empty( $entries ) || ! self::can_manage() ) {
			return;
		}
		?>
		<h2><?php esc_html_e( 'Notices not delivered to Nube360', 'nube360-for-woocommerce' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Each notice is retried automatically; the ones out of attempts need to be resent by hand. They leave this list when Nube360 receives them.', 'nube360-for-woocommerce' ); ?></p>
		<table class="widefat striped" style="max-width: 900px;">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Event', 'nube360-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Id', 'nube360-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Status', 'nube360-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Attempts', 'nube360-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Last error', 'nube360-for-woocommerce' ); ?></th>
					<th></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $entries as $entry ) : ?>
					<tr>
						<td><?php echo esc_html( $entry['event'] ); ?></td>
						<td><?php echo esc_html( $entry['id'] ); ?></td>
						<td>
							<?php echo 'failed' === $entry['status'] ? esc_html__( 'Failed', 'nube360-for-woocommerce' ) : esc_html__( 'Retrying', 'nube360-for-woocommerce' ); ?>
						</td>
						<td><?php echo esc_html( (string) $entry['attempts'] ); ?></td>
						<td><?php echo esc_html( $entry['error'] ); ?></td>
						<td>
							<?php self::render_resend_button( array( 'key' => Deliveries::key_of( $entry ) ) ); ?>
							<?php self::render_dismiss_button( Deliveries::key_of( $entry ) ); ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * A small form that resends an entry of the log or an order.
	 *
	 * @param array $args Either `key` (entry of the log) or `order_id`.
	 */
	private static function render_resend_button( $args ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
			<?php foreach ( $args as $name => $value ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" />
			<?php endforeach; ?>
			<?php wp_nonce_field( self::ACTION, 'nube360_wc_nonce' ); ?>
			<button type="submit" class="button"><?php esc_html_e( 'Resend', 'nube360-for-woocommerce' ); ?></button>
		</form>
		<?php
	}

	/**
	 * A small form that takes an entry out of the log.
	 *
	 * @param string $key Key of the entry.
	 */
	private static function render_dismiss_button( $key ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_DISMISS ); ?>" />
			<input type="hidden" name="key" value="<?php echo esc_attr( $key ); ?>" />
			<?php wp_nonce_field( self::ACTION_DISMISS, 'nube360_wc_nonce' ); ?>
			<button type="submit" class="button-link"><?php esc_html_e( 'Dismiss', 'nube360-for-woocommerce' ); ?></button>
		</form>
		<?php
	}

	/**
	 * Adds the "Nube360" box to the order screen (classic and HPOS).
	 */
	public function add_order_box() {
		$screens = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = wc_get_page_screen_id( 'shop-order' );
		}

		add_meta_box(
			'nube360-wc-delivery',
			__( 'Nube360', 'nube360-for-woocommerce' ),
			array( $this, 'render_order_box' ),
			array_unique( $screens ),
			'side'
		);
	}

	/**
	 * Content of the order box: whether Nube360 received the order.
	 *
	 * @param \WP_Post|\WC_Order $post_or_order Post (classic) or order (HPOS).
	 */
	public function render_order_box( $post_or_order ) {
		$order = is_a( $post_or_order, 'WC_Order' ) ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order ) {
			return;
		}

		$status = (string) $order->get_meta( Deliveries::META_STATUS );
		$labels = array(
			'pending' => __( 'Pending: waiting to be sent to Nube360.', 'nube360-for-woocommerce' ),
			'sent'    => __( 'Sent to Nube360.', 'nube360-for-woocommerce' ),
			'failed'  => __( 'Failed: Nube360 did not receive this order.', 'nube360-for-woocommerce' ),
		);

		if ( '' === $status ) {
			echo '<p>' . esc_html__( 'This order was not sent to Nube360.', 'nube360-for-woocommerce' ) . '</p>';
		} else {
			echo '<p>' . esc_html( isset( $labels[ $status ] ) ? $labels[ $status ] : $status ) . '</p>';
		}

		$error = (string) $order->get_meta( Deliveries::META_ERROR );
		if ( 'failed' === $status && '' !== $error ) {
			echo '<p class="description">' . esc_html( $error ) . '</p>';
		}

		if ( 'sent' !== $status && '' !== (string) get_option( 'nube360_url', '' ) ) {
			self::render_resend_button( array( 'order_id' => $order->get_id() ) );
		}
	}

	/**
	 * The "Resend" buttons: queues the event again and goes back.
	 */
	public function handle_resend() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'nube360-for-woocommerce' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::ACTION, 'nube360_wc_nonce' );

		if ( isset( $_POST['order_id'] ) ) {
			Deliveries::resend_order( absint( wp_unslash( $_POST['order_id'] ) ) );
		} elseif ( isset( $_POST['key'] ) ) {
			Deliveries::resend( sanitize_key( wp_unslash( $_POST['key'] ) ) );
		}

		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'options-general.php?page=' . Admin::PAGE_SLUG ) );
		exit;
	}

	/**
	 * The "Dismiss" buttons: takes the entry out of the log and goes back.
	 */
	public function handle_dismiss() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'nube360-for-woocommerce' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::ACTION_DISMISS, 'nube360_wc_nonce' );

		if ( isset( $_POST['key'] ) ) {
			Deliveries::dismiss( sanitize_key( wp_unslash( $_POST['key'] ) ) );
		}

		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'options-general.php?page=' . Admin::PAGE_SLUG ) );
		exit;
	}
}
