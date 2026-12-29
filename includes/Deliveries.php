<?php
/**
 * Delivery of the events the plugin sends to Nube360: they are queued in
 * Action Scheduler instead of being sent during the request, retried with
 * growing waits when Nube360 does not answer 2xx, and left visible (order
 * status, log, admin notice) when they run out of attempts.
 *
 * @package Nube360\WooCommerce
 */

namespace Nube360\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Queue, retries and log of the outgoing events.
 */
class Deliveries {

	/**
	 * Action Scheduler hook that sends one event: args are the payload and the
	 * attempt number (1 for the first send).
	 *
	 * @var string
	 */
	const HOOK = 'nube360_wc_send_event';

	/**
	 * Action Scheduler group (to filter them in WooCommerce > Status >
	 * Scheduled Actions).
	 *
	 * @var string
	 */
	const GROUP = 'nube360-for-woocommerce';

	/**
	 * Order meta with the delivery status of its "order.created" event:
	 * pending, sent or failed.
	 *
	 * @var string
	 */
	const META_STATUS = '_nube360_wc_sync_status';

	/**
	 * Order meta with the last error of its "order.created" event.
	 *
	 * @var string
	 */
	const META_ERROR = '_nube360_wc_sync_error';

	/**
	 * Prefix of the options that hold the events not delivered yet (the log):
	 * one option per event, so two requests never overwrite each other's
	 * entries.
	 *
	 * @var string
	 */
	const OPTION_PREFIX = 'nube360_wc_delivery_';

	/**
	 * Prefix of the short-lived marks that tell an attempt running right now
	 * that its entry was dismissed.
	 *
	 * @var string
	 */
	const DISMISSED_PREFIX = 'nube360_wc_dismissed_';

	/**
	 * How many events the log keeps (the oldest go first).
	 *
	 * @var int
	 */
	const MAX_ENTRIES = 100;

	/**
	 * Hooks the action that sends an event. It has to be instantiated on every
	 * request, the ones run by Action Scheduler included.
	 */
	public function __construct() {
		add_action( self::HOOK, array( $this, 'process' ), 10, 2 );
	}

	/**
	 * Seconds to wait before each retry. The first send is immediate and there
	 * is one retry per item of the list. Filterable with
	 * `nube360_wc_retry_delays`.
	 *
	 * @return int[]
	 */
	public static function delays() {
		$delays = apply_filters( 'nube360_wc_retry_delays', array( 60, 300, 900, 1800, 3600, 7200, 14400, 28800 ) );

		return array_values( array_map( 'intval', (array) $delays ) );
	}

	/**
	 * Queues an event. The same pending event is not queued twice (a stock
	 * edited several times, an order that fires both checkout hooks, a retry
	 * already waiting): the ERP reads the current data when it receives it.
	 * An event that is being sent right now does not count as pending: the
	 * ERP may have read the item already, so the new change needs its own send.
	 *
	 * @param array $payload Body to send ({event, id, variant_id?}).
	 * @param bool  $force   Queue it even if its order already has a status
	 *                       (a manual resend).
	 */
	public static function enqueue( $payload, $force = false ) {
		if ( '' === trim( (string) get_option( 'nube360_url', '' ) ) ) {
			return;
		}

		$order = self::order_of( $payload );
		if ( $order ) {
			if ( ! $force && '' !== (string) $order->get_meta( self::META_STATUS ) ) {
				return;
			}
			self::set_order_status( $order, 'pending' );
		}

		if ( ! self::can_queue() ) {
			// Without Action Scheduler it is sent right away, as before the queue existed.
			self::deliver( $payload, 1 );
			return;
		}

		if ( self::has_pending( $payload ) ) {
			return;
		}

		as_enqueue_async_action( self::HOOK, array( $payload, 1 ), self::GROUP );
	}

	/**
	 * Whether the event waits in the queue, as a first send or as any retry.
	 * Actions that are running now do not count.
	 *
	 * @param array $payload Event payload.
	 * @return bool
	 */
	private static function has_pending( $payload ) {
		foreach ( range( 1, count( self::delays() ) + 1 ) as $attempt ) {
			$found = as_get_scheduled_actions(
				array(
					'hook'     => self::HOOK,
					'args'     => array( $payload, $attempt ),
					'group'    => self::GROUP,
					'status'   => \ActionScheduler_Store::STATUS_PENDING,
					'per_page' => 1,
				),
				'ids'
			);
			if ( ! empty( $found ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The Action Scheduler action: sends the event; if it fails, schedules the
	 * retry or, out of attempts, gives it up as failed.
	 *
	 * @param array $payload Body to send.
	 * @param int   $attempt Attempt number, from 1.
	 */
	public function process( $payload, $attempt = 1 ) {
		self::deliver( $payload, $attempt );
	}

	/**
	 * Sends the event (see process()). Static so that the fallback without
	 * Action Scheduler does not need another instance, which would hook the
	 * action a second time.
	 *
	 * @param array $payload Body to send.
	 * @param int   $attempt Attempt number, from 1.
	 */
	private static function deliver( $payload, $attempt ) {
		$attempt = max( 1, (int) $attempt );
		$client  = new HttpClient();
		$result  = $client->post( 'ecommerce/notifications/central', $payload );
		$order   = self::order_of( $payload );

		if ( $result['success'] ) {
			self::forget( $payload );
			if ( $order ) {
				self::set_order_status( $order, 'sent' );
			}
			return;
		}

		$delays = self::delays();
		$retry  = $attempt <= count( $delays ) && self::can_queue();
		$error  = '' !== $result['error'] ? $result['error'] : __( 'No answer from Nube360.', 'nube360-for-woocommerce' );

		self::log_failure( $payload, $attempt, $error, $retry );

		// Dismissed while this attempt was running: it must not come back to the log or retry.
		if ( get_transient( self::DISMISSED_PREFIX . self::key_of( self::entry_of( $payload ) ) ) ) {
			delete_transient( self::DISMISSED_PREFIX . self::key_of( self::entry_of( $payload ) ) );
			return;
		}

		if ( $retry ) {
			// A newer send of the same event may be waiting already: it covers this one.
			if ( ! self::has_pending( $payload ) ) {
				as_schedule_single_action( time() + $delays[ $attempt - 1 ], self::HOOK, array( $payload, $attempt + 1 ), self::GROUP );
			}
			self::record( $payload, 'retrying', $attempt, $error );
			return;
		}

		self::record( $payload, 'failed', $attempt, $error );
		if ( $order ) {
			self::set_order_status( $order, 'failed', $error );
		}
	}

	/**
	 * Sends again the "order.created" event of an order, by hand.
	 *
	 * @param int $order_id Order id.
	 */
	public static function resend_order( $order_id ) {
		self::enqueue(
			array(
				'event' => 'order.created',
				'id'    => (string) $order_id,
			),
			true
		);
	}

	/**
	 * Sends again an event of the log, by hand.
	 *
	 * @param string $key Key of the entry (see entries()).
	 */
	public static function resend( $key ) {
		foreach ( self::entries() as $entry ) {
			if ( self::key_of( $entry ) !== $key ) {
				continue;
			}

			$payload = array(
				'event' => $entry['event'],
				'id'    => $entry['id'],
			);
			if ( '' !== $entry['variant_id'] ) {
				$payload['variant_id'] = $entry['variant_id'];
			}

			self::enqueue( $payload, true );
			return;
		}
	}

	/**
	 * Takes an event out of the log by hand and cancels what is still queued
	 * for it. An order keeps its "failed" status, so it still shows that
	 * Nube360 did not receive it.
	 *
	 * @param string $key Key of the entry (see entries()).
	 */
	public static function dismiss( $key ) {
		foreach ( self::entries() as $entry ) {
			if ( self::key_of( $entry ) !== $key ) {
				continue;
			}

			$payload = array(
				'event' => $entry['event'],
				'id'    => $entry['id'],
			);
			if ( '' !== $entry['variant_id'] ) {
				$payload['variant_id'] = $entry['variant_id'];
			}

			if ( self::can_queue() ) {
				foreach ( range( 1, count( self::delays() ) + 1 ) as $attempt ) {
					as_unschedule_all_actions( self::HOOK, array( $payload, $attempt ), self::GROUP );
				}
			}

			$order = self::order_of( $payload );
			if ( $order ) {
				self::set_order_status( $order, 'failed', __( 'Dismissed from the log.', 'nube360-for-woocommerce' ) );
			}

			// An attempt that is running now cannot be cancelled: it will see this mark when it fails.
			set_transient( self::DISMISSED_PREFIX . $key, 1, HOUR_IN_SECONDS );
			delete_option( self::OPTION_PREFIX . $key );
			return;
		}
	}

	/**
	 * Identity of an event (the fields that make its log key).
	 *
	 * @param array $payload Event payload.
	 * @return array
	 */
	private static function entry_of( $payload ) {
		return array(
			'event'      => (string) $payload['event'],
			'id'         => (string) $payload['id'],
			'variant_id' => isset( $payload['variant_id'] ) ? (string) $payload['variant_id'] : '',
		);
	}

	/**
	 * The events that were not delivered yet, newest first.
	 *
	 * @return array[] Each one: event, id, variant_id, status (retrying|failed), attempts, error, time.
	 */
	public static function entries() {
		return array_slice( self::all_entries(), 0, self::MAX_ENTRIES );
	}

	/**
	 * Every entry stored, newest first (entries() keeps the newest ones).
	 *
	 * @return array[]
	 */
	private static function all_entries() {
		global $wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( self::OPTION_PREFIX ) . '%'
			)
		);

		$entries = array();
		foreach ( (array) $rows as $row ) {
			$entry = maybe_unserialize( $row->option_value );
			if ( is_array( $entry ) && isset( $entry['event'], $entry['id'], $entry['variant_id'], $entry['time'] ) ) {
				$entries[] = $entry;
			}
		}

		usort(
			$entries,
			function ( $a, $b ) {
				return $b['time'] - $a['time'];
			}
		);

		return $entries;
	}

	/**
	 * Key of a log entry (a resend link carries it).
	 *
	 * @param array $entry Entry of the log.
	 * @return string
	 */
	public static function key_of( $entry ) {
		return md5( $entry['event'] . '|' . $entry['id'] . '|' . $entry['variant_id'] );
	}

	/**
	 * Whether Action Scheduler can be used (only after it was initialized).
	 *
	 * @return bool
	 */
	private static function can_queue() {
		return function_exists( 'as_enqueue_async_action' ) && did_action( 'action_scheduler_init' );
	}

	/**
	 * The order of an "order.created" payload, if it is one.
	 *
	 * @param array $payload Event payload.
	 * @return \WC_Order|null
	 */
	private static function order_of( $payload ) {
		if ( empty( $payload['event'] ) || 'order.created' !== $payload['event'] ) {
			return null;
		}

		$order = wc_get_order( (int) $payload['id'] );

		return $order ? $order : null;
	}

	/**
	 * Stores the delivery status of an order.
	 *
	 * @param \WC_Order $order  Order.
	 * @param string    $status pending, sent or failed.
	 * @param string    $error  Last error, if it failed.
	 */
	private static function set_order_status( $order, $status, $error = '' ) {
		$order->update_meta_data( self::META_STATUS, $status );
		$order->update_meta_data( self::META_ERROR, $error );
		$order->save_meta_data();
	}

	/**
	 * Writes the failure to the WooCommerce log (WooCommerce > Status > Logs,
	 * source "nube360-for-woocommerce"). It does not depend on WP_DEBUG.
	 *
	 * @param array  $payload Event payload.
	 * @param int    $attempt Attempt that failed.
	 * @param string $error   Error of the attempt.
	 * @param bool   $retry   Whether another attempt is scheduled.
	 */
	private static function log_failure( $payload, $attempt, $error, $retry ) {
		$message = sprintf(
			'Failed to deliver %1$s %2$s to Nube360 (attempt %3$d, %4$s): %5$s',
			$payload['event'],
			$payload['id'],
			$attempt,
			$retry ? 'will retry' : 'gave up',
			$error
		);

		wc_get_logger()->error( $message, array( 'source' => 'nube360-for-woocommerce' ) );
	}

	/**
	 * Puts (or updates) an event in the log.
	 *
	 * @param array  $payload  Event payload.
	 * @param string $status   retrying or failed.
	 * @param int    $attempts Attempts made so far.
	 * @param string $error    Last error.
	 */
	private static function record( $payload, $status, $attempts, $error ) {
		$entry = array(
			'event'      => (string) $payload['event'],
			'id'         => (string) $payload['id'],
			'variant_id' => isset( $payload['variant_id'] ) ? (string) $payload['variant_id'] : '',
			'status'     => $status,
			'attempts'   => (int) $attempts,
			'error'      => (string) $error,
			'time'       => time(),
		);

		update_option( self::OPTION_PREFIX . self::key_of( $entry ), $entry, false );

		// The log keeps the newest entries only.
		foreach ( array_slice( self::all_entries(), self::MAX_ENTRIES ) as $old ) {
			delete_option( self::OPTION_PREFIX . self::key_of( $old ) );
		}
	}

	/**
	 * Takes an event out of the log (it was delivered).
	 *
	 * @param array $payload Event payload.
	 */
	private static function forget( $payload ) {
		delete_option(
			self::OPTION_PREFIX . self::key_of(
				array(
					'event'      => (string) $payload['event'],
					'id'         => (string) $payload['id'],
					'variant_id' => isset( $payload['variant_id'] ) ? (string) $payload['variant_id'] : '',
				)
			)
		);
	}
}
