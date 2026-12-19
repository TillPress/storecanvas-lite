<?php
/**
 * Artwork list (1.8.0): one read-only screen with every ordered design and uploaded
 * file, newest first: order, customer, product, sides with previews, and download links
 * for the previews, print files, customer images and option uploads. Links are the same
 * signed, short-lived links as on the order screen. Nothing is changed from here except
 * "Make another product like this", which makes a new draft.
 *
 * @package StoreCanvasLite
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Artwork admin page.
 */
class SCLT_Artwork {

	const PAGE     = 'sclt-artwork';
	const PER_PAGE = 20;

	/**
	 * Singleton instance.
	 *
	 * @var SCLT_Artwork|null
	 */
	private static $instance = null;

	/**
	 * Singleton accessor.
	 *
	 * @return SCLT_Artwork
	 */
	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Wire hooks.
	 */
	private function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ), 58 );
	}

	/**
	 * Register the page under Products.
	 */
	public function menu() {
		add_submenu_page(
			'edit.php?post_type=product',
			__( 'Customer artwork', 'storecanvas-lite' ),
			__( 'Customer artwork', 'storecanvas-lite' ),
			'edit_shop_orders',
			self::PAGE,
			array( $this, 'render' )
		);
	}

	/**
	 * Page URL.
	 *
	 * @param array $args Query args.
	 * @return string
	 */
	public static function url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'edit.php?post_type=product' ) );
	}

	/**
	 * Download links of one order line: label + url, previews and print files per side,
	 * then customer images, then option uploads.
	 *
	 * @param object $item Order item (get_meta).
	 * @param int    $ttl  Link lifetime in seconds.
	 * @return array{sides: array, links: array[]} sides = side => preview file name.
	 */
	public static function item_files( $item, $ttl = HOUR_IN_SECONDS ) {
		$out = array(
			'sides' => array(),
			'links' => array(),
		);
		if ( ! is_object( $item ) || ! method_exists( $item, 'get_meta' ) ) {
			return $out;
		}
		$design = $item->get_meta( SCLT_Canvas::ITEM_META );
		if ( SCLT_Canvas::stored_design_is_valid( $design ) ) {
			$labels   = SCLT_Canvas::side_labels();
			$previews = SCLT_Canvas::side_files( $design, 'previews' );
			$prints   = SCLT_Canvas::side_files( $design, 'prints' );
			foreach ( $previews as $side => $name ) {
				$out['sides'][ $side ] = $name;
				$out['links'][]        = array(
					/* translators: %s: side of the product, e.g. Front */
					'label' => sprintf( __( '%s preview (PNG)', 'storecanvas-lite' ), $labels[ $side ] ),
					'url'   => SCLT_Canvas::file_url( $name, $ttl, true ),
				);
				if ( isset( $prints[ $side ] ) ) {
					$out['links'][] = array(
						/* translators: %s: side of the product, e.g. Front */
						'label' => sprintf( __( '%s print file (transparent PNG)', 'storecanvas-lite' ), $labels[ $side ] ),
						'url'   => SCLT_Canvas::file_url( $prints[ $side ], $ttl, true, 'print-' . $side . '-' . substr( $prints[ $side ], 0, 8 ) . '.png' ),
					);
				}
			}
			$n = 0;
			foreach ( (array) ( $design['files'] ?? array() ) as $f ) {
				if ( ! SCLT_Canvas::is_valid_file_name( $f ) ) {
					continue;
				}
				++$n;
				$out['links'][] = array(
					/* translators: %d: uploaded image number */
					'label' => sprintf( __( 'Customer image %d', 'storecanvas-lite' ), $n ),
					'url'   => SCLT_Canvas::file_url( $f, $ttl, true ),
				);
			}
		}
		if ( class_exists( 'SCLT_Option_Files' ) ) {
			$files = $item->get_meta( SCLT_Option_Files::ITEM_META );
			foreach ( SCLT_Option_Files::clean_list( is_array( $files ) ? $files : array() ) as $row ) {
				$out['links'][] = array(
					'label' => (string) $row['name'],
					'url'   => SCLT_Canvas::file_url( $row['file'], $ttl, true, (string) $row['name'] ),
				);
			}
		}
		return $out;
	}

	/**
	 * Order lines that carry a design or an uploaded file, newest first.
	 *
	 * @param int $page Page number from 1.
	 * @return array{rows: array[], total: int} rows = [ item_id, order_id ].
	 */
	public static function query( $page = 1 ) {
		global $wpdb;
		$items = $wpdb->prefix . 'woocommerce_order_items';
		$meta  = $wpdb->prefix . 'woocommerce_order_itemmeta';
		$keys  = array( SCLT_Canvas::ITEM_META, class_exists( 'SCLT_Option_Files' ) ? SCLT_Option_Files::ITEM_META : SCLT_Canvas::ITEM_META );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- admin list, read only.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(DISTINCT m.order_item_id) FROM %i m INNER JOIN %i i ON i.order_item_id = m.order_item_id WHERE m.meta_key IN (%s, %s) AND i.order_item_type = %s',
				$meta,
				$items,
				$keys[0],
				$keys[1],
				'line_item'
			)
		);
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT DISTINCT i.order_item_id AS item_id, i.order_id AS order_id FROM %i m INNER JOIN %i i ON i.order_item_id = m.order_item_id WHERE m.meta_key IN (%s, %s) AND i.order_item_type = %s ORDER BY i.order_item_id DESC LIMIT %d OFFSET %d',
				$meta,
				$items,
				$keys[0],
				$keys[1],
				'line_item',
				self::PER_PAGE,
				max( 0, ( (int) $page - 1 ) * self::PER_PAGE )
			),
			ARRAY_A
		);
		// phpcs:enable
		return array(
			'rows'  => is_array( $rows ) ? $rows : array(),
			'total' => $total,
		);
	}

	/**
	 * Render the page.
	 */
	public function render() {
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'Forbidden', 'storecanvas-lite' ) );
		}
		$page = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$data = self::query( $page );
		echo '<div class="wrap"><h1>' . esc_html__( 'Customer artwork', 'storecanvas-lite' ) . '</h1>';
		echo '<p>' . esc_html__( 'Every ordered design and uploaded file, newest first. Download links last one hour; reload the page for fresh ones.', 'storecanvas-lite' ) . '</p>';
		if ( ! $data['rows'] ) {
			echo '<p><em>' . esc_html__( 'No ordered designs yet.', 'storecanvas-lite' ) . '</em></p></div>';
			return;
		}
		$labels = SCLT_Canvas::side_labels();
		echo '<style>.sclt-artwork td{vertical-align:top}.sclt-artwork .sclt-art-sides img{border:1px solid #dcdcde;background:#fff;margin:0 6px 4px 0}.sclt-artwork .sclt-art-links li{margin:0 0 3px}</style>';
		echo '<table class="widefat striped sclt-artwork"><thead><tr>';
		foreach ( array( __( 'Order', 'storecanvas-lite' ), __( 'Product', 'storecanvas-lite' ), __( 'Sides', 'storecanvas-lite' ), __( 'Downloads', 'storecanvas-lite' ) ) as $h ) {
			echo '<th scope="col">' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $data['rows'] as $row ) {
			$order = wc_get_order( (int) $row['order_id'] );
			$item  = $order ? $order->get_item( (int) $row['item_id'] ) : null;
			if ( ! $order || ! $item ) {
				continue;
			}
			$files = self::item_files( $item );
			echo '<tr><td>';
			echo '<a href="' . esc_url( $order->get_edit_order_url() ) . '"><strong>#' . esc_html( $order->get_order_number() ) . '</strong></a><br />';
			$date = $order->get_date_created();
			echo esc_html( $date ? $date->date_i18n( get_option( 'date_format' ) ) : '' ) . '<br />';
			echo esc_html( wc_get_order_status_name( $order->get_status() ) ) . '<br />';
			echo esc_html( trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) );
			echo '</td><td>';
			$pid = (int) $item->get_product_id();
			echo esc_html( $item->get_name() ) . ' &times; ' . (int) $item->get_quantity();
			if ( $pid && get_post( $pid ) ) {
				echo '<br /><a href="' . esc_url( get_edit_post_link( $pid, 'raw' ) ) . '">' . esc_html__( 'Edit product', 'storecanvas-lite' ) . '</a>';
				if ( current_user_can( 'edit_products' ) && class_exists( 'SCLT_Checklist' ) ) {
					echo ' &middot; <a href="' . esc_url( SCLT_Checklist::copy_url( $pid ) ) . '">' . esc_html__( 'Make another product like this', 'storecanvas-lite' ) . '</a>';
				}
			}
			echo '</td><td class="sclt-art-sides">';
			if ( $files['sides'] ) {
				foreach ( $files['sides'] as $side => $name ) {
					echo '<figure style="display:inline-block;margin:0">' . SCLT_Canvas::preview_img( $name, 90, HOUR_IN_SECONDS ) . '<figcaption>' . esc_html( $labels[ $side ] ) . '</figcaption></figure>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- preview_img escapes.
				}
			} else {
				echo '&mdash;';
			}
			echo '</td><td><ul class="sclt-art-links">';
			foreach ( $files['links'] as $l ) {
				if ( '' !== $l['url'] ) {
					echo '<li><a href="' . esc_url( $l['url'] ) . '">' . esc_html( $l['label'] ) . '</a></li>';
				}
			}
			echo '</ul></td></tr>';
		}
		echo '</tbody></table>';
		$pages = (int) ceil( $data['total'] / self::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<p class="sclt-art-pages">';
			for ( $p = 1; $p <= $pages; $p++ ) {
				echo $p === $page ? ' <strong>' . (int) $p . '</strong>' : ' <a href="' . esc_url( self::url( array( 'paged' => $p ) ) ) . '">' . (int) $p . '</a>';
			}
			echo '</p>';
		}
		echo '</div>';
	}
}
