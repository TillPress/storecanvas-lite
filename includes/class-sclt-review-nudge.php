<?php
/**
 * WordPress.org review notice for StoreCanvas Lite.
 *
 * @package StoreCanvasLite
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Asks for a wordpress.org review once the store has really used Lite.
 *
 * Shown to administrators once the store has really used Lite: 7 days after
 * install with at least one real (non-demo) order that used StoreCanvas Lite
 * options or a customer design, or 14 days after install when a real
 * published product has Lite options or the design canvas switched on. Every
 * merchant sees the same choices (review, get help, later, dismiss): there is
 * no rating question and no routing of unhappy users away from the review
 * page, which wordpress.org forbids. "Later" can be used once and hides the
 * notice for 30 days; after that only "Dismiss" remains, and dismissal is
 * permanent. No outbound HTTP.
 */
class SCLT_Review_Nudge {

	const MIN_ORDERS   = 1;
	const MIN_DAYS     = 7;
	const SETUP_DAYS   = 14;
	const SNOOZE_DAYS  = 30;

	const OPTION_INSTALLED_AT = 'sclt_installed_at';
	const OPTION_DISMISSED    = 'sclt_review_nudge_dismissed';
	const OPTION_SNOOZED      = 'sclt_review_nudge_snoozed_until';
	const OPTION_COUNT        = 'sclt_review_nudge_orders';
	const ORDER_FLAG          = '_sclt_review_counted';
	const SETUP_TRANSIENT     = 'sclt_review_nudge_setup';

	const REVIEW_URL = 'https://wordpress.org/support/plugin/storecanvas-lite/reviews/#new-post';
	const ACTION     = 'sclt_review_nudge';

	/**
	 * Singleton instance.
	 *
	 * @var SCLT_Review_Nudge|null
	 */
	private static $instance = null;

	/**
	 * Singleton accessor.
	 *
	 * @return SCLT_Review_Nudge
	 */
	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Wire admin hooks and record install time if missing.
	 */
	private function __construct() {
		self::maybe_store_install_time();
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'count_order' ), 30, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'count_order' ), 30, 1 );
		add_action( 'admin_init', array( $this, 'maybe_handle_action' ) );
		add_action( 'admin_notices', array( $this, 'render_notice' ) );
		add_filter( 'plugin_row_meta', array( $this, 'row_meta' ), 10, 2 );
		add_filter( 'admin_footer_text', array( $this, 'footer_text' ) );
	}

	/**
	 * Store the install timestamp once if it is missing.
	 */
	public static function maybe_store_install_time() {
		if ( false === get_option( self::OPTION_INSTALLED_AT, false ) ) {
			add_option( self::OPTION_INSTALLED_AT, time(), '', false );
		}
	}

	/**
	 * Pure threshold check, kept free of WordPress calls for the test suite.
	 *
	 * @param int  $order_count   Real orders that used Lite options or a design.
	 * @param int  $installed_at  Unix timestamp of first install.
	 * @param int  $now           Current unix timestamp.
	 * @param bool $dismissed     Whether the notice was dismissed for good.
	 * @param int  $snoozed_until Unix timestamp the "later" snooze ends (0 = never snoozed).
	 * @param bool $set_up        Whether a real published product uses Lite options or the canvas.
	 * @return bool
	 */
	public static function should_show( $order_count, $installed_at, $now, $dismissed, $snoozed_until = 0, $set_up = false ) {
		if ( $dismissed ) {
			return false;
		}
		$installed_at = (int) $installed_at;
		if ( $installed_at <= 0 ) {
			return false;
		}
		if ( (int) $snoozed_until > (int) $now ) {
			return false;
		}
		$elapsed = (int) $now - $installed_at;
		if ( (int) $order_count >= self::MIN_ORDERS && $elapsed >= self::MIN_DAYS * DAY_IN_SECONDS ) {
			return true;
		}
		return $set_up && $elapsed >= self::SETUP_DAYS * DAY_IN_SECONDS;
	}

	/**
	 * Whether the one allowed "later" snooze is still available.
	 *
	 * @param int $snoozed_until Stored snooze end (0 = never snoozed).
	 * @return bool
	 */
	public static function can_snooze( $snoozed_until ) {
		return (int) $snoozed_until <= 0;
	}

	/**
	 * Whether an order's items carry StoreCanvas Lite options or a design.
	 *
	 * @param array $item_meta_keys One list of meta keys per line item.
	 * @return bool
	 */
	public static function order_uses_lite( array $item_meta_keys ) {
		foreach ( $item_meta_keys as $keys ) {
			foreach ( (array) $keys as $key ) {
				if ( SCLT_Plugin::CART_OPTIONS === $key || SCLT_Canvas::ITEM_META === $key ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Count a placed order once if it used Lite options or a design.
	 *
	 * @param int|WC_Order $order Order or order ID.
	 */
	public function count_order( $order ) {
		if ( ! is_object( $order ) && function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( $order );
		}
		if ( ! $order || ! method_exists( $order, 'get_items' ) || $order->get_meta( self::ORDER_FLAG ) ) {
			return;
		}
		$keys = array();
		foreach ( $order->get_items() as $item ) {
			$product_id = method_exists( $item, 'get_product_id' ) ? (int) $item->get_product_id() : 0;
			if ( $product_id && get_post_meta( $product_id, SCLT_Demo::META, true ) ) {
				continue; // A test order on the demo product is not real use.
			}
			$row = array();
			foreach ( $item->get_meta_data() as $meta ) {
				$row[] = $meta->key;
			}
			$keys[] = $row;
		}
		if ( ! self::order_uses_lite( $keys ) ) {
			return;
		}
		$order->update_meta_data( self::ORDER_FLAG, 1 );
		$order->save_meta_data();
		update_option( self::OPTION_COUNT, (int) get_option( self::OPTION_COUNT, 0 ) + 1, false );
	}

	/**
	 * Whether a real (non-demo) published product has Lite options, an option
	 * group or the design canvas switched on. Cached for a day.
	 *
	 * @return bool
	 */
	public function store_is_set_up() {
		$cached = get_transient( self::SETUP_TRANSIENT );
		if ( false !== $cached ) {
			return 'yes' === $cached;
		}
		$ids    = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => 'publish',
				'posts_per_page' => 20,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'relation' => 'OR',
					array(
						'key'     => SCLT_Plugin::META_OPTIONS,
						'compare' => 'EXISTS',
					),
					array(
						'key'     => SCLT_Plugin::META_OPTION_GROUPS,
						'compare' => 'EXISTS',
					),
					array(
						'key'     => SCLT_Canvas::META,
						'compare' => 'EXISTS',
					),
				),
			)
		);
		$set_up = false;
		foreach ( (array) $ids as $id ) {
			if ( get_post_meta( $id, SCLT_Demo::META, true ) ) {
				continue;
			}
			$canvas = get_post_meta( $id, SCLT_Canvas::META, true );
			if ( get_post_meta( $id, SCLT_Plugin::META_OPTIONS, true ) || get_post_meta( $id, SCLT_Plugin::META_OPTION_GROUPS, true ) || ( is_array( $canvas ) && ! empty( $canvas['enabled'] ) ) ) {
				$set_up = true;
				break;
			}
		}
		set_transient( self::SETUP_TRANSIENT, $set_up ? 'yes' : 'no', DAY_IN_SECONDS );
		return $set_up;
	}

	/**
	 * Handle "later" and "dismiss" links (GET + nonce).
	 */
	public function maybe_handle_action() {
		if ( ! isset( $_GET[ self::ACTION ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( self::ACTION );
		$what = sanitize_key( wp_unslash( $_GET[ self::ACTION ] ) );
		if ( 'later' === $what && self::can_snooze( (int) get_option( self::OPTION_SNOOZED, 0 ) ) ) {
			update_option( self::OPTION_SNOOZED, time() + self::SNOOZE_DAYS * DAY_IN_SECONDS, false );
		} else {
			update_option( self::OPTION_DISMISSED, 1, false );
		}
		$redirect = wp_get_referer();
		if ( ! $redirect ) {
			$redirect = admin_url();
		}
		wp_safe_redirect( remove_query_arg( array( self::ACTION, '_wpnonce' ), $redirect ) );
		exit;
	}

	/**
	 * Render the notice on the dashboard, plugins, orders and Lite screens.
	 */
	public function render_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$ok     = array( 'dashboard', 'plugins', 'edit-shop_order', 'woocommerce_page_wc-orders', 'edit-product', 'product_page_sclt-help' );
		if ( ! $screen || ! in_array( $screen->id, $ok, true ) ) {
			return;
		}
		$dismissed = (bool) get_option( self::OPTION_DISMISSED, 0 );
		$snoozed   = (int) get_option( self::OPTION_SNOOZED, 0 );
		$installed = (int) get_option( self::OPTION_INSTALLED_AT, 0 );
		if ( $dismissed || $installed <= 0 || time() - $installed < self::MIN_DAYS * DAY_IN_SECONDS || $snoozed > time() ) {
			return;
		}
		$count  = (int) get_option( self::OPTION_COUNT, 0 );
		$set_up = $count < self::MIN_ORDERS && $this->store_is_set_up();
		if ( ! self::should_show( $count, $installed, time(), $dismissed, $snoozed, $set_up ) ) {
			return;
		}

		$help_url    = SCLT_Hub::page_url();
		$later_url   = wp_nonce_url( add_query_arg( self::ACTION, 'later' ), self::ACTION );
		$dismiss_url = wp_nonce_url( add_query_arg( self::ACTION, 'dismiss' ), self::ACTION );

		echo '<div class="notice notice-info sclt-review-nudge"><p>';
		echo esc_html__( 'You have been using StoreCanvas Lite on your store for a while now. If it has been useful, a short review on WordPress.org helps other store owners find it. If something is not working, tell us and we will help.', 'storecanvas-lite' );
		echo '</p><p>';
		echo '<a class="button button-primary" href="' . esc_url( self::REVIEW_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Leave a review', 'storecanvas-lite' ) . '</a> ';
		echo '<a class="button" href="' . esc_url( $help_url ) . '">' . esc_html__( 'Get help', 'storecanvas-lite' ) . '</a> ';
		if ( self::can_snooze( $snoozed ) ) {
			echo '<a href="' . esc_url( $later_url ) . '">' . esc_html__( 'Maybe later', 'storecanvas-lite' ) . '</a> &middot; ';
		}
		echo '<a href="' . esc_url( $dismiss_url ) . '">' . esc_html__( 'Dismiss', 'storecanvas-lite' ) . '</a>';
		echo '</p></div>';
	}

	/**
	 * Add a plain "Leave a review" link under the plugin on the Plugins screen.
	 * The same link for everyone; it never asks for a rating first.
	 *
	 * @param array  $links Row meta links.
	 * @param string $file  Plugin basename.
	 * @return array
	 */
	public function row_meta( $links, $file ) {
		if ( SCLT_PLUGIN_BASENAME === $file ) {
			$links[] = '<a href="' . esc_url( self::REVIEW_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Leave a review', 'storecanvas-lite' ) . '</a>';
		}
		return $links;
	}

	/**
	 * One quiet line in the admin footer of StoreCanvas Lite's own screens only.
	 *
	 * @param string $text Footer text.
	 * @return string
	 */
	public function footer_text( $text ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'product_page_sclt-help' ), true ) ) {
			return $text;
		}
		return sprintf(
			/* translators: %s: link to the WordPress.org review form */
			esc_html__( 'Finding StoreCanvas Lite useful? A %s on WordPress.org helps other store owners find it.', 'storecanvas-lite' ),
			'<a href="' . esc_url( self::REVIEW_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'short review', 'storecanvas-lite' ) . '</a>'
		);
	}
}
