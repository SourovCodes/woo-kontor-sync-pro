<?php
/**
 * Background sync scheduling.
 *
 * @package WooKontorSync
 */

namespace WooKontorSync\Sync;

use Exception;
use WP_Error;
use WooKontorSync\Admin\Health;
use WooKontorSync\Admin\Settings;
use WooKontorSync\Api\Client;

defined( 'ABSPATH' ) || exit;

/**
 * Queues sync work onto Action Scheduler and routes it to the sync classes.
 *
 * Nothing here talks to Kontor directly. Action Scheduler ships inside WooCommerce
 * and gives us retries, concurrency limits and an admin UI that raw WP-Cron does
 * not. Long runs are split across chained actions so no single request has to walk
 * the whole catalogue.
 */
class Scheduler {

	/**
	 * Action Scheduler group used for every action this plugin queues.
	 */
	const GROUP = 'woo-kontor-sync';

	/**
	 * Action Scheduler's own default priority, and what every action here uses.
	 */
	const PRIORITY_DEFAULT = 10;

	/**
	 * Priority for image downloads, which yield to everything else.
	 *
	 * Action Scheduler claims by priority, then by insertion order, so without this
	 * the page action queued at the end of a page sits behind the two hundred image
	 * actions queued during it: the catalogue walk advances one page per image
	 * backlog rather than one page per read, and finalise() waits behind the last
	 * page's downloads. Sunk below the default, the walk runs straight through and
	 * the downloads drain after it — which is the order that matters, because the
	 * catalogue is right without them.
	 *
	 * Lower numbers run first. Nothing preempts a claimed batch, so a page action can
	 * still wait out images already in flight.
	 */
	const PRIORITY_IMAGES = 20;

	/**
	 * Entry point for a full product sync.
	 */
	const ACTION_SYNC_PRODUCTS = 'woo_kontor_sync_products';

	/**
	 * Imports one page of products, then chains to the next.
	 */
	const ACTION_SYNC_PRODUCTS_PAGE = 'woo_kontor_sync_products_page';

	/**
	 * Downloads the images for one product.
	 *
	 * Separate from the page action because sideloading is the slowest thing the
	 * import does, and the only part that waits on a host we do not control.
	 */
	const ACTION_SYNC_PRODUCT_IMAGES = 'woo_kontor_sync_product_images';

	/**
	 * Runs after the last product page.
	 */
	const ACTION_SYNC_PRODUCTS_FINALISE = 'woo_kontor_sync_products_finalise';

	/**
	 * Action: move products Kontor does not list to the trash.
	 *
	 * Chained after the finalising pass, and only when the shop has asked for it. Its
	 * own hook rather than a branch inside the finalise action: that one drafts and
	 * this one removes, and an action queued by a version that did the first must
	 * never be answered by code that does the second.
	 *
	 * @var string
	 */
	const ACTION_SYNC_PRODUCTS_TRASH = 'woo_kontor_sync_products_trash';

	/**
	 * Entry point for a stock sync.
	 */
	const ACTION_SYNC_STOCK = 'woo_kontor_sync_stock';

	/**
	 * Applies one chunk of stock levels, then chains to the next.
	 */
	const ACTION_SYNC_STOCK_CHUNK = 'woo_kontor_sync_stock_chunk';

	/**
	 * The stock finalising pass, removed in 0.13.0 and still answered.
	 *
	 * A run queued one of these after its last chunk, and an upgrade can land while
	 * one is sitting in the queue: WordPress deactivates a plugin *silently* before
	 * replacing it, so Deactivator::deactivate() does not run and the pending action
	 * is not swept up. Left unanswered it fires into nothing, and because a run only
	 * ever leaves the running state from inside its own chain, the job would report
	 * itself running — and refuse to start another — until Status::STALE_AFTER.
	 *
	 * Nothing queues it any more. Remove it when no shop can still be upgrading from
	 * before 0.13.0.
	 */
	const ACTION_LEGACY_STOCK_FINALISE = 'woo_kontor_sync_stock_finalise';

	/**
	 * Drafts the articles the stock feed left out, or gives them back.
	 *
	 * A hook of its own rather than the one above. That one belongs to the pass 0.13.0
	 * removed and answers it by closing the run and drafting nothing, which is the
	 * right answer to an action queued by a version that no longer exists here — and
	 * exactly the wrong one for an action this version queues on purpose.
	 */
	const ACTION_SYNC_STOCK_DRAFT = 'woo_kontor_sync_stock_draft';

	/**
	 * Entry point for the order upload sweep.
	 */
	const ACTION_SYNC_ORDERS = 'woo_kontor_sync_orders';

	/**
	 * Uploads a single order, queued when it reaches a pushable status.
	 */
	const ACTION_SYNC_ORDER = 'woo_kontor_sync_order';

	/**
	 * Sends one batch of the sweep's orders, then chains to the next.
	 */
	const ACTION_SYNC_ORDERS_BATCH = 'woo_kontor_sync_orders_batch';

	/**
	 * Entry point for the delivery information import.
	 */
	const ACTION_SYNC_DELIVERY = 'woo_kontor_sync_delivery';

	/**
	 * Applies one chunk of delivery rows, then chains to the next.
	 */
	const ACTION_SYNC_DELIVERY_CHUNK = 'woo_kontor_sync_delivery_chunk';

	/**
	 * Entry point for the invoice document import.
	 */
	const ACTION_SYNC_INVOICES = 'woo_kontor_sync_invoices';

	/**
	 * Downloads one chunk of invoices, then chains to the next.
	 */
	const ACTION_SYNC_INVOICES_CHUNK = 'woo_kontor_sync_invoices_chunk';

	/**
	 * Transient that rate limits the schedule reconciliation on `init`.
	 */
	const SCHEDULE_GUARD = 'wksync_schedule_checked';

	/**
	 * How long the guard holds once a reconciliation has actually finished.
	 */
	const GUARD_SETTLED = HOUR_IN_SECONDS;

	/**
	 * How long the guard holds while a reconciliation is still running.
	 *
	 * The guard is claimed for this long *before* the work and extended to
	 * GUARD_SETTLED only once it is done, so a request that dies in between costs
	 * five minutes rather than an hour. It cannot simply be set afterwards: two
	 * concurrent requests would then both find no guard, both decide the job is
	 * unscheduled and both queue a recurring action, and the shop would sync twice
	 * as often for ever — a worse failure than the one being fixed, and a permanent
	 * one. Five minutes is PHP's usual outer execution limit, so a request killed by
	 * that limit frees the guard at about the moment it dies.
	 */
	const GUARD_ATTEMPT = 5 * MINUTE_IN_SECONDS;

	/**
	 * Transient holding every job's next scheduled run.
	 */
	const NEXT_RUN_CACHE = 'wksync_next_runs';

	/**
	 * How long that answer is trusted for.
	 *
	 * Reporting when a job is next due is not a lookup, it is a scan: the kind of an
	 * action is not in the queue's index, so answering means fetching a hook's queued
	 * actions and asking each one whether it repeats. Five jobs of that, every five seconds, is what the
	 * settings screen's progress poll was costing — around a hundred row reads a tick,
	 * per open tab, to redraw a timestamp that moves once an interval.
	 *
	 * A minute of staleness on "next run" is invisible, and the queue changing under
	 * it is not: sync_schedules() drops this whenever it touches a schedule.
	 */
	const NEXT_RUN_TTL = MINUTE_IN_SECONDS;

	/**
	 * How far down a job's queued actions to look for its recurring one.
	 *
	 * A job hook carries at most one recurring action plus however many Run now has
	 * queued, and an async action is stored with the moment it was saved as its
	 * scheduled date — so on a backed-up queue the manual runs all sort ahead of a
	 * recurring action due later. Twenty is far more than anyone presses, and the
	 * scan happens once an hour rather than per request.
	 */
	const RECURRING_LOOKUP = 20;

	/**
	 * The jobs this plugin runs, keyed by the slug used in the admin UI.
	 *
	 * @return array Job definitions.
	 */
	public static function get_jobs() {
		return array(
			'products' => array(
				'label'       => __( 'Product sync', 'woo-kontor-sync-pro' ),
				'description' => __( 'Imports articles, titles, descriptions and prices from Kontor.', 'woo-kontor-sync-pro' ),
				'direction'   => __( 'From Kontor', 'woo-kontor-sync-pro' ),
				'action'      => self::ACTION_SYNC_PRODUCTS,
				'setting'     => 'product_sync_interval',
				'intervals'   => 'product_sync_intervals',
			),
			'stock'    => array(
				'label'       => __( 'Stock sync', 'woo-kontor-sync-pro' ),
				'description' => __( 'Updates stock levels for every article Kontor reports. An article the stock feed does not carry keeps the level it already had, unless the settings ask for those articles to be drafted.', 'woo-kontor-sync-pro' ),
				'direction'   => __( 'From Kontor', 'woo-kontor-sync-pro' ),
				'action'      => self::ACTION_SYNC_STOCK,
				'setting'     => 'stock_sync_interval',
				'intervals'   => 'stock_sync_intervals',
			),
			'orders'   => array(
				'label'       => __( 'Order sync', 'woo-kontor-sync-pro' ),
				'description' => __( 'Sends paid orders to Kontor. Orders are normally sent as they are paid; this sweep catches any that were missed.', 'woo-kontor-sync-pro' ),
				'direction'   => __( 'To Kontor', 'woo-kontor-sync-pro' ),
				'action'      => self::ACTION_SYNC_ORDERS,
				'setting'     => 'order_sync_interval',
				'intervals'   => 'order_sync_intervals',
				'needs_shop'  => true,
			),
			'delivery' => array(
				'label'       => __( 'Delivery sync', 'woo-kontor-sync-pro' ),
				'description' => __( 'Brings order status and tracking details back from Kontor. Completing an order emails the customer.', 'woo-kontor-sync-pro' ),
				'direction'   => __( 'From Kontor', 'woo-kontor-sync-pro' ),
				'action'      => self::ACTION_SYNC_DELIVERY,
				'setting'     => 'delivery_sync_interval',
				'intervals'   => 'delivery_sync_intervals',
				'needs_shop'  => true,
			),
			'invoices' => array(
				'label'       => __( 'Invoice sync', 'woo-kontor-sync-pro' ),
				'description' => __( 'Downloads invoice PDFs from Kontor and files them against their orders.', 'woo-kontor-sync-pro' ),
				'direction'   => __( 'From Kontor', 'woo-kontor-sync-pro' ),
				'action'      => self::ACTION_SYNC_INVOICES,
				'setting'     => 'invoice_sync_interval',
				'intervals'   => 'invoice_sync_intervals',
				'needs_shop'  => true,
			),
		);
	}

	/**
	 * The job a queued action belongs to.
	 *
	 * Only the actions that make up a run are listed. ACTION_SYNC_PRODUCT_IMAGES is
	 * left out on purpose: image downloads outlive the run that queued them and the
	 * catalogue is already correct without them, so a failed image must not turn a
	 * finished product sync into a failed one. ACTION_SYNC_ORDER is left out for the
	 * same kind of reason — it is a single order queued at checkout, not part of the
	 * sweep the "orders" status describes.
	 *
	 * @param string $hook Action hook.
	 * @return string Job key, or an empty string when the action is not part of a run.
	 */
	public static function job_for_action( $hook ) {
		$jobs = array(
			self::ACTION_SYNC_PRODUCTS          => 'products',
			self::ACTION_SYNC_PRODUCTS_PAGE     => 'products',
			self::ACTION_SYNC_PRODUCTS_FINALISE => 'products',
			self::ACTION_SYNC_PRODUCTS_TRASH    => 'products',
			self::ACTION_SYNC_STOCK             => 'stock',
			self::ACTION_SYNC_STOCK_CHUNK       => 'stock',
			self::ACTION_LEGACY_STOCK_FINALISE  => 'stock',
			self::ACTION_SYNC_STOCK_DRAFT       => 'stock',
			self::ACTION_SYNC_ORDERS            => 'orders',
			self::ACTION_SYNC_ORDERS_BATCH      => 'orders',
			self::ACTION_SYNC_DELIVERY          => 'delivery',
			self::ACTION_SYNC_DELIVERY_CHUNK    => 'delivery',
			self::ACTION_SYNC_INVOICES          => 'invoices',
			self::ACTION_SYNC_INVOICES_CHUNK    => 'invoices',
		);

		return isset( $jobs[ $hook ] ) ? $jobs[ $hook ] : '';
	}

	/**
	 * Register the Action Scheduler hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( self::ACTION_SYNC_PRODUCTS, array( $this, 'handle_products' ), 10, 1 );
		add_action( self::ACTION_SYNC_PRODUCTS_PAGE, array( $this, 'handle_products_page' ), 10, 4 );
		add_action( self::ACTION_SYNC_PRODUCT_IMAGES, array( $this, 'handle_product_images' ), 10, 3 );
		add_action( self::ACTION_SYNC_PRODUCTS_FINALISE, array( $this, 'handle_products_finalise' ), 10, 1 );
		add_action( self::ACTION_SYNC_PRODUCTS_TRASH, array( $this, 'handle_products_trash' ), 10, 1 );

		add_action( self::ACTION_SYNC_STOCK, array( $this, 'handle_stock' ) );
		add_action( self::ACTION_SYNC_STOCK_CHUNK, array( $this, 'handle_stock_chunk' ), 10, 2 );
		add_action( self::ACTION_LEGACY_STOCK_FINALISE, array( $this, 'handle_legacy_stock_finalise' ), 10, 1 );
		add_action( self::ACTION_SYNC_STOCK_DRAFT, array( $this, 'handle_stock_draft' ), 10, 1 );

		add_action( self::ACTION_SYNC_ORDERS, array( $this, 'handle_orders' ) );
		add_action( self::ACTION_SYNC_ORDERS_BATCH, array( $this, 'handle_orders_batch' ), 10, 2 );
		add_action( self::ACTION_SYNC_ORDER, array( $this, 'handle_order' ), 10, 1 );

		add_action( self::ACTION_SYNC_DELIVERY, array( $this, 'handle_delivery' ) );
		add_action( self::ACTION_SYNC_DELIVERY_CHUNK, array( $this, 'handle_delivery_chunk' ), 10, 2 );

		add_action( self::ACTION_SYNC_INVOICES, array( $this, 'handle_invoices' ) );
		add_action( self::ACTION_SYNC_INVOICES_CHUNK, array( $this, 'handle_invoices_chunk' ), 10, 2 );

		/*
		 * An order reaching a pushable status queues an upload. These fire inside a
		 * request the customer is waiting on, so the handler only ever enqueues.
		 */
		foreach ( OrderSync::pushable_statuses() as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( $this, 'handle_order_status' ), 10, 1 );
		}

		/*
		 * A run reports its own outcome from inside its chained actions. When one of
		 * those dies the chain dies with it and there is nothing left to record the
		 * failure, so Action Scheduler's own verdict has to close the status instead.
		 */
		add_action( 'action_scheduler_failed_execution', array( $this, 'handle_failed_execution' ), 10, 2 );
		add_action( 'action_scheduler_failed_action', array( $this, 'handle_timed_out_action' ), 10, 1 );
		add_action( 'action_scheduler_unexpected_shutdown', array( $this, 'handle_unexpected_shutdown' ), 10, 2 );

		add_action( 'init', array( $this, 'ensure_recurring_actions' ) );

		// Changing an interval on the settings screen has to move the queued action.
		add_action( 'update_option_' . Settings::OPTION_KEY, array( $this, 'reschedule' ) );

		// A saved key says nothing about whether the previous one worked.
		add_action( 'update_option_' . Settings::OPTION_KEY, array( Preflight::class, 'forget_connection' ) );

		// Narrowing the manufacturer filter is a legitimate way to shrink the catalogue,
		// so the measurement the drafting brake compares against stops applying.
		add_action( 'update_option_' . Settings::OPTION_KEY, array( ProductSync::class, 'forget_catalogue_size' ), 10, 2 );

		// The schedules are re-queued on a save, so whatever the notice cached about
		// them a moment ago describes a queue that no longer exists.
		add_action( 'update_option_' . Settings::OPTION_KEY, array( Health::class, 'forget_schedules' ) );
	}

	/**
	 * Bring the queue in line with the configured intervals, occasionally.
	 *
	 * This is hooked to `init`, so it runs on every request. Querying Action
	 * Scheduler for each job every time would add queries to every page load for a
	 * check that almost never has anything to do, so the real work is rate limited
	 * to once an hour. Saving the settings clears the guard, so a change still takes
	 * effect immediately.
	 *
	 * **The guard is claimed briefly first and extended only on success.** Setting it
	 * to the full hour up front means a request that dies in the middle — a fatal, an
	 * execution limit, or the file swap of a plugin update — leaves the guard standing
	 * with nothing scheduled, and every later request returns here early for the rest
	 * of the hour while the settings screen shows each interval as configured. That
	 * happened on a live shop: the guard was claimed at 04:50:27 with the 0.27.1 files
	 * landing at 04:51, and the site sat with no recurring action of any kind. Run now
	 * cannot rescue it either, because trigger() queues a one-off and never touches a
	 * schedule.
	 *
	 * @return void
	 */
	public function ensure_recurring_actions() {
		if ( ! self::is_available() || get_transient( self::SCHEDULE_GUARD ) ) {
			return;
		}

		set_transient( self::SCHEDULE_GUARD, 1, self::GUARD_ATTEMPT );

		$this->sync_schedules();

		set_transient( self::SCHEDULE_GUARD, 1, self::GUARD_SETTLED );
	}

	/**
	 * Queue, or cancel, each job's recurring action to match its setting.
	 *
	 * A shop that does not exchange orders with Kontor reads as Never for the three
	 * order-side jobs, whatever their intervals say. Their stored intervals are left
	 * alone rather than cleared, so switching orders back on restores each schedule
	 * instead of asking for it again.
	 *
	 * What decides whether a job needs its recurring action queued is
	 * `has_recurring()`, never `as_next_scheduled_action()`. A pending Run now is an
	 * action for the same hook and reads as truthy there, so on any shop whose queue
	 * runs behind, a manual run would stand in for the schedule and the interval
	 * would silently stop.
	 *
	 * @return void
	 */
	public function sync_schedules() {
		$settings = Settings::get_settings();
		$orders   = Settings::orders_enabled( $settings );

		foreach ( self::get_jobs() as $job ) {
			$interval  = absint( $settings[ $job['setting'] ] );
			$scheduled = self::has_recurring( $job['action'] );

			if ( ! empty( $job['needs_shop'] ) && ! $orders ) {
				$interval = Settings::INTERVAL_NEVER;
			}

			// "Never" means no recurring action at all; the job stays manual — and
			// "manual" is the point, so only the schedule is cancelled. A Run now waiting
			// in the queue is somebody's decision and not this reconciliation's to undo.
			if ( Settings::INTERVAL_NEVER === $interval ) {
				if ( $scheduled ) {
					self::cancel_recurring( $job['action'] );
				}

				continue;
			}

			if ( $scheduled ) {
				continue;
			}

			as_schedule_recurring_action( time() + $interval, $interval, $job['action'], array(), self::GROUP );
		}

		// The queue has just been brought in line with the settings, so whatever was
		// cached about when each job is next due describes the queue from before that.
		self::forget_next_runs();
	}

	/**
	 * Re-queue the recurring actions after the intervals change.
	 *
	 * Only the *recurring* action on each top-level job hook is cancelled. A sync
	 * already walking the catalogue keeps its chained page actions and runs to
	 * completion, and — as of 0.29.0 — so does a Run now still waiting in the queue.
	 * This used to reach for `as_unschedule_all_actions()`, which takes everything on
	 * the hook: saving the settings threw away a manual run somebody had started
	 * moments before, silently, and on a shop whose queue runs behind that window is
	 * not milliseconds. Nothing said so, because a cancelled async action leaves
	 * nothing behind to notice.
	 *
	 * @return void
	 */
	public function reschedule() {
		if ( ! self::is_available() ) {
			return;
		}

		foreach ( self::get_jobs() as $job ) {
			self::cancel_recurring( $job['action'] );
		}

		delete_transient( self::SCHEDULE_GUARD );

		$this->sync_schedules();
	}

	/**
	 * Queue a job to run as soon as the queue is next processed.
	 *
	 * Refuses rather than queue an action that could only fail on arrival, so the
	 * admin screen can say why nothing happened. Only the local checks run here —
	 * whether Kontor actually accepts the credentials is settled by the job itself,
	 * which records the answer in its status rather than holding up this request.
	 *
	 * @param string $job Job key from get_jobs().
	 * @return true|WP_Error True when the job was queued.
	 */
	public static function trigger( $job ) {
		$jobs = self::get_jobs();

		if ( ! isset( $jobs[ $job ] ) || ! self::is_available() ) {
			return new WP_Error(
				'wksync_unavailable',
				__( 'The job could not be queued. Check that WooCommerce is active.', 'woo-kontor-sync-pro' )
			);
		}

		if ( Status::is_running( $job ) ) {
			return new WP_Error(
				'wksync_already_running',
				__( 'That job is already running.', 'woo-kontor-sync-pro' )
			);
		}

		$settings    = Settings::get_settings();
		$credentials = Preflight::credentials( $settings );

		if ( is_wp_error( $credentials ) ) {
			return $credentials;
		}

		if ( ! empty( $jobs[ $job ]['needs_shop'] ) ) {
			$enabled = Preflight::orders_enabled( $settings );

			if ( is_wp_error( $enabled ) ) {
				return $enabled;
			}

			$shop = Preflight::shop( $settings );

			if ( is_wp_error( $shop ) ) {
				return $shop;
			}
		}

		/*
		 * A product run somebody asked for reads the whole catalogue. Run now is what a
		 * shop manager reaches for when the shop looks wrong, and a changes-only run
		 * cannot draft, cannot pick up a settings change and cannot see a change that
		 * did not move Updatedatum. The recurring action carries no argument, so only
		 * scheduled runs read changes alone.
		 */
		$args = 'products' === $job ? array( 'full' => true ) : array();

		as_enqueue_async_action( $jobs[ $job ]['action'], $args, self::GROUP );

		return true;
	}

	/**
	 * The recurring action queued for one job hook, if there is one.
	 *
	 * `as_next_scheduled_action()` cannot answer this. It reports on whichever action
	 * comes first whatever kind it is, and it collapses two very different answers
	 * into one: a timestamp for something scheduled, but a bare `true` both for an
	 * action already executing *and* for a pending async one, which is what Run now
	 * queues. So a manual run waiting in a backed-up queue reads exactly like a
	 * schedule, and sync_schedules() leaves the job alone in the belief that its
	 * recurring action is already there. Measured on a live shop: a Run now sat
	 * behind 2723 actions for the best part of an hour, and the fifteen-minute stock
	 * schedule it had displaced was never put back.
	 *
	 * Only the schedule attached to the action can tell them apart, so the actions
	 * are fetched and asked. In-progress ones count: Action Scheduler queues the next
	 * occurrence *after* the current one finishes, so for the length of a run a
	 * recurring job has no pending action at all, and treating that as unscheduled
	 * would queue a second recurring action alongside the first.
	 *
	 * @param string $hook Action hook.
	 * @return \ActionScheduler_Action|null The recurring action, or null when none is queued.
	 */
	private static function recurring_action( $hook ) {
		$found = self::find_recurring( $hook );

		return null === $found ? null : $found['action'];
	}

	/**
	 * The recurring action queued for one job hook, with its id, if there is one.
	 *
	 * Both are returned together because an `ActionScheduler_Action` does not carry its
	 * own id and cancelling needs one, and asking twice would mean fetching the same
	 * row twice on a path that already costs a scan.
	 *
	 * The statuses matter and differ by caller. Reading whether a job is scheduled has
	 * to count an action that is executing, or a job would read as unscheduled for the
	 * whole length of its own run. Cancelling one must not — see cancel_recurring().
	 *
	 * @param string   $hook     Action hook.
	 * @param string[] $statuses Statuses to consider; pending and running when empty.
	 * @return array|null Array with "id" and "action", or null when none is queued.
	 */
	private static function find_recurring( $hook, array $statuses = array() ) {
		if ( ! class_exists( '\ActionScheduler' ) || ! class_exists( '\ActionScheduler_Store' ) ) {
			return null;
		}

		if ( empty( $statuses ) ) {
			$statuses = array(
				\ActionScheduler_Store::STATUS_PENDING,
				\ActionScheduler_Store::STATUS_RUNNING,
			);
		}

		$store = \ActionScheduler::store();

		$ids = $store->query_actions(
			array(
				'hook'     => $hook,
				'group'    => self::GROUP,
				'status'   => $statuses,
				'orderby'  => 'date',
				'order'    => 'ASC',
				'per_page' => self::RECURRING_LOOKUP,
			)
		);

		foreach ( (array) $ids as $id ) {
			$action = $store->fetch_action( $id );

			if ( ! $action instanceof \ActionScheduler_Action ) {
				continue;
			}

			$schedule = $action->get_schedule();

			if ( $schedule && $schedule->is_recurring() ) {
				return array(
					'id'     => (int) $id,
					'action' => $action,
				);
			}
		}

		return null;
	}

	/**
	 * Cancel a job's recurring action, leaving everything else on the hook alone.
	 *
	 * **Pending only, and never one that is executing.** Action Scheduler queues a
	 * recurring action's next occurrence at the *end* of the current run, so for the
	 * whole length of a run the only recurring action on the hook is the running one.
	 * Cancelling that leaves the job with two: `sync_schedules()` sees nothing queued
	 * and adds one, and the action still executing then adds another of its own, since
	 * `schedule_next_instance()` only declines to repeat an action whose status is
	 * FAILED — a cancelled one repeats like any other. The shop would then sync twice
	 * as often, for ever, which is the failure `has_recurring()` counts in-progress
	 * actions to avoid in the first place.
	 *
	 * `as_unschedule_all_actions()` never had this problem, because it resolves to
	 * `as_unschedule_action()`, which queries pending actions alone. Its problem was
	 * the opposite one — it took the manual runs with it.
	 *
	 * The cost is that changing an interval while that job is running leaves the old
	 * interval in place: the running action repeats itself on its own schedule and
	 * `sync_schedules()` correctly leaves it alone. That is exactly what happened
	 * before this method existed, and the next run after that one is queued at the new
	 * interval by the reconciliation.
	 *
	 * @param string $hook Action hook.
	 * @return bool True when a recurring action was cancelled.
	 */
	public static function cancel_recurring( $hook ) {
		$found = self::find_recurring( $hook, array( \ActionScheduler_Store::STATUS_PENDING ) );

		if ( null === $found ) {
			return false;
		}

		\ActionScheduler::store()->cancel_action( $found['id'] );

		return true;
	}

	/**
	 * Whether a job's recurring action is queued.
	 *
	 * @param string $hook Action hook.
	 * @return bool True when the schedule is in the queue.
	 */
	public static function has_recurring( $hook ) {
		return null !== self::recurring_action( $hook );
	}

	/**
	 * When the given job is next due.
	 *
	 * Reports on the schedule alone. A job with no interval whose Run now is still
	 * waiting is not scheduled, and saying "next run" of a manual one would be a
	 * date that never repeats; the REST API documents this field as null when no
	 * schedule is set, and `queued_count()` is what answers whether anything is
	 * waiting.
	 *
	 * @param string $job Job key from get_jobs().
	 * @return int Unix timestamp, or 0 when no schedule is queued.
	 */
	public static function next_run( $job ) {
		$jobs = self::get_jobs();

		if ( ! isset( $jobs[ $job ] ) || ! self::is_available() ) {
			return 0;
		}

		$action = self::recurring_action( $jobs[ $job ]['action'] );

		if ( null === $action ) {
			return 0;
		}

		$date = $action->get_schedule()->get_date();

		return $date ? (int) $date->format( 'U' ) : 0;
	}

	/**
	 * When every job is next due, cheaply.
	 *
	 * The same answer as calling next_run() per job, at one option read instead of
	 * five queue scans — for the callers that redraw the whole table and would
	 * otherwise pay for all five. next_run() itself stays exact, because a caller
	 * asking about one job is not in a loop and the REST API publishes that figure.
	 *
	 * @return array Job key to Unix timestamp, 0 where no schedule is queued.
	 */
	public static function next_runs() {
		$cached = get_transient( self::NEXT_RUN_CACHE );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$runs = array();

		foreach ( array_keys( self::get_jobs() ) as $key ) {
			$runs[ $key ] = self::next_run( $key );
		}

		set_transient( self::NEXT_RUN_CACHE, $runs, self::NEXT_RUN_TTL );

		return $runs;
	}

	/**
	 * Forget the cached schedule times.
	 *
	 * @return void
	 */
	public static function forget_next_runs() {
		delete_transient( self::NEXT_RUN_CACHE );
	}

	/**
	 * Start a product sync.
	 *
	 * @param bool $full Whether to read the whole catalogue; set by Run now, absent on a schedule.
	 * @return void
	 */
	public function handle_products( $full = false ) {
		( new ProductSync() )->start( (bool) $full );
	}

	/**
	 * Import one page of products.
	 *
	 * The attempt number is carried so a page whose request failed transiently can be
	 * queued again rather than taking the whole run with it. An action queued by a
	 * version that did not carry it arrives without the argument and defaults to the
	 * first attempt, which is what it was.
	 *
	 * @param int    $skip    Number of records already imported.
	 * @param int    $run     Run identifier, used to spot products Kontor no longer lists.
	 * @param int    $attempt Which attempt at this page this is, counting from one.
	 * @param string $since   Kontor datetime for a changes-only run; empty for a full walk.
	 * @return void
	 */
	public function handle_products_page( $skip = 0, $run = 0, $attempt = 1, $since = '' ) {
		( new ProductSync() )->import_page( absint( $skip ), absint( $run ), absint( $attempt ), is_string( $since ) ? $since : '' );
	}

	/**
	 * Download the images for one product.
	 *
	 * @param int   $product_id Product the images belong to.
	 * @param array $files      Image filenames, relative to the configured base URL.
	 * @param int   $run        Run identifier.
	 * @return void
	 */
	public function handle_product_images( $product_id = 0, $files = array(), $run = 0 ) {
		( new ProductSync() )->import_images( absint( $product_id ), (array) $files, absint( $run ) );
	}

	/**
	 * Finish a product sync.
	 *
	 * @param int $run Run identifier.
	 * @return void
	 */
	public function handle_products_finalise( $run = 0 ) {
		( new ProductSync() )->finalise( absint( $run ) );
	}

	/**
	 * Move products Kontor does not list to the trash.
	 *
	 * @param int $run Run identifier.
	 * @return void
	 */
	public function handle_products_trash( $run = 0 ) {
		( new ProductSync() )->trash_unmanaged( absint( $run ) );
	}

	/**
	 * Start a stock sync.
	 *
	 * @return void
	 */
	public function handle_stock() {
		( new StockSync() )->start();
	}

	/**
	 * Apply one chunk of stock levels.
	 *
	 * @param int $offset Number of rows already applied.
	 * @param int $run    Run identifier.
	 * @return void
	 */
	public function handle_stock_chunk( $offset = 0, $run = 0 ) {
		( new StockSync() )->apply_chunk( absint( $offset ), absint( $run ) );
	}

	/**
	 * Close a run whose finalising action outlived the pass itself.
	 *
	 * @param int $run Run identifier.
	 * @return void
	 */
	public function handle_legacy_stock_finalise( $run = 0 ) {
		( new StockSync() )->close_legacy_run( absint( $run ) );
	}

	/**
	 * Draft the articles the stock feed left out, or give them back.
	 *
	 * @param int $run Run identifier.
	 * @return void
	 */
	public function handle_stock_draft( $run = 0 ) {
		( new StockSync() )->finalise( absint( $run ) );
	}

	/**
	 * Sweep for orders that have not reached Kontor.
	 *
	 * @return void
	 */
	public function handle_orders() {
		( new OrderSync() )->start();
	}

	/**
	 * Send one batch of the sweep's orders.
	 *
	 * @param int $offset Number of orders already sent.
	 * @param int $run    Run identifier.
	 * @return void
	 */
	public function handle_orders_batch( $offset = 0, $run = 0 ) {
		( new OrderSync() )->send_batch( absint( $offset ), absint( $run ) );
	}

	/**
	 * Upload a single order.
	 *
	 * @param int $order_id Order to send.
	 * @return void
	 */
	public function handle_order( $order_id = 0 ) {
		( new OrderSync() )->push_one( absint( $order_id ) );
	}

	/**
	 * Queue an order for upload after it reaches a pushable status.
	 *
	 * @param int $order_id Order that changed status.
	 * @return void
	 */
	public function handle_order_status( $order_id = 0 ) {
		( new OrderSync() )->enqueue( absint( $order_id ) );
	}

	/**
	 * Start a delivery information import.
	 *
	 * @return void
	 */
	public function handle_delivery() {
		( new DeliverySync() )->start();
	}

	/**
	 * Apply one chunk of delivery rows.
	 *
	 * @param int $offset Number of rows already applied.
	 * @param int $run    Run identifier.
	 * @return void
	 */
	public function handle_delivery_chunk( $offset = 0, $run = 0 ) {
		( new DeliverySync() )->apply_chunk( absint( $offset ), absint( $run ) );
	}

	/**
	 * Start an invoice document import.
	 *
	 * @return void
	 */
	public function handle_invoices() {
		( new InvoiceSync() )->start();
	}

	/**
	 * Download one chunk of invoices.
	 *
	 * @param int $offset Number of rows already processed.
	 * @param int $run    Run identifier.
	 * @return void
	 */
	public function handle_invoices_chunk( $offset = 0, $run = 0 ) {
		( new InvoiceSync() )->apply_chunk( absint( $offset ), absint( $run ) );
	}

	/**
	 * Close out a run whose action threw.
	 *
	 * @param int       $action_id Action that failed.
	 * @param Exception $exception What it threw.
	 * @return void
	 */
	public function handle_failed_execution( $action_id = 0, $exception = null ) {
		$reason = $exception instanceof Exception ? $exception->getMessage() : __( 'an unknown error', 'woo-kontor-sync-pro' );

		$this->abandon_run(
			$action_id,
			/* translators: %s: error message. */
			sprintf( __( 'The run stopped because a background task failed: %s', 'woo-kontor-sync-pro' ), $reason )
		);
	}

	/**
	 * Close out a run whose action ran past Action Scheduler's timeout.
	 *
	 * @param int $action_id Action that was given up on.
	 * @return void
	 */
	public function handle_timed_out_action( $action_id = 0 ) {
		$this->abandon_run(
			$action_id,
			__( 'The run stopped because a background task took too long and was abandoned.', 'woo-kontor-sync-pro' )
		);
	}

	/**
	 * Close out a run whose action ended the request outright.
	 *
	 * @param int   $action_id Action that was running.
	 * @param array $error     The PHP error that ended the request.
	 * @return void
	 */
	public function handle_unexpected_shutdown( $action_id = 0, $error = array() ) {
		$reason = isset( $error['message'] ) ? (string) $error['message'] : __( 'a fatal error', 'woo-kontor-sync-pro' );

		$this->abandon_run(
			$action_id,
			/* translators: %s: error message. */
			sprintf( __( 'The run stopped because a background task ended unexpectedly: %s', 'woo-kontor-sync-pro' ), $reason )
		);
	}

	/**
	 * Record that a run died with the action that was carrying it.
	 *
	 * @param int    $action_id Action that failed.
	 * @param string $message   Reason to record against the run.
	 * @return void
	 */
	protected function abandon_run( $action_id, $message ) {
		$action = self::fetch_action( absint( $action_id ) );

		if ( null === $action ) {
			return;
		}

		$job = self::job_for_action( $action->get_hook() );

		if ( '' === $job ) {
			return;
		}

		$args = (array) $action->get_args();

		/*
		 * A superseded action failing says nothing about the run that replaced it, and
		 * failing that one on its behalf would report a healthy sync as broken.
		 */
		if ( isset( $args['run'] ) && ! Status::is_current_run( $job, (int) $args['run'] ) ) {
			return;
		}

		// The job may already have recorded its own, better, reason for stopping.
		if ( 'running' !== Status::get( $job )['state'] ) {
			return;
		}

		Status::fail( $job, $message );

		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->error(
				sprintf( '%s run abandoned: %s', $job, $message ),
				array( 'source' => Client::LOG_SOURCE )
			);
		}
	}

	/**
	 * Read a queued action back from Action Scheduler.
	 *
	 * @param int $action_id Action to read.
	 * @return \ActionScheduler_Action|null The action, or null when it cannot be read.
	 */
	protected static function fetch_action( $action_id ) {
		if ( ! $action_id || ! class_exists( '\ActionScheduler' ) ) {
			return null;
		}

		try {
			$action = \ActionScheduler::store()->fetch_action( $action_id );
		} catch ( Exception $exception ) {
			return null;
		}

		// A missing action comes back as a null action rather than as an error.
		if ( ! $action instanceof \ActionScheduler_Action || ! $action->get_hook() ) {
			return null;
		}

		return $action;
	}

	/**
	 * Queue a follow-up action for the current run.
	 *
	 * @param string $hook     Action hook to queue.
	 * @param array  $args     Arguments to pass along.
	 * @param int    $priority Claim priority, lower first. Defaults to Action Scheduler's own.
	 * @return void
	 */
	public static function chain( $hook, array $args, $priority = self::PRIORITY_DEFAULT ) {
		if ( ! self::is_available() ) {
			return;
		}

		as_enqueue_async_action( $hook, $args, self::GROUP, false, (int) $priority );
	}

	/**
	 * Queue a follow-up action for the current run, after a wait.
	 *
	 * The chain is otherwise built out of async actions, which are claimed on the very
	 * next queue pass. That is right for every step that has work waiting for it and
	 * wrong for the one case this exists for: a step retrying something that just
	 * failed, where coming straight back is how three attempts are spent inside a
	 * minute on a host that needs longer than that.
	 *
	 * @param string $hook     Action hook to queue.
	 * @param array  $args     Arguments to pass along.
	 * @param int    $delay    Seconds to wait before the action may be claimed.
	 * @param int    $priority Claim priority, lower first. Defaults to Action Scheduler's own.
	 * @return void
	 */
	public static function chain_later( $hook, array $args, $delay, $priority = self::PRIORITY_DEFAULT ) {
		if ( ! self::is_available() ) {
			return;
		}

		$delay = max( 0, (int) $delay );

		if ( 0 === $delay ) {
			self::chain( $hook, $args, $priority );

			return;
		}

		as_schedule_single_action( time() + $delay, $hook, $args, self::GROUP, false, (int) $priority );
	}

	/**
	 * Cancel everything this plugin has queued.
	 *
	 * The guard means "the queue matches the settings", which stops being true the
	 * moment the queue is emptied. Leaving it set would keep ensure_recurring_actions()
	 * returning early for the rest of the hour, so a plugin deactivated and
	 * immediately reactivated would sit with no recurring actions at all — a stock
	 * sync set to fifteen minutes silently not running for the best part of an hour.
	 *
	 * @return void
	 */
	public static function unschedule_all() {
		delete_transient( self::SCHEDULE_GUARD );
		self::forget_next_runs();

		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}

		as_unschedule_all_actions( '', array(), self::GROUP );
	}

	/**
	 * How many actions of one kind are still waiting to run.
	 *
	 * Used for the image queue, which is the one piece of a product sync with no total
	 * to measure against: the downloads outlive the run that queued them, so the
	 * honest thing to show is how many are left rather than a percentage of something.
	 *
	 * Asked as a count rather than by fetching the IDs and counting them — a first run
	 * queues one action per article, and reading four thousand rows to display a
	 * number would be worse than not showing it.
	 *
	 * @param string $hook Action hook.
	 * @return int Actions still pending.
	 */
	public static function pending_count( $hook ) {
		if ( ! class_exists( 'ActionScheduler' ) || ! class_exists( 'ActionScheduler_Store' ) ) {
			return 0;
		}

		return (int) \ActionScheduler::store()->query_actions(
			array(
				'hook'   => $hook,
				'group'  => self::GROUP,
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			),
			'count'
		);
	}

	/**
	 * How many runs of one job are due now or already under way.
	 *
	 * Written for the REST API, which has to answer "has my trigger been dealt with?"
	 * about a job whose run identifier does not exist until the action is already
	 * executing. Two things make that harder than counting rows, and both of them turn
	 * an obvious query into a useless answer.
	 *
	 * **In-progress actions have to count.** pending_count() sees only actions still
	 * waiting, so it reads zero for the whole time the action is executing — which is
	 * exactly where a job's preflight round trip to Kontor happens, seconds on a slow
	 * link — and a caller would take that zero for "answered, nothing changed" and stop
	 * watching a run that was about to start. Action Scheduler marks an action
	 * in-progress before it calls the hook, so pending and in-progress together cover
	 * the whole way from the enqueue to the run being stamped, with no gap. Both in one
	 * query, because the status filter has accepted a list since Action Scheduler 3.3.0.
	 *
	 * **Actions scheduled for later must not count.** Every job with an interval has a
	 * recurring action sitting in the queue permanently, days out; counting it would
	 * make the answer "yes" on every scheduled shop forever, which tells a caller
	 * nothing at all. So only actions due by now are counted — which still includes an
	 * overdue recurring one, correctly, because that is about to run and will stamp a
	 * run of its own. An async action is stored with the moment it was saved as its
	 * scheduled date, so it is always due.
	 *
	 * pending_count() keeps its own caller: the image queue is a count of what is left
	 * to download, and the file currently downloading is not left to do.
	 *
	 * @param string $hook Action hook.
	 * @return int Actions due or in progress.
	 */
	public static function queued_count( $hook ) {
		if ( ! class_exists( 'ActionScheduler' ) || ! class_exists( 'ActionScheduler_Store' ) ) {
			return 0;
		}

		return (int) \ActionScheduler::store()->query_actions(
			array(
				'hook'         => $hook,
				'group'        => self::GROUP,
				'status'       => array(
					\ActionScheduler_Store::STATUS_PENDING,
					\ActionScheduler_Store::STATUS_RUNNING,
				),
				'date'         => new \DateTime( 'now', new \DateTimeZone( 'UTC' ) ),
				'date_compare' => '<=',
			),
			'count'
		);
	}

	/**
	 * Drop the rate limit so the next `init` reconciles the schedules.
	 *
	 * For callers that run before Action Scheduler is ready. `is_available()` only
	 * says its functions are defined; its table names are registered on `$wpdb` when
	 * its store initialises on `init`, so reconciling from `plugins_loaded` builds SQL
	 * against an empty table name and fails. Clearing the guard hands the work to
	 * ensure_recurring_actions(), which is already hooked to `init` and will therefore
	 * run later in this very request.
	 *
	 * @return void
	 */
	public static function forget_guard() {
		delete_transient( self::SCHEDULE_GUARD );
	}

	/**
	 * Put the recurring actions back, now rather than on the next `init`.
	 *
	 * Called from activation. Dropping the guard alone would be enough eventually,
	 * but the queue would then stay empty until some later request happened to run
	 * `init`, and the settings screen would meanwhile report every job as not
	 * scheduled. Action Scheduler may legitimately be absent here — activation can
	 * run before WooCommerce has loaded — in which case the cleared guard is what
	 * makes the next `init` finish the job.
	 *
	 * @return void
	 */
	public static function restore_schedules() {
		delete_transient( self::SCHEDULE_GUARD );

		if ( ! self::is_available() ) {
			return;
		}

		( new self() )->sync_schedules();
	}

	/**
	 * Determine whether Action Scheduler is loaded.
	 *
	 * It ships inside WooCommerce, but guard anyway so the plugin degrades to a
	 * no-op instead of fatally erroring if that ever changes.
	 *
	 * @return bool True when the Action Scheduler API is available.
	 */
	public static function is_available() {
		return function_exists( 'as_enqueue_async_action' )
			&& function_exists( 'as_next_scheduled_action' )
			&& function_exists( 'as_schedule_recurring_action' )
			&& function_exists( 'as_schedule_single_action' )
			&& function_exists( 'as_unschedule_all_actions' );
	}
}
