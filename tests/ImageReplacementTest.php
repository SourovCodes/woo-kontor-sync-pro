<?php
/**
 * Tests for noticing an image Kontor has replaced under the same filename.
 *
 * @package WooKontorSync
 */

namespace WooKontorSync\Tests;

use WooKontorSync\Sync\ProductSync;
use WooKontorSync\Sync\Status;
use WC_Product_Simple;
use WP_UnitTestCase;

require_once __DIR__ . '/doubles/SpyProductSync.php';

/**
 * Images are deduplicated on their source URL, so a photograph replaced in Kontor
 * while keeping its filename used to be reused for ever: the rest of the article
 * arrived and the shop went on showing the old picture. The host is now asked how
 * large the file is, and a different answer means downloading it again.
 */
class ImageReplacementTest extends WP_UnitTestCase {

	/**
	 * Base URL the test settings point at.
	 */
	const BASE = 'https://images.example.test/';

	/**
	 * Files written for a test, removed afterwards.
	 *
	 * @var string[]
	 */
	private $temporary = array();

	/**
	 * Remove anything a test left on disk.
	 *
	 * @return void
	 */
	public function tear_down() {
		foreach ( $this->temporary as $file ) {
			if ( file_exists( $file ) ) {
				wp_delete_file( $file );
			}
		}

		$this->temporary = array();

		remove_all_filters( 'woo_kontor_sync_confirm_reused_images' );

		parent::tear_down();
	}

	/**
	 * A sync whose network calls are answered from a script.
	 *
	 * @param array $canned Map of URL to a temporary file path or a WP_Error.
	 * @return SpyProductSync Configured spy.
	 */
	private function sync( array $canned = array() ) {
		$sync         = new SpyProductSync( null, array( 'image_base_url' => self::BASE ) );
		$sync->canned = $canned;

		return $sync;
	}

	/**
	 * An attachment this plugin downloaded from a URL, with a file of a known size.
	 *
	 * @param string $url   URL it came from.
	 * @param int    $bytes How large to make the file.
	 * @return int Attachment ID.
	 */
	private function downloaded_from( $url, $bytes ) {
		$uploads = wp_upload_dir();
		$path    = trailingslashit( $uploads['path'] ) . wp_unique_filename( $uploads['path'], basename( $url ) );

		file_put_contents( $path, str_repeat( 'x', $bytes ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A fixture file, not a plugin write.

		$this->temporary[] = $path;

		$attachment_id = (int) self::factory()->attachment->create_object(
			array(
				'file'           => $path,
				'post_mime_type' => 'image/jpeg',
			)
		);

		update_post_meta( $attachment_id, '_wp_attached_file', _wp_relative_upload_path( $path ) );
		update_post_meta( $attachment_id, ProductSync::META_IMAGE_SOURCE, $url );

		return $attachment_id;
	}

	/**
	 * A real JPEG in a temporary file, as a completed download would leave behind.
	 *
	 * @return string Path to the file.
	 */
	private function downloaded_image() {
		$image = imagecreatetruecolor( 20, 20 );
		imagefilledrectangle( $image, 0, 0, 20, 20, imagecolorallocate( $image, 30, 60, 120 ) );

		$file = wp_tempnam( 'kontor-image.jpg' );
		imagejpeg( $image, $file );

		$this->temporary[] = $file;

		return $file;
	}

	/**
	 * A product carrying the given featured image.
	 *
	 * @param int    $image_id Featured image.
	 * @param string $sku      Article number.
	 * @return WC_Product_Simple Saved product.
	 */
	private function product( $image_id, $sku = 'DUS103623' ) {
		$product = new WC_Product_Simple();
		$product->set_sku( $sku );
		$product->set_regular_price( '10.00' );
		$product->set_image_id( $image_id );
		$product->save();

		return $product;
	}

	/**
	 * Start a product run, so import_images() accepts the work.
	 *
	 * @return int Run identifier.
	 */
	private function current_run() {
		return Status::start( ProductSync::JOB );
	}

	/**
	 * The same size on the host means the same file, and nothing is fetched.
	 *
	 * @return void
	 */
	public function test_an_unchanged_image_is_reused() {
		$url      = self::BASE . 'DUS103623_001.jpg';
		$existing = $this->downloaded_from( $url, 512 );

		$sync                       = $this->sync();
		$sync->head_lengths[ $url ] = 512;

		$resolved = $sync->run_resolve( array( $url ), 0, 'DUS103623' );

		$this->assertSame( array( $existing ), $resolved );
		$this->assertSame( array( array( $url ) ), $sync->head_batches );
		$this->assertSame( array(), $sync->batches );
	}

	/**
	 * A different size means the photograph was replaced, and it is downloaded again.
	 *
	 * @return void
	 */
	public function test_a_replaced_image_is_downloaded_again() {
		$url      = self::BASE . 'DUS103623_001.jpg';
		$existing = $this->downloaded_from( $url, 512 );

		$sync                       = $this->sync( array( $url => $this->downloaded_image() ) );
		$sync->head_lengths[ $url ] = 900;

		$resolved = $sync->run_resolve( array( $url ), 0, 'DUS103623' );

		$this->assertSame( array( array( $url ) ), $sync->batches );
		$this->assertCount( 1, $resolved );
		$this->assertNotSame( $existing, $resolved[0] );

		// The new copy is what the next article sharing this URL is given.
		$this->assertSame( $resolved[0], $this->call_lookup( $sync, $url ) );
	}

	/**
	 * A host that will not answer keeps the copy this plugin downloaded.
	 *
	 * Unlike an adoption candidate, this file did come from that URL; a silent host is
	 * no reason to fetch it again.
	 *
	 * @return void
	 */
	public function test_a_silent_host_keeps_the_copy() {
		$url      = self::BASE . 'DUS103623_001.jpg';
		$existing = $this->downloaded_from( $url, 512 );

		$sync = $this->sync();

		$this->assertSame( array( $existing ), $sync->run_resolve( array( $url ), 0, 'DUS103623' ) );
		$this->assertSame( array(), $sync->batches );
	}

	/**
	 * A replacement that cannot be fetched leaves the old picture rather than a hole.
	 *
	 * And the hash stays unstamped, so the next change to the article tries again.
	 *
	 * @return void
	 */
	public function test_a_failed_replacement_keeps_the_old_image_and_the_hash_open() {
		$url      = self::BASE . 'DUS103623_001.jpg';
		$existing = $this->downloaded_from( $url, 512 );
		$product  = $this->product( $existing );

		// Nothing canned, so the download fails.
		$sync                       = $this->sync();
		$sync->head_lengths[ $url ] = 900;

		$sync->import_images( $product->get_id(), array( 'DUS103623_001.jpg' ), $this->current_run() );

		$refreshed = wc_get_product( $product->get_id() );

		$this->assertSame( $existing, (int) $refreshed->get_image_id() );
		$this->assertSame( '', (string) $refreshed->get_meta( ProductSync::META_IMAGE_HASH ) );
	}

	/**
	 * End to end: the product shows the new picture and the old one is discarded.
	 *
	 * @return void
	 */
	public function test_the_product_moves_to_the_new_image_and_the_old_one_goes() {
		$url      = self::BASE . 'DUS103623_001.jpg';
		$existing = $this->downloaded_from( $url, 512 );
		$product  = $this->product( $existing );

		$sync                       = $this->sync( array( $url => $this->downloaded_image() ) );
		$sync->head_lengths[ $url ] = 900;

		$sync->import_images( $product->get_id(), array( 'DUS103623_001.jpg' ), $this->current_run() );

		$refreshed = wc_get_product( $product->get_id() );

		$this->assertNotSame( $existing, (int) $refreshed->get_image_id() );
		$this->assertNotSame( '', (string) $refreshed->get_meta( ProductSync::META_IMAGE_HASH ) );
		$this->assertNull( get_post( $existing ), 'Nothing else used the old copy.' );
	}

	/**
	 * An old copy another product still shows is left for that product.
	 *
	 * @return void
	 */
	public function test_an_old_copy_still_in_use_elsewhere_is_kept() {
		$url      = self::BASE . 'DUS103623_001.jpg';
		$existing = $this->downloaded_from( $url, 512 );
		$product  = $this->product( $existing );

		$this->product( $existing, 'DUS103624' );

		$sync                       = $this->sync( array( $url => $this->downloaded_image() ) );
		$sync->head_lengths[ $url ] = 900;

		$sync->import_images( $product->get_id(), array( 'DUS103623_001.jpg' ), $this->current_run() );

		$this->assertNotNull( get_post( $existing ) );
	}

	/**
	 * The comparison is made against the original upload, not a scaled copy.
	 *
	 * WordPress attaches a scaled copy of a large image; measured instead of the
	 * original, every such image would look replaced on every change to its article.
	 *
	 * @return void
	 */
	public function test_a_scaled_image_is_measured_by_its_original() {
		$url      = self::BASE . 'DUS103623_001.jpg';
		$existing = $this->downloaded_from( $url, 300 );

		$uploads  = wp_upload_dir();
		$original = trailingslashit( $uploads['path'] ) . 'DUS103623_001-original.jpg';

		file_put_contents( $original, str_repeat( 'x', 2048 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A fixture file, not a plugin write.

		$this->temporary[] = $original;

		wp_update_attachment_metadata( $existing, array( 'original_image' => basename( $original ) ) );

		$sync                       = $this->sync();
		$sync->head_lengths[ $url ] = 2048;

		$this->assertSame( array( $existing ), $sync->run_resolve( array( $url ), 0, 'DUS103623' ) );
		$this->assertSame( array(), $sync->batches );
	}

	/**
	 * A URL differing only in case is a different file, and is never answered by the old one.
	 *
	 * What happened on 3ag.education: Kontor began listing "dus103623_001.jpg", a new
	 * photograph, beside the old "DUS103623_001.jpg". The database's case-insensitive
	 * collation matched the two, and the shop kept the old picture.
	 *
	 * @return void
	 */
	public function test_a_url_differing_only_in_case_is_not_the_same_image() {
		$old     = self::BASE . 'DUS103623_001.jpg';
		$new     = self::BASE . 'dus103623_001.jpg';
		$stored  = $this->downloaded_from( $old, 187885 );
		$product = $this->product( $stored );

		$this->assertSame( 0, $this->call_lookup( $this->sync(), $new ) );

		// The old file is on the product under the same name, so it is an adoption
		// candidate — but the host reports a different size for the new URL.
		$sync                       = $this->sync( array( $new => $this->downloaded_image() ) );
		$sync->head_lengths[ $new ] = 183253;

		$sync->import_images( $product->get_id(), array( 'dus103623_001.jpg' ), $this->current_run() );

		$this->assertSame( array( array( $new ) ), $sync->batches );

		$refreshed = wc_get_product( $product->get_id() );

		$this->assertNotSame( $stored, (int) $refreshed->get_image_id() );
		$this->assertSame( $new, get_post_meta( (int) $refreshed->get_image_id(), ProductSync::META_IMAGE_SOURCE, true ) );
	}

	/**
	 * The check can be switched off.
	 *
	 * @return void
	 */
	public function test_the_filter_turns_the_check_off() {
		$url      = self::BASE . 'DUS103623_001.jpg';
		$existing = $this->downloaded_from( $url, 512 );

		add_filter( 'woo_kontor_sync_confirm_reused_images', '__return_false' );

		$sync                       = $this->sync();
		$sync->head_lengths[ $url ] = 900;

		$this->assertSame( array( $existing ), $sync->run_resolve( array( $url ), 0, 'DUS103623' ) );
		$this->assertSame( array(), $sync->head_batches );
	}

	/**
	 * Ask the sync which attachment it would reuse for a URL.
	 *
	 * @param SpyProductSync $sync Sync to ask.
	 * @param string         $url  Source URL.
	 * @return int Attachment ID.
	 */
	private function call_lookup( $sync, $url ) {
		$method = new \ReflectionMethod( $sync, 'attachment_for_source' );
		$method->setAccessible( true );

		return $method->invoke( $sync, $url );
	}
}
