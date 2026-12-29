<?php
/**
 * Size guides: the size chart Nube360 keeps for each brand.
 *
 * Nube360 sends each guide (brand, image): a brand has one guide. The plugin
 * stores it as a private post and finds the guide of a product when it
 * renders the `[nube360_size_guide]` shortcode, from the brand the product
 * has at that moment, so a change of brand needs no event.
 *
 * @package Nube360\WooCommerce
 */

namespace Nube360\WooCommerce;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Storage, lookup and shortcode of the size guides.
 */
class SizeGuides {

	/**
	 * Private post type that holds one guide: the featured image is the chart.
	 *
	 * @var string
	 */
	const POST_TYPE = 'nube360_size_guide';

	/**
	 * Post meta: term id of the brand (product_brand) the guide is for.
	 *
	 * @var string
	 */
	const META_BRAND = '_nube360_wc_brand_id';

	/**
	 * Counts the dialogs rendered in this request, to give each one its own id.
	 *
	 * @var int
	 */
	private static $rendered = 0;

	/**
	 * Hooks the post type, the shortcode and the cleanup of brands. It is
	 * called once, by the plugin: the REST controller creates the class on
	 * each request just to use its methods.
	 */
	public function init_hooks() {
		add_action( 'init', array( $this, 'register_post_type' ) );
		add_shortcode( 'nube360_size_guide', array( $this, 'render_shortcode' ) );
		add_action( 'delete_product_brand', array( $this, 'on_brand_deleted' ) );
	}

	/**
	 * Registers the post type: not public, not in menus, not queryable.
	 */
	public function register_post_type() {
		register_post_type(
			self::POST_TYPE,
			array(
				'label'               => __( 'Size guides', 'nube360-for-woocommerce' ),
				'public'              => false,
				'show_ui'             => false,
				'show_in_rest'        => false,
				'exclude_from_search' => true,
				'rewrite'             => false,
				'supports'            => array( 'title', 'thumbnail' ),
			)
		);
	}

	/**
	 * Creates or updates the guide of a brand. A brand has only one guide:
	 * without a valid `$id`, the guide the brand already has is updated; with
	 * one, that guide is updated and moved to the brand, and the previous
	 * guide of the brand is deleted.
	 *
	 * @param int|string      $brand_id   Term id of the brand.
	 * @param string          $image_url  URL of the chart image.
	 * @param int|string|null $id         Id of the guide Nube360 has for it (optional).
	 * @param string          $image_name File name for the downloaded image (optional).
	 *
	 * @return array|WP_Error {id: string} or WP_Error.
	 */
	public function sync( $brand_id, $image_url, $id = null, $image_name = '' ) {
		$brand_ids = ( new Brands() )->resolve_ids( array( $brand_id ) );

		if ( empty( $brand_ids ) ) {
			return $this->invalid( 'nube360_wc_invalid_size_guide_brand', __( 'The brand of the size guide does not exist.', 'nube360-for-woocommerce' ) );
		}

		if ( '' === trim( (string) $image_url ) ) {
			return $this->invalid( 'nube360_wc_invalid_size_guide_image', __( 'The image of the size guide is required.', 'nube360-for-woocommerce' ) );
		}

		$brand_id = (int) $brand_ids[0];
		$id       = absint( $id );
		$title    = $this->title( $brand_id );

		if ( ! $id || self::POST_TYPE !== get_post_type( $id ) ) {
			$existing = $this->guides_of_brands( array( $brand_id ) );
			$id       = $existing ? $existing[0] : 0;
		}

		if ( ! $id ) {
			$id = wp_insert_post(
				array(
					'post_type'   => self::POST_TYPE,
					'post_status' => 'publish',
					'post_title'  => $title,
				)
			);

			if ( is_wp_error( $id ) || ! $id ) {
				return $this->invalid( 'nube360_wc_size_guide_not_saved', __( 'The size guide could not be saved.', 'nube360-for-woocommerce' ), 500 );
			}
		} else {
			wp_update_post(
				array(
					'ID'         => $id,
					'post_title' => $title,
				)
			);
		}

		// One guide for each brand: another guide of this brand is replaced by this one.
		foreach ( $this->guides_of_brands( array( $brand_id ) ) as $other_id ) {
			if ( $other_id !== $id ) {
				$this->delete( $other_id );
			}
		}

		update_post_meta( $id, self::META_BRAND, $brand_id );

		// The download runs in the background: the request answers right away, and
		// a guide without its image yet renders nothing.
		Images::schedule_post_image( $id, $image_url, $image_name );

		return array( 'id' => (string) $id );
	}

	/**
	 * Deletes a guide and the image the plugin had downloaded for it.
	 *
	 * @param int|string $id Guide id.
	 *
	 * @return array|WP_Error {success: true}, or WP_Error if it is not a guide.
	 */
	public function delete( $id ) {
		$id = absint( $id );

		if ( ! $id || self::POST_TYPE !== get_post_type( $id ) ) {
			return new WP_Error(
				'nube360_wc_size_guide_not_found',
				__( 'The size guide does not exist.', 'nube360-for-woocommerce' ),
				array( 'status' => 404 )
			);
		}

		Images::sync_post_image( $id, '' );
		wp_delete_post( $id, true );

		return array( 'success' => true );
	}

	/**
	 * Finds the guide that applies to a product: the one of its brand. If the
	 * product has several brands, the oldest guide wins.
	 *
	 * @param int $product_id Product id (a variation uses its parent).
	 *
	 * @return int|null Guide id.
	 */
	public function find_for_product( $product_id ) {
		$product_id = $this->parent_product_id( (int) $product_id );
		$brand_ids  = array_map( 'intval', ( new Brands() )->ids_for_product( $product_id ) );

		if ( empty( $brand_ids ) ) {
			return null;
		}

		$guides = $this->guides_of_brands( $brand_ids );

		return $guides ? $guides[0] : null;
	}

	/**
	 * Shortcode `[nube360_size_guide product_id=""]`. Without `product_id` it
	 * uses the current product. It renders nothing if no guide applies.
	 *
	 * @param array|string $atts Shortcode attributes.
	 *
	 * @return string
	 */
	public function render_shortcode( $atts ) {
		$atts       = shortcode_atts( array( 'product_id' => 0 ), (array) $atts, 'nube360_size_guide' );
		$product_id = absint( $atts['product_id'] );

		if ( ! $product_id ) {
			global $product;

			$product_id = is_object( $product ) && method_exists( $product, 'get_id' ) ? (int) $product->get_id() : 0;
		}

		if ( ! $product_id || ! wc_get_product( $product_id ) ) {
			return '';
		}

		$guide_id = $this->find_for_product( $product_id );
		$image_id = $guide_id ? (int) get_post_thumbnail_id( $guide_id ) : 0;

		if ( ! $guide_id || ! $image_id ) {
			return '';
		}

		wp_enqueue_style( 'nube360-wc-size-guide', URL . 'assets/size-guide.css', array(), VERSION );
		wp_enqueue_script( 'nube360-wc-size-guide', URL . 'assets/size-guide.js', array(), VERSION, true );

		$dialog = 'nube360-wc-size-guide-' . $guide_id . '-' . ( ++self::$rendered );
		$html   = '<div class="nube360-wc-size-guide">'
			. '<button type="button" class="nube360-wc-size-guide__open" data-nube360-size-guide="' . esc_attr( $dialog ) . '">'
			. esc_html__( 'Size guide', 'nube360-for-woocommerce' )
			. '</button>'
			. '<dialog id="' . esc_attr( $dialog ) . '" class="nube360-wc-size-guide__dialog" aria-label="' . esc_attr__( 'Size guide', 'nube360-for-woocommerce' ) . '">'
			. '<button type="button" class="nube360-wc-size-guide__close" aria-label="' . esc_attr__( 'Close', 'nube360-for-woocommerce' ) . '">&times;</button>'
			. wp_get_attachment_image( $image_id, 'full', false, array( 'loading' => 'lazy' ) )
			. '</dialog>'
			. '</div>';

		/**
		 * Filters the HTML of the size guide.
		 *
		 * @param string $html       Default HTML: a button and a modal with the image.
		 * @param int    $guide_id   Guide id.
		 * @param int    $product_id Product id.
		 */
		return (string) apply_filters( 'nube360_wc_size_guide_html', $html, $guide_id, $product_id );
	}

	/**
	 * A brand was deleted: its guide goes too.
	 *
	 * @param int $term_id Brand term id.
	 */
	public function on_brand_deleted( $term_id ) {
		foreach ( $this->guides_of_brands( array( (int) $term_id ) ) as $guide_id ) {
			$this->delete( $guide_id );
		}
	}

	/**
	 * Ids of the guides of some brands, oldest first.
	 *
	 * @param int[] $brand_ids Brand term ids.
	 *
	 * @return int[]
	 */
	private function guides_of_brands( array $brand_ids ) {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'        => self::POST_TYPE,
					'post_status'      => 'any',
					'numberposts'      => -1,
					'fields'           => 'ids',
					'orderby'          => 'ID',
					'order'            => 'ASC',
					'suppress_filters' => true,
					'meta_query'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						array(
							'key'     => self::META_BRAND,
							'value'   => $brand_ids,
							'compare' => 'IN',
						),
					),
				)
			)
		);
	}

	/**
	 * Product that owns the brand: the parent of a variation.
	 *
	 * @param int $product_id Product or variation id.
	 *
	 * @return int
	 */
	private function parent_product_id( $product_id ) {
		if ( 'product_variation' === get_post_type( $product_id ) ) {
			return (int) wp_get_post_parent_id( $product_id );
		}

		return $product_id;
	}

	/**
	 * Readable title of a guide, for debugging only (the post is private).
	 *
	 * @param int $brand_id Brand term id.
	 *
	 * @return string
	 */
	private function title( $brand_id ) {
		$brand = get_term( $brand_id, Brands::TAXONOMY );

		return $brand && ! is_wp_error( $brand ) ? $brand->name : '';
	}

	/**
	 * Builds an error for an invalid guide.
	 *
	 * @param string $code    Error code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 *
	 * @return WP_Error
	 */
	private function invalid( $code, $message, $status = 400 ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
