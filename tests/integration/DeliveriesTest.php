<?php
namespace Nube360\WooCommerce\Tests\Integration;

use Nube360\WooCommerce\Deliveries;
use Nube360\WooCommerce\Webhooks;
use WC_Product_Simple;

/**
 * Events are queued (Action Scheduler) instead of being sent during the
 * request, retried with growing waits when Nube360 does not answer 2xx, and
 * left visible (order status, log, admin notice) when they run out of attempts.
 *
 * @covers \Nube360\WooCommerce\Deliveries
 */
class DeliveriesTest extends TestCase {

	/**
	 * These tests look at the queue itself: nothing runs until they say so.
	 *
	 * @var bool
	 */
	protected $queue_runs_inline = false;

	private function new_order() {
		$order = wc_create_order();
		$order->save();
		$this->erp_requests = array();
		return $order;
	}

	private function erp_down() {
		$this->erp_response = array( 'code' => 503, 'body' => '{"success":false}' );
	}

	private function erp_up() {
		$this->erp_response = array( 'code' => 200, 'body' => '{"success":true}' );
	}

	private function status_of( $order_id ) {
		return wc_get_order( $order_id )->get_meta( Deliveries::META_STATUS );
	}

	public function test_a_new_order_is_queued_and_the_checkout_does_not_call_the_erp() {
		$order = $this->new_order();

		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );

		$this->assertSame( array(), $this->erp_requests, 'The request must not wait for the ERP.' );
		$this->assertCount( 1, $this->queued_events() );
		$this->assertSame( 'pending', $this->status_of( $order->get_id() ) );
	}

	public function test_the_queued_order_is_sent_once_the_queue_runs() {
		$order = $this->new_order();
		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );

		$this->run_queued_events();

		$this->assertSame( array( array( 'event' => 'order.created', 'id' => (string) $order->get_id() ) ), $this->sent_events() );
		$this->assertSame( 'sent', $this->status_of( $order->get_id() ) );
		$this->assertSame( array(), $this->queued_events() );
	}

	public function test_a_failed_delivery_is_retried_after_a_growing_wait() {
		$order = $this->new_order();
		$this->erp_down();
		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );

		$this->run_queued_events();
		$first = $this->queued_events();
		$this->run_queued_events();
		$second = $this->queued_events();

		$this->assertCount( 1, $first );
		$this->assertSame( 2, $first[0]['args'][1], 'The retry knows it is the second attempt.' );
		$this->assertEqualsWithDelta( time() + 60, $first[0]['timestamp'], 5 );
		$this->assertEqualsWithDelta( time() + 300, $second[0]['timestamp'], 5 );
		$this->assertSame( 'pending', $this->status_of( $order->get_id() ) );
	}

	public function test_the_order_arrives_by_itself_when_the_erp_comes_back() {
		$order = $this->new_order();
		$this->erp_down();
		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );
		$this->run_queued_events();

		$this->erp_up();
		$this->erp_requests = array();
		$this->run_queued_events();

		$this->assertCount( 1, $this->sent_events() );
		$this->assertSame( 'sent', $this->status_of( $order->get_id() ) );
		$this->assertSame( array(), $this->queued_events() );
		$this->assertSame( array(), Deliveries::entries(), 'A delivered event leaves the log.' );
	}

	public function test_it_stops_after_the_last_attempt_and_marks_the_order_as_failed() {
		$order = $this->new_order();
		$this->erp_down();
		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );

		$runs = 0;
		while ( $this->run_queued_events() && $runs < 30 ) {
			++$runs;
		}

		$this->assertSame( 1 + count( Deliveries::delays() ), $runs, 'First send plus one retry per wait.' );
		$this->assertSame( 'failed', $this->status_of( $order->get_id() ) );
		$this->assertSame( array(), $this->queued_events() );
		$entries = Deliveries::entries();
		$this->assertCount( 1, $entries );
		$this->assertSame( 'failed', $entries[0]['status'] );
	}

	public function test_a_failure_is_written_to_the_woocommerce_log() {
		$messages = array();
		add_filter(
			'woocommerce_logger_log_message',
			function ( $message, $level, $context ) use ( &$messages ) {
				if ( isset( $context['source'] ) && 'nube360-for-woocommerce' === $context['source'] ) {
					$messages[] = $message;
				}
				return $message;
			},
			10,
			3
		);
		$order = $this->new_order();
		$this->erp_down();
		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );

		$this->run_queued_events();

		$this->assertNotEmpty( $messages );
		$this->assertStringContainsString( 'order.created', $messages[0] );
	}

	public function test_a_failed_order_can_be_resent_by_hand() {
		$order = $this->new_order();
		$this->erp_down();
		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );
		while ( $this->run_queued_events() ) {
			// Exhausts the attempts.
			if ( 'failed' === $this->status_of( $order->get_id() ) ) {
				break;
			}
		}
		$this->assertSame( 'failed', $this->status_of( $order->get_id() ) );

		$this->erp_up();
		$this->erp_requests = array();
		Deliveries::resend_order( $order->get_id() );
		$this->assertSame( 'pending', $this->status_of( $order->get_id() ) );
		$this->run_queued_events();

		$this->assertCount( 1, $this->sent_events() );
		$this->assertSame( 'sent', $this->status_of( $order->get_id() ) );
	}

	public function test_a_lost_stock_notice_is_retried_too() {
		$product = new WC_Product_Simple();
		$product->set_name( 'Mug' );
		$product->set_sku( 'MUG-1' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 3 );
		$product->save();
		$this->run_queued_events();
		$this->erp_requests = array();
		$this->erp_down();

		wc_update_product_stock( $product, 7 );
		$this->run_queued_events();
		$this->erp_up();
		$this->run_queued_events();

		$stock = array_filter(
			$this->sent_events(),
			function ( $event ) {
				return 'stock.updated' === $event['event'];
			}
		);
		$this->assertCount( 2, $stock, 'One failed send and the retry that arrived.' );
	}

	public function test_the_same_pending_event_is_queued_once() {
		$product = new WC_Product_Simple();
		$product->set_name( 'Mug' );
		$product->set_sku( 'MUG-1' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 3 );
		$product->save();
		$this->run_queued_events();
		$this->erp_requests = array();

		wc_update_product_stock( $product, 7 );
		wc_update_product_stock( $product, 8 );
		$this->run_queued_events();

		$stock = array_filter(
			$this->sent_events(),
			function ( $event ) {
				return 'stock.updated' === $event['event'];
			}
		);
		$this->assertCount( 1, $stock );
	}

	public function test_an_order_from_the_block_checkout_is_notified() {
		$order = $this->new_order();

		do_action( 'woocommerce_store_api_checkout_order_processed', $order );
		$this->run_queued_events();

		$this->assertSame( array( array( 'event' => 'order.created', 'id' => (string) $order->get_id() ) ), $this->sent_events() );
	}

	public function test_an_order_that_fires_both_checkout_hooks_is_notified_once() {
		$order = $this->new_order();

		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );
		do_action( 'woocommerce_store_api_checkout_order_processed', $order );
		$this->run_queued_events();

		$this->assertCount( 1, $this->sent_events() );
	}

	public function test_nothing_is_queued_while_the_anti_loop_guard_is_on() {
		$product = new WC_Product_Simple();
		$product->set_name( 'Mug' );
		$product->set_sku( 'MUG-1' );
		$product->save();
		$this->run_queued_events();
		$this->erp_requests = array();

		Webhooks::suppress();
		$product->set_name( 'Big mug' );
		$product->save();
		Webhooks::resume();

		$this->assertSame( array(), $this->queued_events() );
		$this->run_queued_events();
		$this->assertSame( array(), $this->sent_events() );
	}

	public function test_the_admin_sees_a_notice_while_there_are_undelivered_events() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$order = $this->new_order();
		$this->erp_down();
		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );
		$this->run_queued_events();

		ob_start();
		( new \Nube360\WooCommerce\DeliveriesAdmin() )->render_notice();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( '1 notice(s) have not reached Nube360', $html );
	}

	public function test_there_is_no_notice_when_everything_was_delivered() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$order = $this->new_order();
		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );
		$this->run_queued_events();

		ob_start();
		( new \Nube360\WooCommerce\DeliveriesAdmin() )->render_notice();

		$this->assertSame( '', ob_get_clean() );
	}

	public function test_a_change_while_the_same_item_is_being_sent_is_queued_again() {
		$payload = array( 'event' => 'stock.updated', 'id' => '55' );
		Deliveries::enqueue( $payload );
		$ids = \ActionScheduler::store()->query_actions( array( 'hook' => Deliveries::HOOK, 'status' => \ActionScheduler_Store::STATUS_PENDING ) );
		\ActionScheduler::store()->log_execution( $ids[0] ); // In progress: the ERP may have read the item already.

		Deliveries::enqueue( $payload );

		$this->assertCount( 1, $this->queued_events(), 'The new change waits in the queue; the in-progress send does not cover it.' );
	}

	public function test_a_pending_retry_is_not_queued_again_for_the_same_item() {
		$payload = array( 'event' => 'stock.updated', 'id' => '55' );
		$this->erp_down();
		Deliveries::enqueue( $payload );
		$this->run_queued_events();
		$this->assertSame( 2, $this->queued_events()[0]['args'][1] );

		Deliveries::enqueue( $payload );
		Deliveries::enqueue( $payload );

		$queued = $this->queued_events();
		$this->assertCount( 1, $queued, 'Only the retry that is already waiting.' );
		$this->assertSame( 2, $queued[0]['args'][1] );
	}

	public function test_resending_while_a_retry_is_waiting_does_not_start_another_chain() {
		$order = $this->new_order();
		$this->erp_down();
		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );
		$this->run_queued_events();

		Deliveries::resend_order( $order->get_id() );
		Deliveries::resend( Deliveries::key_of( Deliveries::entries()[0] ) );

		$this->assertCount( 1, $this->queued_events() );
	}

	public function test_a_dismissed_entry_leaves_the_log_and_cancels_its_retries() {
		$order = $this->new_order();
		$this->erp_down();
		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );
		$this->run_queued_events();
		$key = Deliveries::key_of( Deliveries::entries()[0] );

		Deliveries::dismiss( $key );

		$this->assertSame( array(), Deliveries::entries() );
		$this->assertSame( array(), $this->queued_events() );
		$this->assertSame( 'failed', $this->status_of( $order->get_id() ), 'The order keeps showing that Nube360 did not get it.' );
	}

	public function test_the_log_entries_are_independent_options() {
		$this->erp_down();
		Deliveries::enqueue( array( 'event' => 'stock.updated', 'id' => '1' ) );
		Deliveries::enqueue( array( 'event' => 'stock.updated', 'id' => '2' ) );
		$this->run_queued_events();
		$this->assertCount( 2, Deliveries::entries() );

		delete_option( Deliveries::OPTION_PREFIX . Deliveries::key_of( Deliveries::entries()[0] ) );

		$this->assertCount( 1, Deliveries::entries(), 'Removing one entry does not touch the other.' );
	}

	public function test_an_attempt_in_progress_when_the_entry_is_dismissed_does_not_bring_it_back() {
		$payload = array( 'event' => 'stock.updated', 'id' => '55' );
		$this->erp_down();
		Deliveries::enqueue( $payload );
		$this->run_queued_events(); // First attempt fails: a retry waits and the entry is "retrying".
		$retry = $this->queued_events();
		$this->assertSame( 2, $retry[0]['args'][1] );
		$ids = \ActionScheduler::store()->query_actions( array( 'hook' => Deliveries::HOOK, 'status' => \ActionScheduler_Store::STATUS_PENDING ) );
		\ActionScheduler::store()->log_execution( $ids[0] ); // The retry is being sent right now.

		Deliveries::dismiss( Deliveries::key_of( Deliveries::entries()[0] ) );
		( new Deliveries() )->process( $payload, 2 ); // ...and it fails after the dismissal.

		$this->assertSame( array(), Deliveries::entries(), 'The dismissed entry stays out of the log.' );
		$this->assertSame( array(), $this->queued_events(), 'No new retry chain.' );
	}

	/**
	 * Runs in its own process: it defines WP_UNINSTALL_PLUGIN, which would
	 * stay defined for every later test.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_uninstalling_removes_the_log_and_the_queued_events() {
		$this->erp_down();
		Deliveries::enqueue( array( 'event' => 'stock.updated', 'id' => '1' ) );
		$this->run_queued_events();
		$this->assertNotEmpty( Deliveries::entries() );

		define( 'WP_UNINSTALL_PLUGIN', 'nube360-for-woocommerce/nube360-for-woocommerce.php' );
		include dirname( __DIR__, 2 ) . '/uninstall.php';

		$this->assertSame( array(), Deliveries::entries() );
		$this->assertSame( array(), $this->queued_events() );
	}
}
