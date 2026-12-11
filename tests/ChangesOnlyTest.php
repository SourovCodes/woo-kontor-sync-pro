<?php
/**
 * Tests for product runs that read only the articles Kontor has changed.
 *
 * @package WooKontorSync
 */

namespace WooKontorSync\Tests;

use ActionScheduler;
use ActionScheduler_Store;
use WC_Product_Simple;
use WooKontorSync\Admin\Settings;
use WooKontorSync\Sync\Preflight;
use WooKontorSync\Sync\ProductSync;
use WooKontorSync\Sync\Scheduler;
use WooKontorSync\Sync\Status;
use WP_UnitTestCase;

/**
 * A scheduled product run between weekly full walks asks Kontor for updatefrom the
 * newest change already seen. What matters most is what such a run must never do:
 * draft, trash or measure the catalogue on the strength of the handful of articles it
 * read — and that whenever there is doubt, the run falls back to a full walk.
 */
class ChangesOnlyTest extends WP_UnitTestCase {

	/**
	 * Request bodies the fake transport received, decoded.
	 *
	 * @var array[]
	 */
	private $bodies = array();

	/**
	 * Start each test with no change log, no catalogue measurement and a verified connection.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		$this->bodies = array();

		delete_option( ProductSync::CHANGES_OPTION );
		delete_option( ProductSync::CATALOGUE_OPTION );
		delete_option( Status::OPTION_KEY );

		set_transient( Preflight::CONNECTION_CACHE, 1, Preflight::CONNECTION_TTL );
	}

	/**
	 * Drop the fake transport and the filters a test added.
	 *
	 * @return void
	 */
	public function tear_down() {
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'woo_kontor_sync_full_walk_every' );

		parent::tear_down();
	}

	/**
	 * With nothing recorded, a scheduled run reads the whole catalogue.
	 *
	 * @return void
	 */
	public function test_the_first_run_is_a_full_walk() {
		$this->sync()->start();

		$this->assertSame( '', $this->queued_page()->get_args()['since'] );
	}

	/**
	 * After a full walk, a scheduled run asks for changes from a day before the newest one seen.
	 *
	 * @return void
	 */
	public function test_a_scheduled_run_after_a_full_walk_reads_changes_only() {
		$this->record( '2026-12-10T14:26:21.83' );

		$this->sync()->start();

		$this->assertSame( '2026-12-09T14:26:21', $this->queued_page()->get_args()['since'] );
	}

	/**
	 * Run now reads the whole catalogue whatever is recorded.
	 *
	 * @return void
	 */
	public function test_a_requested_run_is_always_a_full_walk() {
		$this->record( '2026-12-10T14:26:21.83' );

		$this->sync()->start( true );

		$this->assertSame( '', $this->queued_page()->get_args()['since'] );
	}

	/**
	 * A full walk older than a week brings the next scheduled run back to the whole catalogue.
	 *
	 * @return void
	 */
	public function test_a_stale_full_walk_forces_another() {
		$this->record( '2026-12-10T14:26:21.83', time() - ProductSync::FULL_WALK_EVERY - 1 );

		$this->sync()->start();

		$this->assertSame( '', $this->queued_page()->get_args()['since'] );
	}

	/**
	 * A setting that changes which articles arrive forces a full walk.
	 *
	 * Widening the manufacturer filter brings in articles that have not changed at
	 * all, and a changes-only run would never see them.
	 *
	 * @return void
	 */
	public function test_a_changed_manufacturer_filter_forces_a_full_walk() {
		$this->record( '2026-12-10T14:26:21.83' );

		$this->sync( array( 'manufacturer_ids' => array( '084' ) ) )->start();

		$this->assertSame( '', $this->queued_page()->get_args()['since'] );
	}

	/**
	 * The filter can turn changes-only runs off altogether.
	 *
	 * @return void
	 */
	public function test_the_filter_can_make_every_run_a_full_walk() {
		$this->record( '2026-12-10T14:26:21.83' );

		add_filter( 'woo_kontor_sync_full_walk_every', '__return_zero' );

		$this->sync()->start();

		$this->assertSame( '', $this->queued_page()->get_args()['since'] );
	}

	/**
	 * Run now asks for a full walk; the schedule does not.
	 *
	 * @return void
	 */
	public function test_run_now_queues_a_full_walk() {
		update_option(
			Settings::OPTION_KEY,
			array(
				'api_base_url' => 'https://erp.example.test/api/v1/kontor',
				'api_key'      => 'test-key-123',
			)
		);

		$this->assertTrue( Scheduler::trigger( 'products' ) );
		$this->assertSame( array( 'full' => true ), $this->fetch_queued( Scheduler::ACTION_SYNC_PRODUCTS )->get_args() );
	}

	/**
	 * A changes-only run sends updatefrom, completes without finalising, and leaves everything else alone.
	 *
	 * The product of ours that it did not read has not changed — it has not left the
	 * catalogue — and stays published. The catalogue measurement is not overwritten by
	 * the handful of rows this read.
	 *
	 * @return void
	 */
	public function test_a_changes_only_run_never_drafts_or_measures() {
		update_option(
			ProductSync::CATALOGUE_OPTION,
			array(
				'size'   => 5004,
				'braked' => 0,
			),
			false
		);

		/*
		 * Pinned rather than left to record()'s default, which reads time() when it runs. The
		 * assertion at the end would otherwise read the clock a second time, and fail whenever
		 * the test crossed a second boundary in between.
		 */
		$full_at = time() - HOUR_IN_SECONDS;

		$this->record( '2026-12-10T14:26:21.83', $full_at );

		$untouched = $this->synced_product( 'DUS100001', 1000 );
		$since     = '2026-12-09T14:26:21';

		$this->serve(
			array(
				array(
					$this->article( 'DUS103623', '2026-12-11T09:00:00.5' ),
					$this->article( 'DUS103624', '2026-12-10T08:00:00' ),
				),
				array(),
			)
		);

		$run  = Status::start( ProductSync::JOB );
		$sync = $this->sync();

		$sync->import_page( 0, $run, 1, $since );
		$this->assertSame( $since, $this->bodies[0]['filter']['updatefrom'] );
		$this->assertSame( $since, $this->queued_page()->get_args()['since'], 'the next page lost the filter' );

		$sync->import_page( 2, $run, 1, $since );

		$this->assertNull( $this->fetch_queued( Scheduler::ACTION_SYNC_PRODUCTS_FINALISE ), 'a changes-only run reached finalise()' );
		$this->assertSame( 'success', Status::get( ProductSync::JOB )['state'] );
		$this->assertSame( 'publish', wc_get_product( $untouched )->get_status() );
		$this->assertSame( 5004, (int) get_option( ProductSync::CATALOGUE_OPTION )['size'] );
		$this->assertSame( 2, (int) Status::get( ProductSync::JOB )['counts']['created'] );

		// The watermark moved up to the newest change read; the full walk's date did not move.
		$state = ProductSync::changes_state();

		$this->assertSame( '2026-12-11T09:00:00.5', $state['since'] );
		$this->assertSame( $full_at, $state['full_at'] );
	}

	/**
	 * A full walk records the newest change it read, when it finished and the settings it ran under.
	 *
	 * @return void
	 */
	public function test_a_full_walk_records_the_watermark() {
		$this->serve(
			array(
				array(
					$this->article( 'DUS103623', '2026-12-10T14:26:21.83' ),
					$this->article( 'DUS103624', '2026-05-19T17:10:16.917' ),
				),
				array(),
			)
		);

		$run  = Status::start( ProductSync::JOB );
		$sync = $this->sync();

		$sync->import_page( 0, $run );
		$sync->import_page( 2, $run );
		$this->assertArrayNotHasKey( 'updatefrom', $this->bodies[0]['filter'] );

		$sync->finalise( $run );

		$state = ProductSync::changes_state();

		$this->assertSame( '2026-12-10T14:26:21.83', $state['since'] );
		$this->assertSame( (int) $run, $state['full_at'], 'the full walk was not stamped with when it started' );

		// And the next scheduled run reads changes alone.
		Status::finish( ProductSync::JOB );
		$this->sync()->start();

		$this->assertSame( '2026-12-09T14:26:21', $this->queued_page()->get_args()['since'] );
	}

	/**
	 * Kontor ignoring updatefrom stops the run and sends the next one back to a full walk.
	 *
	 * It answers a value it cannot parse with the whole catalogue and still reports
	 * success. Walking that would be a full walk that cannot finalise.
	 *
	 * @return void
	 */
	public function test_an_ignored_filter_stops_the_run_and_forces_a_full_walk() {
		$this->record( '2026-12-10T14:26:21.83' );

		$this->serve(
			array(
				array(
					$this->article( 'DUS103623', '2026-12-10T14:26:21.83' ),
					$this->article( 'DUS103624', '2026-05-19T17:10:16.917' ),
				),
			)
		);

		$run = Status::start( ProductSync::JOB );
		$this->sync()->import_page( 0, $run, 1, '2026-12-09T14:26:21' );

		$this->assertSame( 'failed', Status::get( ProductSync::JOB )['state'] );
		$this->assertSame( 0, wc_get_product_id_by_sku( 'DUS103623' ), 'a page Kontor did not filter was imported' );
		$this->assertFalse( get_option( ProductSync::CHANGES_OPTION ) );
	}

	/**
	 * A run that fails halfway does not move the watermark.
	 *
	 * It has not read everything after the old one, so moving it would skip the rest.
	 *
	 * @return void
	 */
	public function test_a_failed_run_leaves_the_watermark_where_it_was() {
		$this->record( '2026-12-10T14:26:21.83' );

		$this->serve( array( array( $this->article( 'DUS103623', '2026-12-11T09:00:00' ) ) ) );

		$run = Status::start( ProductSync::JOB );
		$this->sync()->import_page( 0, $run, 1, '2026-12-09T14:26:21' );

		// The run dies here, before the empty page that would complete it.
		$state = ProductSync::changes_state();

		$this->assertSame( '2026-12-10T14:26:21.83', $state['since'] );
		$this->assertSame( '2026-12-11T09:00:00', $state['pending'] );
	}

	/**
	 * The watermark never moves backwards.
	 *
	 * The day of overlap re-reads older rows; that must not send the next run further back.
	 *
	 * @return void
	 */
	public function test_an_overlap_re_read_does_not_move_the_watermark_back() {
		$this->record( '2026-12-10T14:26:21.83' );

		$this->serve( array( array( $this->article( 'DUS103623', '2026-12-09T20:00:00' ) ), array() ) );

		$run  = Status::start( ProductSync::JOB );
		$sync = $this->sync();

		$sync->import_page( 0, $run, 1, '2026-12-09T14:26:21' );
		$sync->import_page( 1, $run, 1, '2026-12-09T14:26:21' );

		$this->assertSame( '2026-12-10T14:26:21.83', ProductSync::changes_state()['since'] );
	}

	/**
	 * A shop on a daily or longer schedule keeps a full walk on every run.
	 *
	 * Changes-only runs exist to make frequent schedules cheap. On a daily schedule they
	 * would replace six full walks a week, and with them the overnight drafting of what
	 * Kontor dropped.
	 *
	 * @return void
	 */
	public function test_a_daily_schedule_always_walks_in_full() {
		$this->record( '2026-12-10T14:26:21.83' );

		$this->sync( array( 'product_sync_interval' => DAY_IN_SECONDS ) )->start();

		$this->assertSame( '', $this->queued_page()->get_args()['since'] );
	}

	/**
	 * A weekly schedule is not thinned out by the length of the walk.
	 *
	 * The next run starts a week after the last one *started*; measured from when it
	 * finished, it would come up short and every second weekly run would read changes alone.
	 *
	 * @return void
	 */
	public function test_the_full_walk_is_dated_from_its_start() {
		Status::start( ProductSync::JOB );

		// The walk took twenty minutes.
		$all                                = get_option( Status::OPTION_KEY );
		$all[ ProductSync::JOB ]['started'] = time() - 20 * MINUTE_IN_SECONDS;
		update_option( Status::OPTION_KEY, $all, false );

		$this->serve( array( array( $this->article( 'DUS103623', '2026-12-10T14:26:21.83' ) ), array() ) );

		$sync = $this->sync();
		$run  = (int) Status::get( ProductSync::JOB )['started'];

		$sync->import_page( 0, $run );
		$sync->import_page( 1, $run );
		$sync->finalise( $run );

		$this->assertSame( time() - 20 * MINUTE_IN_SECONDS, ProductSync::changes_state()['full_at'] );
	}

	/**
	 * An article that fails in a changes-only run holds the watermark, so the next run asks again.
	 *
	 * @return void
	 */
	public function test_a_failed_article_holds_the_watermark() {
		$this->record( '2026-12-10T14:26:21.83' );

		$this->serve( array( array( $this->article( 'DUS103623', '2026-12-11T09:00:00' ) ), array() ) );

		$sync = new class( null, $this->settings() ) extends ProductSync {
			/**
			 * Refuse every article, as a WooCommerce exception would.
			 *
			 * @param array $row Article row.
			 * @param int   $run Run identifier.
			 * @return void Never returns; it always throws.
			 * @throws \Exception Always.
			 */
			public function import_article( array $row, $run ) {
				throw new \Exception( 'Invalid or duplicated SKU.' );
			}
		};

		$run = Status::start( ProductSync::JOB );

		$sync->import_page( 0, $run, 1, '2026-12-09T14:26:21' );
		$sync->import_page( 1, $run, 1, '2026-12-09T14:26:21' );

		$this->assertSame( 'success', Status::get( ProductSync::JOB )['state'] );
		$this->assertSame( '2026-12-10T14:26:21.83', ProductSync::changes_state()['since'] );
	}

	/**
	 * A full walk moves the watermark on even past a failure.
	 *
	 * Otherwise one article that can never be imported would pin it for good.
	 *
	 * @return void
	 */
	public function test_a_full_walk_moves_on_past_a_failure() {
		$this->serve( array( array( $this->article( 'DUS103623', '2026-12-11T09:00:00' ) ), array() ) );

		$sync = new class( null, $this->settings() ) extends ProductSync {
			/**
			 * Refuse every article, as a WooCommerce exception would.
			 *
			 * @param array $row Article row.
			 * @param int   $run Run identifier.
			 * @return void Never returns; it always throws.
			 * @throws \Exception Always.
			 */
			public function import_article( array $row, $run ) {
				throw new \Exception( 'Invalid or duplicated SKU.' );
			}
		};

		$run = Status::start( ProductSync::JOB );

		$sync->import_page( 0, $run );
		$sync->import_page( 1, $run );
		$sync->finalise( $run );

		$this->assertSame( '2026-12-11T09:00:00', ProductSync::changes_state()['since'] );
	}

	/**
	 * A timezone suffix on Updatedatum is accepted rather than read as the filter being ignored.
	 *
	 * @return void
	 */
	public function test_a_timezone_suffix_is_accepted() {
		$this->record( '2026-12-10T14:26:21.83' );

		$this->serve( array( array( $this->article( 'DUS103623', '2026-12-11T09:00:00.1234567Z' ) ), array() ) );

		$run  = Status::start( ProductSync::JOB );
		$sync = $this->sync();

		$sync->import_page( 0, $run, 1, '2026-12-09T14:26:21' );
		$sync->import_page( 1, $run, 1, '2026-12-09T14:26:21' );

		$this->assertSame( 'success', Status::get( ProductSync::JOB )['state'] );
		$this->assertSame( '2026-12-11T09:00:00.1234567', ProductSync::changes_state()['since'] );
	}

	/**
	 * A watermark that is not a Kontor datetime is treated as none.
	 *
	 * @return void
	 */
	public function test_a_malformed_watermark_means_a_full_walk() {
		$this->record( 'yesterday' );

		$this->sync()->start();

		$this->assertSame( '', $this->queued_page()->get_args()['since'] );
	}

	/**
	 * A product sync configured the way these tests read it.
	 *
	 * @param array $overrides Settings to change.
	 * @return ProductSync
	 */
	private function sync( array $overrides = array() ) {
		return new ProductSync( null, array_merge( $this->settings(), $overrides ) );
	}

	/**
	 * The settings every test's sync runs under.
	 *
	 * @return array Settings.
	 */
	private function settings() {
		return array(
			'api_base_url'          => 'https://erp.example.test/api/v1/kontor',
			'api_key'               => 'test-key-123',
			'image_base_url'        => '',
			'shoptype'              => 'B2C',
			'product_sync_interval' => HOUR_IN_SECONDS,
		);
	}

	/**
	 * Record a change log as a completed full walk under the test settings would.
	 *
	 * @param string $since   Newest change that walk read.
	 * @param int    $full_at When it finished; defaults to an hour ago.
	 * @return void
	 */
	private function record( $since, $full_at = null ) {
		$reader = new class( null, $this->settings() ) extends ProductSync {
			/**
			 * Expose the settings fingerprint.
			 *
			 * @return string Fingerprint.
			 */
			public function fingerprint() {
				return $this->changes_config();
			}
		};

		update_option(
			ProductSync::CHANGES_OPTION,
			array(
				'since'   => $since,
				'full_at' => null === $full_at ? time() - HOUR_IN_SECONDS : (int) $full_at,
				'config'  => $reader->fingerprint(),
				'pending' => '',
				'run'     => 0,
			),
			false
		);
	}

	/**
	 * An article row carrying a change date.
	 *
	 * @param string $sku     Article number.
	 * @param string $changed Updatedatum.
	 * @return array Article row.
	 */
	private function article( $sku, $changed ) {
		return array(
			'Artnr'        => $sku,
			'Bez1'         => 'Tierkleider',
			'UVP'          => 36.0,
			'Lagerbestand' => 5,
			'Updatedatum'  => $changed,
		);
	}

	/**
	 * A product this plugin imported on an earlier run.
	 *
	 * @param string $sku Article number.
	 * @param int    $run Run that imported it.
	 * @return int Product ID.
	 */
	private function synced_product( $sku, $run ) {
		$product = new WC_Product_Simple();
		$product->set_name( 'Already here' );
		$product->set_sku( $sku );
		$product->set_status( 'publish' );
		$product->update_meta_data( ProductSync::META_SYNCED_AT, $run );
		$product->save();

		return $product->get_id();
	}

	/**
	 * Answer each successive request with the next page, recording what was asked.
	 *
	 * @param array $pages List of article-row lists.
	 * @return void
	 */
	private function serve( array $pages ) {
		$index = 0;

		add_filter(
			'pre_http_request',
			function ( $pre, $args ) use ( $pages, &$index ) {
				$this->bodies[] = json_decode( (string) $args['body'], true );

				$rows = isset( $pages[ $index ] ) ? $pages[ $index ] : end( $pages );
				++$index;

				return array(
					'headers'  => array(),
					'body'     => wp_json_encode(
						array(
							'success' => true,
							'message' => '',
							'meta'    => array(
								'rowCount'   => count( $rows ),
								'totalCount' => 5004,
							),
							'data'    => $rows,
						)
					),
					'response' => array(
						'code'    => 200,
						'message' => '',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			2
		);
	}

	/**
	 * The page action most recently queued.
	 *
	 * @return \ActionScheduler_Action
	 */
	private function queued_page() {
		$action = $this->fetch_queued( Scheduler::ACTION_SYNC_PRODUCTS_PAGE );

		$this->assertNotNull( $action, 'no page was queued' );

		return $action;
	}

	/**
	 * The action most recently queued against a hook, if any.
	 *
	 * @param string $hook Action hook.
	 * @return \ActionScheduler_Action|null The action, or null when none is queued.
	 */
	private function fetch_queued( $hook ) {
		$ids = (array) ActionScheduler::store()->query_actions(
			array(
				'hook'     => $hook,
				'group'    => Scheduler::GROUP,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 10,
				'orderby'  => 'action_id',
				'order'    => 'DESC',
			)
		);

		if ( empty( $ids ) ) {
			return null;
		}

		return ActionScheduler::store()->fetch_action( (int) reset( $ids ) );
	}
}
