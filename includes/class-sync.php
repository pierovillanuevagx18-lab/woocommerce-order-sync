<?php
/**
 * Decides when an order is sent.
 *
 * @package OrderSync
 */

declare( strict_types=1 );

namespace OrderSync;

use WC_Order;
use WC_Order_Item_Product;

defined( 'ABSPATH' ) || exit;

class Sync {

	public const ACTION = 'order_sync_send';
	public const GROUP  = 'order-sync';
	public const DONE   = '_order_sync_sent_at';

	/** Seconds to wait after each failed attempt. */
	private const DELAYS = array( 60, 300, 1800, 7200, 43200 );

	public function __construct( private readonly Client $client ) {}

	public function register(): void {
		// Card payments fire the first one. Cash or transfer orders, marked as paid by
		// hand, only change status. Both can happen for one order: enqueue() copes.
		add_action( 'woocommerce_payment_complete', array( $this, 'enqueue' ) );
		add_action( 'woocommerce_order_status_processing', array( $this, 'enqueue' ) );
		add_action( 'woocommerce_order_status_completed', array( $this, 'enqueue' ) );
		add_action( self::ACTION, array( $this, 'send' ), 10, 2 );

		add_filter( 'woocommerce_order_actions', array( $this, 'add_manual_action' ), 10, 2 );
		add_action( 'woocommerce_order_action_order_sync_retry', array( $this, 'retry_by_hand' ) );
	}

	/** Runs during checkout, so it only writes to the queue. */
	public function enqueue( int|string $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || $order->get_meta( self::DONE ) ) {
			return;
		}
		$this->schedule( $order->get_id(), 1, 0 );
	}

	/** Runs in the background, through Action Scheduler. */
	public function send( int $order_id, int $attempt = 1 ): void {
		$order = wc_get_order( $order_id );
		// It may have been sent, refunded or deleted while it waited.
		if ( ! $order instanceof WC_Order || $order->get_meta( self::DONE ) || ! $order->is_paid() ) {
			return;
		}

		// The key is the same in every attempt. If an answer gets lost, the API can tell
		// that it already has this order.
		$key                      = 'order-' . md5( home_url() ) . '-' . $order->get_id();
		list( $result, $detail ) = $this->client->send( $key, $this->payload( $order ) );

		if ( Result::Sent === $result ) {
			$order->update_meta_data( self::DONE, gmdate( 'c' ) );
			$order->save();
			$order->add_order_note( "Order Sync: sent ($detail)." );
			return;
		}

		$delay = self::DELAYS[ $attempt - 1 ] ?? null;
		if ( Result::Retry === $result && null !== $delay ) {
			$this->schedule( $order->get_id(), $attempt + 1, $delay );
			$order->add_order_note( "Order Sync: attempt $attempt failed ($detail). Trying again later." );
			return;
		}
		$order->add_order_note( "Order Sync: not sent ($detail). Fix the cause and use the order action to send it again." );
	}

	/**
	 * Adds "send again" to the order screen, only when it makes sense.
	 *
	 * @param array<string, string> $actions Existing actions.
	 * @return array<string, string>
	 */
	public function add_manual_action( array $actions, ?WC_Order $order = null ): array {
		if ( $order && $order->is_paid() && ! $order->get_meta( self::DONE ) ) {
			$actions['order_sync_retry'] = __( 'Send to the external API', 'order-sync' );
		}
		return $actions;
	}

	public function retry_by_hand( WC_Order $order ): void {
		$this->enqueue( $order->get_id() );
	}

	private function schedule( int $order_id, int $attempt, int $delay ): void {
		$args = array( $order_id, $attempt );
		if ( ! as_has_scheduled_action( self::ACTION, $args, self::GROUP ) ) {
			as_schedule_single_action( time() + $delay, self::ACTION, $args, self::GROUP );
		}
	}

	/**
	 * What leaves the shop. It has no customer data on purpose: add only what the other
	 * system needs.
	 *
	 * @return array<string, mixed>
	 */
	private function payload( WC_Order $order ): array {
		$items = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			$items[] = array(
				'product_id' => $item->get_product_id(),
				'sku'        => $product ? $product->get_sku() : '',
				'name'       => $item->get_name(),
				'quantity'   => $item->get_quantity(),
				'total'      => wc_format_decimal( $item->get_total(), 2 ),
			);
		}
		return array(
			'id'       => $order->get_id(),
			'number'   => $order->get_order_number(),
			'currency' => $order->get_currency(),
			// Text, not a float: 129.90 must not arrive as 129.9 or 129.89999.
			'total'    => wc_format_decimal( $order->get_total(), 2 ),
			'items'    => $items,
		);
	}
}
