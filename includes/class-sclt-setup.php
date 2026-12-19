<?php
/**
 * One-click setup (1.7.0): tick what you sell (t-shirts, mugs, business cards) and
 * StoreCanvas Lite creates a draft product for each with the canvas, print area, back
 * side, quick layouts and sample options already set. Step two is one screen to type the
 * prices and publish.
 *
 * Nothing here calls out to any server.
 *
 * @package StoreCanvasLite
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Quick setup page.
 */
class SCLT_Setup {

	const PAGE = 'sclt-setup';
	const META = '_sclt_setup_key';

	/**
	 * Singleton instance.
	 *
	 * @var SCLT_Setup|null
	 */
	private static $instance = null;

	/**
	 * Singleton accessor.
	 *
	 * @return SCLT_Setup
	 */
	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Wire admin hooks.
	 */
	private function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ), 59 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_post_sclt_setup_create', array( $this, 'handle_create' ) );
		add_action( 'admin_post_sclt_setup_prices', array( $this, 'handle_prices' ) );
		add_filter( 'plugin_action_links_' . SCLT_PLUGIN_BASENAME, array( $this, 'action_links' ) );
	}

	/**
	 * Plugins-screen link.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Quick setup', 'storecanvas-lite' ) . '</a>' );
		return $links;
	}

	/* ------------------------------------------------------------------ */
	/* Pure helpers                                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * What the page offers: canvas template key => product name and sample option fields.
	 *
	 * @return array key => [ label, name, fields ].
	 */
	public static function products() {
		$select = static function ( $id, $label, $choices ) {
			$rows = array();
			foreach ( $choices as $c ) {
				$rows[] = array(
					'value' => $c,
					'label' => $c,
				);
			}
			return array(
				'id'         => $id,
				'type'       => 'select',
				'label'      => $label,
				'required'   => 1,
				'price_type' => 'none',
				'choices'    => $rows,
			);
		};
		return array(
			'tshirt' => array(
				'label'  => __( 'T-shirts', 'storecanvas-lite' ),
				'name'   => __( 'Custom t-shirt', 'storecanvas-lite' ),
				'fields' => array(
					$select( 'size', __( 'Size', 'storecanvas-lite' ), array( 'S', 'M', 'L', 'XL', '2XL', '3XL' ) ),
					$select( 'color', __( 'Colour', 'storecanvas-lite' ), array( __( 'White', 'storecanvas-lite' ), __( 'Black', 'storecanvas-lite' ), __( 'Navy', 'storecanvas-lite' ), __( 'Heather grey', 'storecanvas-lite' ) ) ),
				),
			),
			'mug'    => array(
				'label'  => __( 'Mugs', 'storecanvas-lite' ),
				'name'   => __( 'Custom mug', 'storecanvas-lite' ),
				'fields' => array(
					$select( 'size', __( 'Size', 'storecanvas-lite' ), array( '11 oz', '15 oz' ) ),
				),
			),
			'card'   => array(
				'label'  => __( 'Business cards', 'storecanvas-lite' ),
				'name'   => __( 'Custom business cards', 'storecanvas-lite' ),
				'fields' => array(
					$select( 'paper', __( 'Paper', 'storecanvas-lite' ), array( '14pt Gloss', '16pt Matte', '32pt Uncoated' ) ),
					$select( 'quantity', __( 'Quantity', 'storecanvas-lite' ), array( '250', '500', '1000', '2500' ) ),
				),
			),
		);
	}

	/**
	 * Canvas settings for a product type, from the canvas templates. Pure apart from the
	 * canvas sanitizer.
	 *
	 * @param string $key Template key.
	 * @return array|null Raw settings (sanitized on save), null when unknown.
	 */
	public static function canvas_settings( $key ) {
		$tpls = SCLT_Canvas::templates();
		if ( ! isset( $tpls[ $key ] ) ) {
			return null;
		}
		$t = $tpls[ $key ];
		return SCLT_Canvas::sanitize_settings(
			array(
				'enabled'      => 1,
				'allow_upload' => 1,
				'safe'         => $t['safe'],
				'ratio'        => $t['ratio'],
				'layouts'      => isset( SCLT_Canvas::layout_sets()[ $key ] ) ? $key : '',
				'area'         => $t['area'],
				'back'         => array(
					'enabled' => ! empty( $t['back'] ),
					'area'    => $t['barea'],
				),
			)
		);
	}

	/**
	 * A typed price: '' stays empty (null), otherwise a number rounded to cents. Accepts
	 * "$12.50", "12,50" and "1,250.00". Pure.
	 *
	 * @param mixed $raw      Input.
	 * @param bool  $negative Allow below zero.
	 * @return float|null
	 */
	public static function parse_price( $raw, $negative = false ) {
		$s = preg_replace( '/[^0-9.,\-]/', '', trim( (string) $raw ) );
		if ( '' === $s || '-' === $s ) {
			return null;
		}
		if ( preg_match( '/^-?\d{1,3}(,\d{3})+(\.\d+)?$/', $s ) ) {
			$s = str_replace( ',', '', $s );
		} elseif ( false === strpos( $s, '.' ) && preg_match( '/,\d{1,2}$/', $s ) ) {
			$s = str_replace( ',', '.', $s );
		} else {
			$s = str_replace( ',', '', $s );
		}
		if ( ! is_numeric( $s ) ) {
			return null;
		}
		$v = round( (float) $s, 2 );
		return ( $v < 0 && ! $negative ) ? 0.0 : $v;
	}

	/**
	 * Put typed choice prices on option fields; any non-zero price makes the field a
	 * per-choice (lookup) field. Pure.
	 *
	 * @param array $fields Fields.
	 * @param array $posted field id => [ choice index => typed price ].
	 * @return array
	 */
	public static function apply_choice_prices( $fields, $posted ) {
		$posted = is_array( $posted ) ? $posted : array();
		foreach ( (array) $fields as $i => $f ) {
			$id = (string) ( $f['id'] ?? '' );
			if ( '' === $id || ! isset( $posted[ $id ] ) || ! is_array( $posted[ $id ] ) || empty( $f['choices'] ) ) {
				continue;
			}
			$any = false;
			foreach ( (array) $f['choices'] as $c => $choice ) {
				if ( ! is_array( $choice ) ) {
					continue;
				}
				unset( $fields[ $i ]['choices'][ $c ]['price'] );
				$p = self::parse_price( $posted[ $id ][ $c ] ?? '', true );
				if ( null !== $p ) {
					$fields[ $i ]['choices'][ $c ]['price'] = $p;
					$any                                    = $any || 0.0 !== $p;
				}
			}
			if ( $any ) {
				$fields[ $i ]['price_type'] = 'lookup';
			} elseif ( 'lookup' === ( $f['price_type'] ?? '' ) ) {
				$fields[ $i ]['price_type'] = 'none';
			}
		}
		return $fields;
	}

	/* ------------------------------------------------------------------ */
	/* Products                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Products this page made that still exist, key => id.
	 *
	 * @return array<string,int>
	 */
	public static function existing() {
		$ids = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
				'fields'         => 'ids',
				'posts_per_page' => 20,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'meta_key'       => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			)
		);
		$out = array();
		foreach ( $ids as $id ) {
			$out[ (string) get_post_meta( $id, self::META, true ) ] = (int) $id;
		}
		return $out;
	}

	/**
	 * Create one draft product.
	 *
	 * @param string $key Product type.
	 * @return int Product id, 0 on failure.
	 */
	public static function create_product( $key ) {
		$all      = self::products();
		$settings = self::canvas_settings( $key );
		if ( ! isset( $all[ $key ] ) || null === $settings || ! class_exists( 'WC_Product_Simple' ) ) {
			return 0;
		}
		$p = new WC_Product_Simple();
		$p->set_name( $all[ $key ]['name'] );
		$p->set_status( 'draft' );
		$p->set_short_description( __( 'Add your own text, logo or photo and see it on the product before you order.', 'storecanvas-lite' ) );
		$p->update_meta_data( self::META, $key );
		$id = (int) $p->save();
		if ( ! $id ) {
			return 0;
		}
		if ( 'tshirt' === $key ) {
			// Plain blank shirt pictures, so the canvas shows a shirt before the shop has photos.
			$front = self::blank_picture( 'tee-front' );
			$back  = self::blank_picture( 'tee-back' );
			if ( $front ) {
				set_post_thumbnail( $id, $front );
			}
			if ( $back ) {
				$settings['back']['image_id'] = $back;
			}
		}
		update_post_meta( $id, SCLT_Canvas::META, $settings );
		$fields = array_values( array_filter( array_map( array( 'SCLT_Product_Options', 'sanitize_field_row' ), $all[ $key ]['fields'] ) ) );
		update_post_meta( $id, SCLT_Plugin::META_OPTIONS, array( 'fields' => $fields ) );
		return $id;
	}

	/**
	 * Media library copy of a bundled blank picture (assets/img/<name>.png), made once.
	 *
	 * @param string $name File name without .png.
	 * @return int Attachment id, 0 on failure.
	 */
	private static function blank_picture( $name ) {
		$name = sanitize_file_name( $name );
		$map  = get_option( 'sclt_setup_blanks', array() );
		$map  = is_array( $map ) ? $map : array();
		if ( ! empty( $map[ $name ] ) && 'attachment' === get_post_type( (int) $map[ $name ] ) ) {
			return (int) $map[ $name ];
		}
		$src = SCLT_PLUGIN_DIR . 'assets/img/' . $name . '.png';
		if ( ! is_readable( $src ) ) {
			return 0;
		}
		$up = wp_upload_bits( 'storecanvas-blank-' . $name . '.png', null, (string) file_get_contents( $src ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin file.
		if ( ! empty( $up['error'] ) || empty( $up['file'] ) ) {
			return 0;
		}
		$att = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/png',
				'post_title'     => 'StoreCanvas blank ' . $name,
				'post_status'    => 'inherit',
			),
			$up['file']
		);
		if ( ! $att || is_wp_error( $att ) ) {
			return 0;
		}
		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		wp_update_attachment_metadata( $att, wp_generate_attachment_metadata( $att, $up['file'] ) );
		$map[ $name ] = (int) $att;
		update_option( 'sclt_setup_blanks', $map, false );
		return (int) $att;
	}

	/**
	 * A stored price for an input box: '' stays '', numbers get two decimals. Pure.
	 *
	 * @param mixed $v Stored value.
	 * @return string
	 */
	public static function show_price( $v ) {
		return ( '' === $v || null === $v || ! is_numeric( $v ) ) ? '' : number_format( (float) $v, 2, '.', '' );
	}

	/* ------------------------------------------------------------------ */
	/* Admin                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Register the submenu page.
	 */
	public function menu() {
		add_submenu_page(
			'edit.php?post_type=product',
			__( 'StoreCanvas quick setup', 'storecanvas-lite' ),
			__( 'StoreCanvas setup', 'storecanvas-lite' ),
			'edit_products',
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
	 * Small layout styles on this screen only.
	 *
	 * @param string $hook Admin page hook.
	 */
	public function assets( $hook ) {
		if ( ! is_string( $hook ) || false === strpos( $hook, self::PAGE ) ) {
			return;
		}
		wp_register_style( 'sclt-setup', false, array(), SCLT_VERSION );
		wp_enqueue_style( 'sclt-setup' );
		wp_add_inline_style( 'sclt-setup', '.sclt-setup-pick label{display:block;padding:6px 0;font-size:14px}.sclt-setup-table td{vertical-align:top}.sclt-setup-table input.sclt-price{width:90px}.sclt-setup-choices{display:grid;grid-template-columns:auto 90px;gap:4px 8px;align-items:center;margin:0 0 8px}.sclt-setup-choices input{width:90px}.sclt-setup-sub{font-weight:600;margin:6px 0 4px}.sclt-setup-needs{color:#b32d2e}' );
	}

	/**
	 * Render the page.
	 */
	public function render() {
		if ( ! current_user_can( 'edit_products' ) ) {
			wp_die( esc_html__( 'Forbidden', 'storecanvas-lite' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		$made  = isset( $_GET['made'] ) ? absint( $_GET['made'] ) : -1;
		$saved = isset( $_GET['saved'] ) ? absint( $_GET['saved'] ) : -1;
		$held  = isset( $_GET['held'] ) ? absint( $_GET['held'] ) : 0;
		// phpcs:enable
		$all  = self::products();
		$have = self::existing();
		echo '<div class="wrap"><h1>' . esc_html__( 'StoreCanvas quick setup', 'storecanvas-lite' ) . '</h1>';
		if ( $made >= 0 ) {
			/* translators: %d: products */
			echo '<div class="notice notice-success"><p>' . esc_html( sprintf( _n( 'Created %d draft product. Type its prices below, then publish.', 'Created %d draft products. Type their prices below, then publish.', $made, 'storecanvas-lite' ), $made ) ) . '</p></div>';
		}
		if ( $saved >= 0 ) {
			$msg = __( 'Prices saved.', 'storecanvas-lite' );
			if ( $held ) {
				$msg .= ' ' . __( 'Products without a price stay drafts.', 'storecanvas-lite' );
			}
			echo '<div class="notice notice-success"><p>' . esc_html( $msg ) . '</p></div>';
		}

		$left = array_diff_key( $all, $have );
		echo '<h2>' . esc_html__( '1. Pick what you sell', 'storecanvas-lite' ) . '</h2>';
		if ( $left ) {
			echo '<p>' . esc_html__( 'Each pick becomes a draft product with the designer on, the print area and back side set, quick layouts for shoppers and sample options. Nothing goes live until you publish it.', 'storecanvas-lite' ) . '</p>';
			echo '<form class="sclt-setup-pick" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'sclt_setup_create' );
			echo '<input type="hidden" name="action" value="sclt_setup_create" />';
			foreach ( $left as $key => $row ) {
				echo '<label><input type="checkbox" name="keys[]" value="' . esc_attr( $key ) . '" checked="checked" /> ' . esc_html( $row['label'] ) . '</label>';
			}
			submit_button( __( 'Create my products', 'storecanvas-lite' ) );
			echo '</form>';
		} else {
			echo '<p>' . esc_html__( 'All set up. Edit each product to add your own photos.', 'storecanvas-lite' ) . '</p>';
		}

		if ( $have ) {
			$this->render_prices( $have );
		}
		echo '<p class="description">' . esc_html__( 'StoreCanvas Pro sets up 40 product types this way, including flyers, banners, signs, hoodies and hats, with print-ready sizes and decoration pricing.', 'storecanvas-lite' ) . ' <a href="' . esc_url( SCLT_Hub::PRO_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'See StoreCanvas Pro', 'storecanvas-lite' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * Step 2: prices and publish.
	 *
	 * @param array $have key => product id.
	 */
	private function render_prices( $have ) {
		echo '<h2>' . esc_html__( '2. Check and set prices', 'storecanvas-lite' ) . '</h2>';
		echo '<p>' . esc_html__( 'Option prices are added to the product price. Leave an option blank or 0 for no extra charge.', 'storecanvas-lite' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'sclt_setup_prices' );
		echo '<input type="hidden" name="action" value="sclt_setup_prices" />';
		/* translators: %s: currency symbol */
		echo '<table class="widefat striped sclt-setup-table"><thead><tr><th>' . esc_html__( 'Product', 'storecanvas-lite' ) . '</th><th>' . esc_html( sprintf( __( 'Price (%s)', 'storecanvas-lite' ), get_woocommerce_currency_symbol() ) ) . '</th><th>' . esc_html__( 'Option prices (added)', 'storecanvas-lite' ) . '</th><th>' . esc_html__( 'Publish', 'storecanvas-lite' ) . '</th></tr></thead><tbody>';
		foreach ( $have as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product ) {
				continue;
			}
			$n      = 'p[' . (int) $id . ']';
			$price  = (string) $product->get_regular_price();
			$live   = 'publish' === $product->get_status();
			$opts   = get_post_meta( $id, SCLT_Plugin::META_OPTIONS, true );
			$fields = is_array( $opts ) && isset( $opts['fields'] ) ? (array) $opts['fields'] : array();
			echo '<tr><td><strong><a href="' . esc_url( (string) get_edit_post_link( $id, 'url' ) ) . '">' . esc_html( $product->get_name() ) . '</a></strong><br /><span class="description">' . esc_html( $live ? __( 'Live', 'storecanvas-lite' ) : __( 'Draft', 'storecanvas-lite' ) ) . '</span><br /><a href="' . esc_url( (string) get_permalink( $id ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Preview', 'storecanvas-lite' ) . '</a>';
			if ( class_exists( 'SCLT_Checklist' ) ) {
				list( $done, $all ) = SCLT_Checklist::progress( SCLT_Checklist::steps( SCLT_Checklist::state_for( $product ) ) );
				/* translators: 1: steps done, 2: all steps */
				echo '<br /><a class="sclt-setup-checklist" href="' . esc_url( (string) get_edit_post_link( $id, 'url' ) ) . '#sclt-checklist">' . esc_html( sprintf( __( 'Checklist: %1$d of %2$d done', 'storecanvas-lite' ), $done, $all ) ) . '</a>';
			}
			echo '</td>';
			echo '<td><input class="sclt-price" type="text" inputmode="decimal" placeholder="0.00" name="' . esc_attr( $n ) . '[price]" value="' . esc_attr( self::show_price( $price ) ) . '" aria-label="' . esc_attr( $product->get_name() ) . '" />';
			if ( '' === $price ) {
				echo '<br /><span class="sclt-setup-needs">' . esc_html__( 'Needs a price', 'storecanvas-lite' ) . '</span>';
			}
			echo '</td><td>';
			foreach ( $fields as $f ) {
				if ( empty( $f['choices'] ) || ! in_array( (string) ( $f['type'] ?? '' ), array( 'select', 'radio' ), true ) ) {
					continue;
				}
				echo '<div class="sclt-setup-sub">' . esc_html( (string) $f['label'] ) . '</div><div class="sclt-setup-choices">';
				foreach ( (array) $f['choices'] as $c => $choice ) {
					$fid = 'sclt-o-' . (int) $id . '-' . $f['id'] . '-' . (int) $c;
					echo '<label for="' . esc_attr( $fid ) . '">' . esc_html( (string) ( $choice['label'] ?? '' ) ) . '</label><input id="' . esc_attr( $fid ) . '" type="text" inputmode="decimal" placeholder="+0.00" name="' . esc_attr( $n ) . '[opt][' . esc_attr( $f['id'] ) . '][' . (int) $c . ']" value="' . esc_attr( isset( $choice['price'] ) ? self::show_price( $choice['price'] ) : '' ) . '" />';
				}
				echo '</div>';
			}
			echo '</td><td><label><input type="checkbox" name="' . esc_attr( $n ) . '[publish]" value="1" ' . checked( $live, true, false ) . ' /> ' . esc_html__( 'Publish', 'storecanvas-lite' ) . '</label></td></tr>';
		}
		echo '</tbody></table>';
		submit_button( __( 'Save prices', 'storecanvas-lite' ) );
		echo '</form>';
	}

	/**
	 * Create the ticked products.
	 */
	public function handle_create() {
		check_admin_referer( 'sclt_setup_create' );
		if ( ! current_user_can( 'edit_products' ) ) {
			wp_die( esc_html__( 'Forbidden', 'storecanvas-lite' ) );
		}
		$keys = isset( $_POST['keys'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['keys'] ) ) : array();
		$have = self::existing();
		$made = 0;
		foreach ( array_unique( $keys ) as $key ) {
			if ( ! isset( $have[ $key ] ) && self::create_product( $key ) ) {
				++$made;
			}
		}
		wp_safe_redirect( self::url( array( 'made' => $made ) ) );
		exit;
	}

	/**
	 * Save prices and publish.
	 */
	public function handle_prices() {
		check_admin_referer( 'sclt_setup_prices' );
		if ( ! current_user_can( 'edit_products' ) ) {
			wp_die( esc_html__( 'Forbidden', 'storecanvas-lite' ) );
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every value is parsed as a price below.
		$rows  = isset( $_POST['p'] ) && is_array( $_POST['p'] ) ? wp_unslash( $_POST['p'] ) : array();
		$saved = 0;
		$held  = 0;
		foreach ( $rows as $id => $row ) {
			$id = absint( $id );
			if ( ! $id || ! is_array( $row ) || ! get_post_meta( $id, self::META, true ) || ! current_user_can( 'edit_product', $id ) ) {
				continue;
			}
			$product = wc_get_product( $id );
			if ( ! $product ) {
				continue;
			}
			$price = self::parse_price( $row['price'] ?? '' );
			$product->set_regular_price( null === $price ? '' : (string) $price );
			if ( isset( $row['opt'] ) && is_array( $row['opt'] ) ) {
				$opts = get_post_meta( $id, SCLT_Plugin::META_OPTIONS, true );
				if ( is_array( $opts ) && isset( $opts['fields'] ) ) {
					$fields = array_values( array_filter( array_map( array( 'SCLT_Product_Options', 'sanitize_field_row' ), self::apply_choice_prices( (array) $opts['fields'], $row['opt'] ) ) ) );
					update_post_meta( $id, SCLT_Plugin::META_OPTIONS, array( 'fields' => $fields ) );
				}
			}
			if ( ! empty( $row['publish'] ) && null !== $price ) {
				$product->set_status( 'publish' );
			} elseif ( ! empty( $row['publish'] ) ) {
				++$held;
			} elseif ( 'publish' === $product->get_status() ) {
				$product->set_status( 'draft' );
			}
			$product->save();
			++$saved;
		}
		wp_safe_redirect(
			self::url(
				array(
					'saved' => $saved,
					'held'  => $held,
				)
			)
		);
		exit;
	}
}
