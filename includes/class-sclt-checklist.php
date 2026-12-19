<?php
/**
 * First-product checklist (1.8.0): Use a template, Add photo, Set print area, Preview as
 * shopper. Shown in a box on the product screen and as a progress line on the quick
 * setup page, each step linking to where it is done. Also the safe "make another product
 * like this" copy, which keeps the whole StoreCanvas setup but none of the markers that
 * tie a product to the demo, quick setup or an import.
 *
 * Nothing here calls out to any server.
 *
 * @package StoreCanvasLite
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Checklist and safe product copy.
 */
class SCLT_Checklist {

	/** Product meta: the print area was saved while the product had a photo. */
	const META_AREA = '_sclt_area_set';

	/** Product meta: someone who can edit the product opened its shop page. */
	const META_PREVIEWED = '_sclt_previewed';

	/** Admin-post action for the copy. */
	const COPY_ACTION = 'sclt_copy_product';

	/**
	 * Meta a copied product must not carry: demo/setup/import markers and this
	 * checklist's own progress (the copy starts its own checklist).
	 */
	const COPY_EXCLUDE = array( '_sclt_demo', '_sclt_setup_key', '_sclt_apf_source', self::META_AREA, self::META_PREVIEWED );

	/**
	 * Singleton instance.
	 *
	 * @var SCLT_Checklist|null
	 */
	private static $instance = null;

	/**
	 * Singleton accessor.
	 *
	 * @return SCLT_Checklist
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
		add_action( 'add_meta_boxes', array( $this, 'meta_box' ) );
		add_action( 'template_redirect', array( $this, 'note_preview' ) );
		add_action( 'admin_post_' . self::COPY_ACTION, array( $this, 'handle_copy' ) );
		add_filter( 'woocommerce_duplicate_product_exclude_meta', array( __CLASS__, 'exclude_meta' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Steps (pure)                                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * The four steps with their state. Pure.
	 *
	 * @param array $state template, photo, area, previewed (bool) and the urls
	 *                     template_url, photo_url, area_url, preview_url.
	 * @return array[] key, label, help, done, url.
	 */
	public static function steps( $state ) {
		$state = is_array( $state ) ? $state : array();
		$rows  = array(
			'template' => array(
				__( 'Use a template', 'storecanvas-lite' ),
				__( 'Start from a ready product (t-shirt, mug, business cards) in quick setup, or turn the designer on in the StoreCanvas tab.', 'storecanvas-lite' ),
			),
			'photo'    => array(
				__( 'Add photo', 'storecanvas-lite' ),
				__( 'Set your own product image. Shoppers design on top of it.', 'storecanvas-lite' ),
			),
			'area'     => array(
				__( 'Set print area', 'storecanvas-lite' ),
				__( 'Drag the print area box over the part of the photo you print on, then update the product.', 'storecanvas-lite' ),
			),
			'preview'  => array(
				__( 'Preview as shopper', 'storecanvas-lite' ),
				__( 'Open the product page and try the designer once, on a phone too if you can.', 'storecanvas-lite' ),
			),
		);
		$out = array();
		foreach ( $rows as $key => $row ) {
			$out[] = array(
				'key'   => $key,
				'label' => $row[0],
				'help'  => $row[1],
				'done'  => ! empty( $state[ $key ] ),
				'url'   => isset( $state[ $key . '_url' ] ) ? (string) $state[ $key . '_url' ] : '',
			);
		}
		return $out;
	}

	/**
	 * Done steps / all steps. Pure.
	 *
	 * @param array[] $steps From steps().
	 * @return int[] array( done, total ).
	 */
	public static function progress( $steps ) {
		$done = 0;
		foreach ( (array) $steps as $s ) {
			if ( ! empty( $s['done'] ) ) {
				++$done;
			}
		}
		return array( $done, count( (array) $steps ) );
	}

	/**
	 * Whether an image id is one of the plain blank pictures quick setup adds. Pure
	 * apart from the option read.
	 *
	 * @param int $image_id Attachment id.
	 * @return bool
	 */
	public static function is_blank_picture( $image_id ) {
		$map = get_option( 'sclt_setup_blanks', array() );
		return $image_id > 0 && is_array( $map ) && in_array( (int) $image_id, array_map( 'intval', $map ), true );
	}

	/**
	 * Step state of one product.
	 *
	 * @param WC_Product $product Product.
	 * @return array For steps().
	 */
	public static function state_for( $product ) {
		$id       = (int) $product->get_id();
		$settings = class_exists( 'SCLT_Canvas' ) ? SCLT_Canvas::get_settings( $id ) : array();
		$image    = (int) $product->get_image_id();
		$on       = ! empty( $settings['enabled'] );
		$preview  = 'publish' === $product->get_status() ? get_permalink( $id ) : ( function_exists( 'get_preview_post_link' ) ? get_preview_post_link( $id ) : '' );
		return array(
			'template'     => $on || '' !== (string) get_post_meta( $id, '_sclt_setup_key', true ),
			'photo'        => $image > 0 && ! self::is_blank_picture( $image ),
			'area'         => $on && (bool) get_post_meta( $id, self::META_AREA, true ),
			'preview'      => (bool) get_post_meta( $id, self::META_PREVIEWED, true ),
			'template_url' => class_exists( 'SCLT_Setup' ) ? SCLT_Setup::url() : '',
			'photo_url'    => get_edit_post_link( $id, 'raw' ) . '#postimagediv',
			'area_url'     => get_edit_post_link( $id, 'raw' ) . '#sclt_product_data',
			'preview_url'  => (string) $preview,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Hooks                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Remember the print area was saved on a real photo. Called from
	 * SCLT_Canvas::save_settings.
	 *
	 * @param int   $product_id Product id.
	 * @param array $settings   Saved canvas settings.
	 */
	public static function note_area_saved( $product_id, $settings ) {
		if ( empty( $settings['enabled'] ) || ! function_exists( 'get_post_thumbnail_id' ) ) {
			return;
		}
		$image = (int) get_post_thumbnail_id( $product_id );
		if ( $image > 0 && ! self::is_blank_picture( $image ) ) {
			update_post_meta( $product_id, self::META_AREA, 1 );
		}
	}

	/**
	 * Note that a shop manager looked at the product page with the designer on.
	 */
	public function note_preview() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}
		$id = (int) get_queried_object_id();
		if ( $id <= 0 || ! current_user_can( 'edit_product', $id ) || get_post_meta( $id, self::META_PREVIEWED, true ) ) {
			return;
		}
		if ( class_exists( 'SCLT_Canvas' ) && SCLT_Canvas::is_enabled( $id ) ) {
			update_post_meta( $id, self::META_PREVIEWED, 1 );
		}
	}

	/**
	 * Keep demo/setup/import markers off a duplicated product (WooCommerce Duplicate
	 * and our own copy).
	 *
	 * @param string[] $keys Meta keys WooCommerce leaves out.
	 * @return string[]
	 */
	public static function exclude_meta( $keys ) {
		return array_values( array_unique( array_merge( (array) $keys, self::COPY_EXCLUDE ) ) );
	}

	/**
	 * Checklist box on the product screen, only for products with the designer on or
	 * made by quick setup.
	 */
	public function meta_box() {
		global $post;
		if ( ! $post || 'product' !== $post->post_type || ! function_exists( 'wc_get_product' ) ) {
			return;
		}
		$product = wc_get_product( $post->ID );
		if ( ! $product ) {
			return;
		}
		$state = self::state_for( $product );
		if ( ! $state['template'] ) {
			return;
		}
		add_meta_box( 'sclt-checklist', __( 'StoreCanvas checklist', 'storecanvas-lite' ), array( $this, 'render_box' ), 'product', 'side', 'high' );
	}

	/**
	 * Copy link for a product.
	 *
	 * @param int $product_id Product id.
	 * @return string
	 */
	public static function copy_url( $product_id ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'  => self::COPY_ACTION,
					'product' => (int) $product_id,
				),
				admin_url( 'admin-post.php' )
			),
			self::COPY_ACTION . '_' . (int) $product_id
		);
	}

	/**
	 * Steps list HTML.
	 *
	 * @param array[] $steps From steps().
	 */
	public static function render_steps( $steps ) {
		echo '<ol class="sclt-checklist">';
		foreach ( $steps as $s ) {
			echo '<li class="' . ( $s['done'] ? 'is-done' : 'is-todo' ) . '">';
			echo '<span class="sclt-checklist__mark" aria-hidden="true">' . ( $s['done'] ? '&#10003;' : '&#9675;' ) . '</span> ';
			if ( ! $s['done'] && '' !== $s['url'] ) {
				echo '<a href="' . esc_url( $s['url'] ) . '"' . ( 'preview' === $s['key'] ? ' target="_blank" rel="noopener"' : '' ) . '>' . esc_html( $s['label'] ) . '</a>';
			} else {
				echo '<strong>' . esc_html( $s['label'] ) . '</strong>';
			}
			echo '<span class="screen-reader-text"> ' . esc_html( $s['done'] ? __( '(done)', 'storecanvas-lite' ) : __( '(to do)', 'storecanvas-lite' ) ) . '</span>';
			if ( ! $s['done'] ) {
				echo '<br /><span class="description">' . esc_html( $s['help'] ) . '</span>';
			}
			echo '</li>';
		}
		echo '</ol>';
	}

	/**
	 * Box content.
	 *
	 * @param WP_Post $post Product post.
	 */
	public function render_box( $post ) {
		$product = wc_get_product( $post->ID );
		if ( ! $product ) {
			return;
		}
		$steps           = self::steps( self::state_for( $product ) );
		list( $d, $all ) = self::progress( $steps );
		echo '<style>.sclt-checklist{margin:0 0 8px 0;list-style:none}.sclt-checklist li{margin:0 0 8px}.sclt-checklist .is-done{color:#50575e}.sclt-checklist__mark{display:inline-block;width:1.2em;color:#008a20;font-weight:700}.sclt-checklist .is-todo .sclt-checklist__mark{color:#8c8f94}</style>';
		/* translators: 1: steps done, 2: all steps */
		echo '<p>' . esc_html( sprintf( __( '%1$d of %2$d done', 'storecanvas-lite' ), $d, $all ) ) . '</p>';
		self::render_steps( $steps );
		if ( current_user_can( 'edit_products' ) && 'auto-draft' !== $post->post_status ) {
			echo '<p><a class="button" href="' . esc_url( self::copy_url( $post->ID ) ) . '">' . esc_html__( 'Make another product like this', 'storecanvas-lite' ) . '</a></p>';
			echo '<p class="description">' . esc_html__( 'Copies the photo, options, prices, choice stock and designer setup into a new draft. Nothing goes live until you publish it.', 'storecanvas-lite' ) . '</p>';
		}
	}

	/* ------------------------------------------------------------------ */
	/* Safe copy                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Copy a product (WooCommerce's own duplicate, so variations, images and every
	 * option come along) as a draft without the excluded markers.
	 *
	 * @param int $product_id Product id.
	 * @return int New product id, 0 on failure.
	 */
	public static function copy_product( $product_id ) {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		if ( ! $product || ! defined( 'WC_ABSPATH' ) ) {
			return 0;
		}
		if ( ! class_exists( 'WC_Admin_Duplicate_Product' ) ) {
			$file = WC_ABSPATH . 'includes/admin/class-wc-admin-duplicate-product.php';
			if ( ! is_readable( $file ) ) {
				return 0;
			}
			include_once $file;
		}
		$dup = new WC_Admin_Duplicate_Product();
		$new = $dup->product_duplicate( $product );
		if ( ! $new || ! $new->get_id() ) {
			return 0;
		}
		// Belt and braces: an old WooCommerce without the exclude filter.
		foreach ( self::COPY_EXCLUDE as $key ) {
			delete_post_meta( $new->get_id(), $key );
		}
		return (int) $new->get_id();
	}

	/**
	 * Admin-post: make the copy and open it.
	 */
	public function handle_copy() {
		$id = isset( $_GET['product'] ) ? absint( $_GET['product'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked next.
		check_admin_referer( self::COPY_ACTION . '_' . $id );
		if ( ! $id || ! current_user_can( 'edit_products' ) || ! current_user_can( 'edit_product', $id ) ) {
			wp_die( esc_html__( 'Forbidden', 'storecanvas-lite' ) );
		}
		$new = self::copy_product( $id );
		if ( ! $new ) {
			wp_die( esc_html__( 'The product could not be copied.', 'storecanvas-lite' ) );
		}
		wp_safe_redirect( get_edit_post_link( $new, 'raw' ) );
		exit;
	}
}
