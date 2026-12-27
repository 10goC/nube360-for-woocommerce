<?php
/**
 * Builds the GET /orders/{id} payload from a WooCommerce order.
 *
 * @package Nube360\WooCommerce
 */

namespace Nube360\WooCommerce;

use WC_Order;
use WC_Order_Item_Product;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Mapping of WooCommerce orders to the format Nube360 expects.
 */
class Orders {

	/**
	 * Gets an order in the REST contract format.
	 *
	 * @param int $id Order id.
	 *
	 * @return array|WP_Error
	 */
	public function get( $id ) {
		$order = wc_get_order( absint( $id ) );

		if ( ! $order ) {
			return new WP_Error(
				'nube360_wc_order_not_found',
				__( 'The requested order does not exist.', 'nube360-for-woocommerce' ),
				array( 'status' => 404 )
			);
		}

		return array(
			'id'             => (string) $order->get_id(),
			'customer'       => $this->format_customer( $order ),
			'items'          => $this->format_items( $order ),
			'total'          => (float) $order->get_total(),
			'payment_method' => $order->get_payment_method_title() ? $order->get_payment_method_title() : $order->get_payment_method(),
		);
	}

	/**
	 * Shapes the customer/billing data of an order.
	 *
	 * "tax_id" (national ID / tax number) is not a native WooCommerce field.
	 * The one typed at checkout and saved in the order (see TaxId::ORDER_META_KEY)
	 * wins; if there is none, the one the customer registered with is used, and
	 * it is null when neither exists. Sites that capture it elsewhere can
	 * override it with the nube360_wc_order_tax_id filter.
	 *
	 * Besides the billing data it sends the phone, the state name, the carrier
	 * (nube360_wc_order_transport filter) and the shipping address, the latter
	 * only when it differs from the billing one.
	 *
	 * @param WC_Order $order Order.
	 *
	 * @return array
	 */
	private function format_customer( $order ) {
		$name = trim( $order->get_formatted_billing_full_name() );
		if ( '' === $name ) {
			$name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		}

		$address = trim( $order->get_billing_address_1() . ' ' . $order->get_billing_address_2() );

		$customer_id = $order->get_customer_id();
		$entered     = TaxId::normalize( $order->get_meta( TaxId::ORDER_META_KEY ) );
		$registered  = $customer_id ? TaxId::get_for_user( $customer_id ) : '';
		$tax_id      = '' !== $entered ? $entered : $registered;

		/**
		 * Lets the site fill in or override the customer's tax ID,
		 * e.g. if it captures it through a custom checkout field.
		 *
		 * @param string|null $tax_id Tax ID typed at checkout or registered by the customer, null if none.
		 * @param WC_Order    $order  Order.
		 */
		$tax_id = apply_filters( 'nube360_wc_order_tax_id', '' !== $tax_id ? $tax_id : null, $order );

		/**
		 * Lets the site tell Nube360 which carrier the customer asked for,
		 * e.g. from a custom checkout field.
		 *
		 * @param string|null $transport Carrier name, null if none.
		 * @param WC_Order    $order     Order.
		 */
		$transport = apply_filters( 'nube360_wc_order_transport', null, $order );

		$customer = array(
			'name'       => $name,
			'email'      => $order->get_billing_email(),
			'phone'      => $order->get_billing_phone(),
			'tax_id'     => $tax_id,
			'address'    => $address,
			'city'       => $order->get_billing_city(),
			'state'      => $order->get_billing_state(),
			'state_name' => self::state_name( $order->get_billing_country(), $order->get_billing_state() ),
			'postcode'   => $order->get_billing_postcode(),
			'country'    => $order->get_billing_country(),
			'transport'  => $transport ? (string) $transport : null,
			'shipping'   => $this->format_shipping( $order, $address ),
		);

		return $customer;
	}

	/**
	 * Name of a state/province from its WooCommerce code (e.g. AR "C" is the city of Buenos Aires).
	 *
	 * @param string $country Country code.
	 * @param string $state   State code.
	 *
	 * @return string|null Null when WooCommerce does not know it.
	 */
	private static function state_name( $country, $state ) {
		if ( '' === $state || ! function_exists( 'WC' ) ) {
			return null;
		}

		$states = WC()->countries->get_states( $country );

		return isset( $states[ $state ] ) ? $states[ $state ] : null;
	}

	/**
	 * Shapes the shipping address, only when it differs from the billing one.
	 *
	 * @param WC_Order $order           Order.
	 * @param string   $billing_address Billing address (lines 1 and 2).
	 *
	 * @return array|null Null when there is no shipping address or it is the billing one.
	 */
	private function format_shipping( $order, $billing_address ) {
		if ( ! $order->has_shipping_address() ) {
			return null;
		}

		$shipping = array(
			'name'       => trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() ),
			'address'    => trim( $order->get_shipping_address_1() . ' ' . $order->get_shipping_address_2() ),
			'city'       => $order->get_shipping_city(),
			'state'      => $order->get_shipping_state(),
			'state_name' => self::state_name( $order->get_shipping_country(), $order->get_shipping_state() ),
			'postcode'   => $order->get_shipping_postcode(),
			'country'    => $order->get_shipping_country(),
		);

		$same = $shipping['address'] === $billing_address
			&& $shipping['city'] === $order->get_billing_city()
			&& $shipping['state'] === $order->get_billing_state()
			&& $shipping['postcode'] === $order->get_billing_postcode()
			&& $shipping['country'] === $order->get_billing_country();

		return $same ? null : $shipping;
	}

	/**
	 * Shapes the items (lines) of an order.
	 *
	 * @param WC_Order $order Order.
	 *
	 * @return array[]
	 */
	private function format_items( $order ) {
		$items = array();

		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$product = $item->get_product();
			$sku     = $product ? $product->get_sku() : '';

			$items[] = array(
				'sku'      => $sku ? $sku : null,
				'quantity' => (int) $item->get_quantity(),
				'price'    => $item->get_quantity() > 0 ? (float) ( $item->get_total() / $item->get_quantity() ) : (float) $item->get_total(),
				'name'     => $item->get_name(),
			);
		}

		return $items;
	}
}
