<?php
namespace Nube360\WooCommerce\Tests\Integration;

use Nube360\WooCommerce\Images;
use Nube360\WooCommerce\SizeGuides;
use WP_Error;

/**
 * Size guides (size charts) that Nube360 sends: storage, which guide applies to
 * a product (brand + category, with the nearest parent category) and the
 * `[nube360_size_guide]` shortcode.
 *
 * @covers \Nube360\WooCommerce\SizeGuides
 */
class SizeGuidesTest extends TestCase {

	const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

	/**
	 * @var SizeGuides
	 */
	private $guides;

	/**
	 * URLs the fake image host served.
	 *
	 * @var string[]
	 */
	private $downloads = array();

	public function set_up() {
		parent::set_up();

		if ( ! taxonomy_exists( 'product_brand' ) ) {
			$this->markTestSkipped( 'This WooCommerce has no product_brand taxonomy.' );
		}

		$this->guides    = new SizeGuides();
		$this->downloads = array();
		add_filter( 'pre_http_request', array( $this, 'serve_images' ), 10, 3 );
		// Most tests run the download in the request, not in Action Scheduler.
		add_filter( 'nube360_wc_images_in_background', '__return_false' );
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'serve_images' ), 10 );
		unset( $GLOBALS['product'] );
		parent::tear_down();
	}

	/**
	 * The fake image host: any URL under images.test is a PNG.
	 */
	public function serve_images( $preempt, $args, $url ) {
		if ( 0 !== strpos( $url, 'https://images.test/' ) ) {
			return $preempt;
		}

		$this->downloads[] = $url;

		if ( false !== strpos( $url, 'broken' ) ) {
			return new WP_Error( 'http_request_failed', 'Connection refused' );
		}

		file_put_contents( $args['filename'], base64_decode( self::PNG ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		return array(
			'headers'  => array( 'content-type' => 'image/png' ),
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'body'     => '',
		);
	}

	private function brand( $name = 'Nike' ) {
		return (int) self::factory()->term->create( array( 'taxonomy' => 'product_brand', 'name' => $name ) );
	}

	private function category( $name, $parent = 0 ) {
		return (int) self::factory()->term->create( array( 'taxonomy' => 'product_cat', 'name' => $name, 'parent' => $parent ) );
	}

	private function product( $brand_id, array $category_ids ) {
		$product_id = self::factory()->post->create( array( 'post_type' => 'product', 'post_status' => 'publish' ) );
		if ( $brand_id ) {
			wp_set_object_terms( $product_id, array( $brand_id ), 'product_brand' );
		}
		wp_set_object_terms( $product_id, $category_ids, 'product_cat' );

		return $product_id;
	}

	/**
	 * Creates a guide through the same method the API uses. Returns its id.
	 */
	private function guide( $brand_id, array $category_ids, $image = 'https://images.test/guide.png' ) {
		$result = $this->guides->sync( $brand_id, $category_ids, $image );
		$this->assertIsArray( $result, 'The guide was not created.' );

		return (int) $result['id'];
	}

	// Storage.

	public function test_it_stores_a_guide_with_its_brand_categories_and_image() {
		$brand = $this->brand();
		$shirt = $this->category( 'Shirts' );

		$result = $this->guides->sync( $brand, array( $shirt ), 'https://images.test/guide.png', null, 'nike-shirts.png' );

		$id = (int) $result['id'];
		$this->assertSame( SizeGuides::POST_TYPE, get_post_type( $id ) );
		$this->assertSame( $brand, (int) get_post_meta( $id, SizeGuides::META_BRAND, true ) );
		$this->assertSame( array( $shirt ), array_map( 'intval', get_post_meta( $id, SizeGuides::META_CATEGORIES, true ) ) );
		$this->assertNotEmpty( get_post_thumbnail_id( $id ), 'The image is in the Media Library.' );
		$this->assertSame( array( 'https://images.test/guide.png' ), $this->downloads );
	}

	public function test_syncing_the_same_guide_again_does_not_duplicate_the_guide_or_the_image() {
		$brand = $this->brand();
		$shirt = $this->category( 'Shirts' );
		$first = $this->guides->sync( $brand, array( $shirt ), 'https://images.test/guide.png' );
		$image = get_post_thumbnail_id( (int) $first['id'] );

		$second = $this->guides->sync( $brand, array( $shirt ), 'https://images.test/guide.png', $first['id'] );

		$this->assertSame( $first['id'], $second['id'] );
		$this->assertSame( $image, get_post_thumbnail_id( (int) $first['id'] ) );
		$this->assertCount( 1, $this->downloads, 'The image is not downloaded twice.' );
		$this->assertCount( 1, get_posts( array( 'post_type' => SizeGuides::POST_TYPE, 'numberposts' => -1, 'post_status' => 'any' ) ) );
	}

	public function test_with_an_id_it_updates_the_categories_and_replaces_the_image() {
		$brand = $this->brand();
		$shirt = $this->category( 'Shirts' );
		$pants = $this->category( 'Pants' );
		$first = $this->guides->sync( $brand, array( $shirt ), 'https://images.test/a.png' );
		$old   = get_post_thumbnail_id( (int) $first['id'] );

		$this->guides->sync( $brand, array( $shirt, $pants ), 'https://images.test/b.png', $first['id'] );

		$this->assertEqualsCanonicalizing( array( $shirt, $pants ), array_map( 'intval', get_post_meta( (int) $first['id'], SizeGuides::META_CATEGORIES, true ) ) );
		$this->assertNotSame( $old, get_post_thumbnail_id( (int) $first['id'] ) );
		$this->assertNull( get_post( $old ), 'The previous image the plugin downloaded is deleted.' );
	}

	public function test_a_missing_brand_categories_or_image_is_rejected() {
		$brand = $this->brand();
		$shirt = $this->category( 'Shirts' );

		$no_brand = $this->guides->sync( 999999, array( $shirt ), 'https://images.test/a.png' );
		$no_cats  = $this->guides->sync( $brand, array( 999999 ), 'https://images.test/a.png' );
		$no_image = $this->guides->sync( $brand, array( $shirt ), '' );

		foreach ( array( $no_brand, $no_cats, $no_image ) as $result ) {
			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 400, $result->get_error_data()['status'] );
		}
	}

	public function test_deleting_a_guide_removes_it_and_its_image() {
		$id    = $this->guide( $this->brand(), array( $this->category( 'Shirts' ) ) );
		$image = get_post_thumbnail_id( $id );

		$this->assertSame( array( 'success' => true ), $this->guides->delete( $id ) );

		$this->assertNull( get_post( $id ) );
		$this->assertNull( get_post( $image ) );
		$this->assertInstanceOf( WP_Error::class, $this->guides->delete( $id ) );
		$this->assertInstanceOf( WP_Error::class, $this->guides->delete( 999999 ) );
	}

	// Which guide applies to a product.

	public function test_a_product_gets_the_guide_of_its_brand_and_category() {
		$brand = $this->brand();
		$shirt = $this->category( 'Shirts' );
		$id    = $this->guide( $brand, array( $shirt ) );

		$this->assertSame( $id, $this->guides->find_for_product( $this->product( $brand, array( $shirt ) ) ) );
	}

	public function test_a_subcategory_without_a_guide_inherits_the_one_of_its_parent() {
		$brand = $this->brand();
		$shirt = $this->category( 'Shirts' );
		$polo  = $this->category( 'Polos', $shirt );
		$sport = $this->category( 'Sport polos', $polo );
		$id    = $this->guide( $brand, array( $shirt ) );

		$this->assertSame( $id, $this->guides->find_for_product( $this->product( $brand, array( $sport ) ) ) );
	}

	public function test_the_nearest_category_wins_over_a_farther_parent() {
		$brand  = $this->brand();
		$shirt  = $this->category( 'Shirts' );
		$polo   = $this->category( 'Polos', $shirt );
		$parent = $this->guide( $brand, array( $shirt ) );
		$own    = $this->guide( $brand, array( $polo ) );

		$this->assertSame( $own, $this->guides->find_for_product( $this->product( $brand, array( $polo ) ) ) );
		$this->assertNotSame( $parent, $own );
	}

	public function test_with_several_categories_the_nearest_guide_wins() {
		$brand = $this->brand();
		$shirt = $this->category( 'Shirts' );
		$polo  = $this->category( 'Polos', $shirt );
		$pants = $this->category( 'Pants' );
		$far   = $this->guide( $brand, array( $shirt ) );
		$near  = $this->guide( $brand, array( $pants ) );

		$this->assertSame( $near, $this->guides->find_for_product( $this->product( $brand, array( $polo, $pants ) ) ) );
		$this->assertNotSame( $far, $near );
	}

	public function test_a_guide_of_another_brand_does_not_apply() {
		$nike  = $this->brand( 'Nike' );
		$adi   = $this->brand( 'Adidas' );
		$shirt = $this->category( 'Shirts' );
		$this->guide( $nike, array( $shirt ) );

		$this->assertNull( $this->guides->find_for_product( $this->product( $adi, array( $shirt ) ) ) );
		$this->assertNull( $this->guides->find_for_product( $this->product( 0, array( $shirt ) ) ), 'A product without brand has no guide.' );
	}

	public function test_a_variation_uses_the_guide_of_its_parent_product() {
		$brand     = $this->brand();
		$shirt     = $this->category( 'Shirts' );
		$id        = $this->guide( $brand, array( $shirt ) );
		$parent_id = $this->product( $brand, array( $shirt ) );
		$variation = self::factory()->post->create( array( 'post_type' => 'product_variation', 'post_parent' => $parent_id ) );

		$this->assertSame( $id, $this->guides->find_for_product( $variation ) );
	}

	// Changes made in WordPress or in the ERP to the brand or the category.

	public function test_deleting_a_brand_deletes_its_guides() {
		$brand = $this->brand();
		$id    = $this->guide( $brand, array( $this->category( 'Shirts' ) ) );

		wp_delete_term( $brand, 'product_brand' );

		$this->assertNull( get_post( $id ) );
	}

	public function test_deleting_a_category_removes_it_from_the_guide_and_deletes_a_guide_left_without_categories() {
		$brand = $this->brand();
		$shirt = $this->category( 'Shirts' );
		$pants = $this->category( 'Pants' );
		$both  = $this->guide( $brand, array( $shirt, $pants ) );
		$alone = $this->guide( $this->brand( 'Adidas' ), array( $shirt ) );

		wp_delete_term( $shirt, 'product_cat' );

		$this->assertSame( array( $pants ), array_map( 'intval', get_post_meta( $both, SizeGuides::META_CATEGORIES, true ) ) );
		$this->assertNull( get_post( $alone ) );
	}

	// Image download in the background (like the images of a product).

	private function enable_background_processing() {
		remove_filter( 'nube360_wc_images_in_background', '__return_false' );
	}

	private function pending_image_actions() {
		return as_get_scheduled_actions(
			array(
				'hook'     => Images::SIZE_GUIDE_HOOK,
				'group'    => Images::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 50,
			)
		);
	}

	public function test_with_background_processing_the_request_does_not_wait_for_the_image() {
		$this->enable_background_processing();
		$brand = $this->brand();
		$shirt = $this->category( 'Shirts' );

		$result = $this->guides->sync( $brand, array( $shirt ), 'https://images.test/guide.png' );

		$this->assertIsArray( $result );
		$id = (int) $result['id'];
		$this->assertSame( array(), $this->downloads, 'The request does not download the image.' );
		$this->assertEmpty( get_post_thumbnail_id( $id ) );
		$actions = $this->pending_image_actions();
		$this->assertCount( 1, $actions );
		$this->assertSame( array( $id, 1 ), array_values( $actions )[0]->get_args() );
	}

	public function test_a_guide_without_its_image_yet_renders_nothing() {
		$this->enable_background_processing();
		$brand = $this->brand();
		$shirt = $this->category( 'Shirts' );
		$this->guides->sync( $brand, array( $shirt ), 'https://images.test/guide.png' );
		$GLOBALS['product'] = wc_get_product( $this->product( $brand, array( $shirt ) ) );

		$this->assertSame( '', do_shortcode( '[nube360_size_guide]' ) );
	}

	public function test_the_queued_action_downloads_the_image_when_it_runs() {
		$this->enable_background_processing();
		$id = (int) $this->guides->sync( $this->brand(), array( $this->category( 'Shirts' ) ), 'https://images.test/guide.png' )['id'];

		( new Images() )->process_post_image( $id, 1 );

		$this->assertNotEmpty( get_post_thumbnail_id( $id ) );
		$this->assertSame( array( 'https://images.test/guide.png' ), $this->downloads );
	}

	public function test_syncing_again_while_the_image_is_pending_keeps_only_the_last_url() {
		$this->enable_background_processing();
		$brand = $this->brand();
		$shirt = $this->category( 'Shirts' );
		$id    = (int) $this->guides->sync( $brand, array( $shirt ), 'https://images.test/a.png' )['id'];
		$this->guides->sync( $brand, array( $shirt ), 'https://images.test/b.png', $id );

		( new Images() )->process_post_image( $id, 1 );

		$this->assertSame( array( 'https://images.test/b.png' ), $this->downloads, 'The action reads the last wanted image.' );
	}

	public function test_a_new_image_sent_while_the_previous_one_downloads_is_queued() {
		global $wpdb;
		$this->enable_background_processing();
		$brand   = $this->brand();
		$shirt   = $this->category( 'Shirts' );
		$id      = (int) $this->guides->sync( $brand, array( $shirt ), 'https://images.test/a.png' )['id'];
		$running = $this->pending_downloads();
		$this->assertCount( 1, $running );
		$wpdb->update( $wpdb->actionscheduler_actions, array( 'status' => \ActionScheduler_Store::STATUS_RUNNING ), array( 'action_id' => reset( $running ) ) ); // phpcs:ignore

		$this->guides->sync( $brand, array( $shirt ), 'https://images.test/b.png', $id );

		$this->assertCount( 1, $this->pending_downloads(), 'The running download already read the old URL.' );
	}

	/**
	 * Ids of the pending image downloads of size guides.
	 *
	 * @return array
	 */
	private function pending_downloads() {
		return as_get_scheduled_actions(
			array(
				'hook'   => Images::SIZE_GUIDE_HOOK,
				'group'  => Images::GROUP,
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			),
			'ids'
		);
	}

	public function test_a_failed_download_keeps_the_old_image_and_is_retried_with_a_growing_wait() {
		$brand = $this->brand();
		$shirt = $this->category( 'Shirts' );
		$id    = $this->guide( $brand, array( $shirt ), 'https://images.test/old.png' );
		$old   = get_post_thumbnail_id( $id );
		$this->enable_background_processing();

		$result = $this->guides->sync( $brand, array( $shirt ), 'https://images.test/broken.png', $id );

		$this->assertSame( (string) $id, $result['id'], 'The request answers right away, whatever happens with the image.' );
		( new Images() )->process_post_image( $id, 1 );
		( new Images() )->process_post_image( $id, 2 );

		$this->assertSame( $old, get_post_thumbnail_id( $id ), 'The chart the guide had stays.' );
		$second = as_next_scheduled_action( Images::SIZE_GUIDE_HOOK, array( $id, 2 ), Images::GROUP );
		$third  = as_next_scheduled_action( Images::SIZE_GUIDE_HOOK, array( $id, 3 ), Images::GROUP );
		$this->assertEqualsWithDelta( time() + 60, $second, 5, 'First retry after 1 minute.' );
		$this->assertEqualsWithDelta( time() + 120, $third, 5, 'Second retry after 2 minutes.' );
	}

	public function test_after_the_last_attempt_the_action_fails_so_it_stays_visible() {
		$brand = $this->brand();
		$id    = (int) $this->guides->sync( $brand, array( $this->category( 'Shirts' ) ), 'https://images.test/broken.png' )['id'];

		$this->expectException( \Exception::class );
		( new Images() )->process_post_image( $id, Images::MAX_ATTEMPTS );
	}

	public function test_a_queued_action_for_a_deleted_guide_does_nothing() {
		( new Images() )->process_post_image( 999999, 1 );

		$this->assertSame( array(), $this->downloads );
	}

	// Hooks and markup.

	public function test_the_plugin_registers_the_size_guide_hooks_exactly_once() {
		global $wp_filter;
		$registered = function () use ( &$wp_filter ) {
			$count = 0;
			foreach ( $wp_filter['delete_product_cat']->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					if ( is_array( $function ) && $function[0] instanceof SizeGuides ) {
						++$count;
					}
				}
			}
			return $count;
		};
		$this->assertSame( 1, $registered(), 'Plugin calls init_hooks() once.' );

		new SizeGuides();

		$this->assertSame( 1, $registered(), 'The REST controller creates the class on each request.' );
	}

	public function test_two_shortcodes_of_the_same_guide_get_different_dialog_ids() {
		$brand = $this->brand();
		$shirt = $this->category( 'Shirts' );
		$this->guide( $brand, array( $shirt ) );
		$GLOBALS['product'] = wc_get_product( $this->product( $brand, array( $shirt ) ) );

		$html = do_shortcode( '[nube360_size_guide][nube360_size_guide]' );

		preg_match_all( '/<dialog id="([^"]+)"/', $html, $dialogs );
		preg_match_all( '/data-nube360-size-guide="([^"]+)"/', $html, $openers );
		$this->assertCount( 2, $dialogs[1] );
		$this->assertNotSame( $dialogs[1][0], $dialogs[1][1] );
		$this->assertSame( $dialogs[1], $openers[1], 'Each button opens its own dialog.' );
	}

	// Shortcode.

	public function test_the_shortcode_renders_a_button_that_opens_the_image_in_a_modal() {
		$brand = $this->brand();
		$shirt = $this->category( 'Shirts' );
		$id    = $this->guide( $brand, array( $shirt ) );
		$GLOBALS['product'] = wc_get_product( $this->product( $brand, array( $shirt ) ) );

		$html = do_shortcode( '[nube360_size_guide]' );

		$this->assertStringContainsString( 'Size guide', $html );
		$this->assertStringContainsString( wp_get_attachment_url( get_post_thumbnail_id( $id ) ), $html );
		$this->assertMatchesRegularExpression( '/<dialog|role="dialog"/', $html, 'The image is inside a modal.' );
	}

	public function test_the_shortcode_with_product_id_works_outside_the_product_loop() {
		$brand = $this->brand();
		$shirt = $this->category( 'Shirts' );
		$id    = $this->guide( $brand, array( $shirt ) );
		$other = $this->product( $this->brand( 'Adidas' ), array( $shirt ) );
		$mine  = $this->product( $brand, array( $shirt ) );
		$GLOBALS['product'] = wc_get_product( $other );

		$html = do_shortcode( '[nube360_size_guide product_id="' . $mine . '"]' );

		$this->assertStringContainsString( wp_get_attachment_url( get_post_thumbnail_id( $id ) ), $html );
	}

	public function test_the_shortcode_renders_nothing_if_no_guide_applies() {
		$GLOBALS['product'] = wc_get_product( $this->product( $this->brand(), array( $this->category( 'Shirts' ) ) ) );

		$this->assertSame( '', do_shortcode( '[nube360_size_guide]' ) );
		$this->assertSame( '', do_shortcode( '[nube360_size_guide product_id="999999"]' ) );
		unset( $GLOBALS['product'] );
		$this->assertSame( '', do_shortcode( '[nube360_size_guide]' ), 'Without a product there is nothing to render.' );
	}

	public function test_the_html_can_be_changed_with_a_filter() {
		$brand = $this->brand();
		$shirt = $this->category( 'Shirts' );
		$id    = $this->guide( $brand, array( $shirt ) );
		$GLOBALS['product'] = wc_get_product( $this->product( $brand, array( $shirt ) ) );
		$received = array();
		add_filter(
			'nube360_wc_size_guide_html',
			function ( $html, $guide_id, $product_id ) use ( &$received ) {
				$received = array( $guide_id, $product_id );
				return '<a class="custom">Talles</a>';
			},
			10,
			3
		);

		$this->assertSame( '<a class="custom">Talles</a>', do_shortcode( '[nube360_size_guide]' ) );
		$this->assertSame( $id, $received[0] );
	}

	// REST API.

	public function test_the_api_creates_updates_and_deletes_a_guide() {
		$brand = $this->brand();
		$shirt = $this->category( 'Shirts' );
		$pants = $this->category( 'Pants' );

		$created = $this->api_ok( 'POST', '/size-guides', array( 'brand_id' => (string) $brand, 'category_ids' => array( (string) $shirt ), 'image' => 'https://images.test/guide.png', 'image_name' => 'g.png' ) );
		$this->assertNotEmpty( $created['id'] );

		$updated = $this->api_ok( 'POST', '/size-guides', array( 'id' => $created['id'], 'brand_id' => (string) $brand, 'category_ids' => array( (string) $shirt, (string) $pants ), 'image' => 'https://images.test/guide.png' ) );
		$this->assertSame( $created['id'], $updated['id'] );
		$this->assertCount( 2, get_post_meta( (int) $created['id'], SizeGuides::META_CATEGORIES, true ) );

		$this->api_ok( 'DELETE', '/size-guides/' . $created['id'] );
		$this->assertNull( get_post( (int) $created['id'] ) );
		$this->assertSame( 404, $this->api( 'DELETE', '/size-guides/' . $created['id'] )->get_status() );
	}

	public function test_the_api_rejects_an_invalid_guide_and_a_missing_key() {
		$response = $this->api( 'POST', '/size-guides', array( 'brand_id' => '999999', 'category_ids' => array( '1' ), 'image' => 'https://images.test/a.png' ) );
		$this->assertSame( 400, $response->get_status() );

		$denied = $this->api( 'POST', '/size-guides', array( 'brand_id' => '1', 'category_ids' => array( '1' ), 'image' => 'https://images.test/a.png' ), array(), null );
		$this->assertContains( $denied->get_status(), array( 401, 403 ) );
	}

	public function test_a_change_that_comes_from_the_api_does_not_notify_the_erp() {
		$brand = $this->brand();
		$shirt = $this->category( 'Shirts' );

		$created = $this->api_ok( 'POST', '/size-guides', array( 'brand_id' => (string) $brand, 'category_ids' => array( (string) $shirt ), 'image' => 'https://images.test/guide.png' ) );
		$this->api_ok( 'DELETE', '/size-guides/' . $created['id'] );

		$this->assertSame( array(), $this->sent_events() );
	}
}
