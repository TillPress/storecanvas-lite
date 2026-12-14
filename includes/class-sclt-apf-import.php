<?php
/**
 * Import option fields from Advanced Product Fields for WooCommerce (by Studio Wombat).
 *
 * Reads APF's own saved data (global "wapf_product" field groups and fields saved on a
 * single product) and creates matching StoreCanvas Lite option groups as drafts, so the store can
 * check them before turning them on. APF does not need to be active and nothing in APF
 * is changed or deleted. Running it again skips what was already imported.
 *
 * @package StoreCanvasLite
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SCLT_APF_Import {

	const ACTION      = 'sclt_apf_import';
	const META_SOURCE = '_sclt_apf_source';

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_notices', array( $this, 'notice' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * APF field groups still to import: list of array( source_key, title, data, product_id ).
	 *
	 * @param bool $skip_done Leave out sources already imported.
	 * @return array
	 */
	public static function sources( $skip_done = true ) {
		global $wpdb;
		$out = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$posts = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title, post_type, post_parent FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_status NOT IN ('trash','auto-draft') AND p.post_type IN ('wapf_product','product') ORDER BY p.ID ASC LIMIT 500", '_wapf_fieldgroup' ) );
		$done  = $skip_done ? self::imported_keys() : array();
		foreach ( (array) $posts as $p ) {
			$raw  = get_post_meta( (int) $p->ID, '_wapf_fieldgroup', true );
			$data = self::unpack( $raw );
			if ( ! $data || empty( $data['fields'] ) ) {
				continue;
			}
			$key = ( 'product' === $p->post_type ? 'product:' : 'group:' ) . (int) $p->ID;
			if ( isset( $done[ $key ] ) ) {
				continue;
			}
			$title = 'product' === $p->post_type
				/* translators: %s: product name. */
				? sprintf( __( 'Imported from Advanced Product Fields: %s', 'storecanvas-lite' ), $p->post_title )
				: ( '' !== $p->post_title ? $p->post_title : __( 'Imported from Advanced Product Fields', 'storecanvas-lite' ) );
			$out[] = array( $key, $title, $data, 'product' === $p->post_type ? (int) $p->ID : 0 );
		}
		return $out;
	}

	/**
	 * Source keys already imported (option group meta).
	 *
	 * @return array<string,int>
	 */
	public static function imported_keys() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT m.post_id, m.meta_value FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_status <> 'trash'", self::META_SOURCE ) );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ (string) $r->meta_value ] = (int) $r->post_id;
		}
		return $out;
	}

	/**
	 * APF stores the group as a PHP array (serialized by WordPress). Never wake objects.
	 *
	 * @param mixed $raw Meta value.
	 * @return array|null
	 */
	public static function unpack( $raw ) {
		if ( is_string( $raw ) && is_serialized( $raw ) ) {
			$raw = @unserialize( trim( $raw ), array( 'allowed_classes' => false ) ); // phpcs:ignore
		}
		if ( $raw instanceof __PHP_Incomplete_Class ) {
			return null;
		}
		if ( is_object( $raw ) ) {
			$raw = json_decode( wp_json_encode( $raw ), true );
		}
		return is_array( $raw ) ? $raw : null;
	}

	/**
	 * Product ids an APF group was shown on (rules "Product is" only; APF free has no other
	 * product rules). Returns array( ids, note ).
	 *
	 * @param array $data APF group.
	 * @return array
	 */
	public static function product_ids( $data ) {
		$ids  = array();
		$note = '';
		foreach ( (array) ( $data['rule_groups'] ?? array() ) as $rg ) {
			foreach ( (array) ( $rg['rules'] ?? array() ) as $r ) {
				$cond = (string) ( $r['condition'] ?? '' );
				$val  = $r['value'] ?? array();
				$list = array();
				foreach ( (array) $val as $v ) {
					$list[] = is_array( $v ) ? absint( $v['id'] ?? 0 ) : absint( $v );
				}
				if ( 'product' === $cond || 'products' === $cond ) {
					$ids = array_merge( $ids, $list );
				} elseif ( '' !== $cond ) {
					$note = __( 'This group used display rules other than "Product is" (categories, tags, excluded products, logged-in users). Pick its products or categories by hand.', 'storecanvas-lite' );
				}
			}
		}
		return array( array_values( array_unique( array_filter( $ids ) ) ), $note );
	}

	/**
	 * Map one APF group to StoreCanvas Lite fields. Pure: no database access.
	 *
	 * @param array $data       APF group array.
	 * @param array $known_type StoreCanvas Lite field types (keys).
	 * @return array array( fields, notes )
	 */
	public static function map_group( $data, $known_types ) {
		$fields = array();
		$notes  = array();
		$type_map = array(
			'text'         => 'text',
			'textarea'     => 'textarea',
			'number'       => 'number',
			'email'        => 'email',
			'url'          => 'text',
			'select'       => 'select',
			'true-false'   => 'checkbox',
			'checkboxes'   => 'multi_select',
			'radio'        => 'radio',
			'file'         => 'file',
			'date'         => 'date',
			'image-swatch' => 'image_choice',
			'color-swatch' => 'color_swatch',
			'text-swatch'  => 'radio',
			'cards'        => 'radio',
			'content'      => 'heading',
			'd_content'    => 'heading',
			'section'      => 'heading',
		);
		// Ids first: conditions refer to other fields by APF id.
		$ids    = array();
		$labels = array(); // APF field id => array( slug => label ).
		foreach ( (array) ( $data['fields'] ?? array() ) as $f ) {
			$aid          = (string) ( $f['id'] ?? '' );
			$ids[ $aid ]  = self::field_id( $aid );
			$labels[ $aid ] = array();
			foreach ( (array) ( $f['options']['choices'] ?? array() ) as $c ) {
				if ( is_array( $c ) && isset( $c['slug'] ) ) {
					$labels[ $aid ][ (string) $c['slug'] ] = (string) ( $c['label'] ?? $c['slug'] );
				}
			}
		}
		foreach ( (array) ( $data['fields'] ?? array() ) as $f ) {
			if ( ! is_array( $f ) ) {
				continue;
			}
			$aid   = (string) ( $f['id'] ?? '' );
			$label = (string) ( $f['label'] ?? '' );
			$atype = (string) ( $f['type'] ?? 'text' );
			$name  = '' !== $label ? $label : $atype;
			if ( ! isset( $type_map[ $atype ] ) ) {
				/* translators: 1: field label, 2: APF field type. */
				$notes[] = sprintf( __( 'Skipped "%1$s": the "%2$s" field type has no match. Recreate it by hand.', 'storecanvas-lite' ), $name, $atype );
				continue;
			}
			$type = $type_map[ $atype ];
			if ( ! in_array( $type, $known_types, true ) ) {
				$type = 'color_swatch' === $type ? 'radio' : 'select';
			}
			$row = array(
				'id'         => $ids[ $aid ],
				'type'       => $type,
				'label'      => 'heading' === $type && '' === $label ? wp_strip_all_tags( (string) ( $f['options']['p_content'] ?? '' ) ) : $label,
				'required'   => ! empty( $f['required'] ) && 'false' !== $f['required'],
				'price_type' => 'none',
				'price'      => 0,
				'choices'    => array(),
			);
			$opts = (array) ( $f['options'] ?? array() );
			if ( 'number' === $type ) {
				if ( isset( $opts['minimum'] ) && '' !== $opts['minimum'] ) {
					$row['min'] = (float) $opts['minimum'];
				}
				if ( isset( $opts['maximum'] ) && '' !== $opts['maximum'] ) {
					$row['max'] = (float) $opts['maximum'];
				}
			} elseif ( isset( $opts['maxlength'] ) && '' !== $opts['maxlength'] && (int) $opts['maxlength'] > 0 ) {
				$row['max_chars'] = (int) $opts['maxlength'];
			} elseif ( isset( $opts['maximum'] ) && '' !== $opts['maximum'] && in_array( $type, array( 'text', 'textarea' ), true ) ) {
				$row['max_chars'] = (int) $opts['maximum'];
			}
			if ( isset( $opts['default'] ) && '' !== $opts['default'] && ! is_array( $opts['default'] ) ) {
				$row['default_value'] = (string) $opts['default'];
			}

			// Choices and per-choice prices.
			$defaults    = array();
			$priced      = false;
			$unsupported = false;
			foreach ( (array) ( $opts['choices'] ?? array() ) as $c ) {
				if ( ! is_array( $c ) ) {
					continue;
				}
				$clabel = (string) ( $c['label'] ?? ( $c['slug'] ?? '' ) );
				$choice = array(
					'value' => $clabel,
					'label' => $clabel,
				);
				if ( ! empty( $c['attachment'] ) ) {
					$choice['image_id'] = absint( $c['attachment'] );
				} elseif ( ! empty( $c['image'] ) && is_numeric( $c['image'] ) ) {
					$choice['image_id'] = absint( $c['image'] );
				}
				if ( ! empty( $c['color'] ) && preg_match( '/^#[0-9a-fA-F]{3,6}$/', (string) $c['color'] ) ) {
					$choice['color'] = (string) $c['color'];
				}
				$ptype = (string) ( $c['pricing_type'] ?? 'none' );
				$amt   = (float) ( $c['pricing_amount'] ?? 0 );
				if ( 'none' !== $ptype && '' !== $ptype ) {
					if ( 'fixed' === $ptype ) {
						$choice['price'] = $amt;
						$priced          = true;
					} else {
						$unsupported = true;
					}
				}
				if ( ! empty( $c['selected'] ) && 'false' !== $c['selected'] ) {
					$defaults[] = $clabel;
				}
				$row['choices'][] = $choice;
			}
			if ( $priced ) {
				$row['price_type'] = 'lookup';
			}
			if ( $unsupported ) {
				/* translators: %s: field label. */
				$notes[] = sprintf( __( '"%s": some choices had a percentage or quantity-based price. Only flat choice prices were copied; check the prices.', 'storecanvas-lite' ), $name );
			}
			if ( $defaults ) {
				$row['default_value'] = 'multi_select' === $type ? $defaults : $defaults[0];
			}

			// Field-level price (fields without priced choices).
			$p = (array) ( $f['pricing'] ?? array() );
			if ( ! $priced && ! empty( $p['enabled'] ) && 'false' !== $p['enabled'] ) {
				$pmap = array(
					'fixed'   => 'flat',
					'qt'      => 'qty',
					'percent' => 'percent',
					'char'    => 'per_char',
				);
				$pt   = (string) ( $p['type'] ?? 'fixed' );
				if ( isset( $pmap[ $pt ] ) ) {
					$row['price_type'] = $pmap[ $pt ];
					$row['price']      = (float) ( $p['amount'] ?? 0 );
				} else {
					/* translators: %s: field label. */
					$notes[] = sprintf( __( '"%s": its formula or value-based price has no match and was left free. Set the price by hand.', 'storecanvas-lite' ), $name );
				}
			}

			// Conditional logic: APF = OR of groups, each an AND of rules.
			$cgroups = array_values( array_filter( (array) ( $f['conditionals'] ?? array() ), 'is_array' ) );
			if ( $cgroups ) {
				$rules = array();
				$logic = 'and';
				if ( 1 === count( $cgroups ) ) {
					$src = (array) ( $cgroups[0]['rules'] ?? array() );
				} else {
					$single = true;
					$src    = array();
					foreach ( $cgroups as $g ) {
						$gr = (array) ( $g['rules'] ?? array() );
						if ( 1 !== count( $gr ) ) {
							$single = false;
						}
						$src = array_merge( $src, $gr );
					}
					$logic = 'or';
					if ( ! $single ) {
						$src = (array) ( $cgroups[0]['rules'] ?? array() );
						$logic = 'and';
						/* translators: %s: field label. */
						$notes[] = sprintf( __( '"%s": only the first of its "show this field when" rule sets was copied. Check its conditions.', 'storecanvas-lite' ), $name );
					}
				}
				foreach ( $src as $r ) {
					$rf = (string) ( $r['field'] ?? '' );
					if ( ! isset( $ids[ $rf ] ) ) {
						continue;
					}
					$rule = self::map_rule( (string) ( $r['condition'] ?? '' ), (string) ( $r['value'] ?? '' ), $labels[ $rf ] );
					if ( null === $rule ) {
						/* translators: %s: field label. */
						$notes[] = sprintf( __( '"%s": one condition could not be copied. Check its conditions.', 'storecanvas-lite' ), $name );
						continue;
					}
					$rule['field'] = $ids[ $rf ];
					$rules[]       = $rule;
				}
				if ( $rules ) {
					$row['conditions'] = array(
						'logic' => $logic,
						'rules' => $rules,
					);
				}
			}
			$fields[] = $row;
		}
		return array( $fields, $notes );
	}

	/**
	 * Stable StoreCanvas Lite field id from an APF id.
	 *
	 * @param string $aid APF id.
	 * @return string
	 */
	public static function field_id( $aid ) {
		$id = strtolower( preg_replace( '/[^a-zA-Z0-9_]/', '', (string) $aid ) );
		return '' === $id ? 'apf_' . substr( md5( (string) $aid ), 0, 8 ) : 'apf_' . $id;
	}

	/**
	 * One APF condition to a StoreCanvas Lite rule, or null when it has no match.
	 *
	 * @param string $cond   APF condition.
	 * @param string $value  APF value (a choice slug for choice fields).
	 * @param array  $labels slug => label for the target field.
	 * @return array|null
	 */
	public static function map_rule( $cond, $value, $labels ) {
		$ops = array(
			'=='         => 'is',
			'!='         => 'is_not',
			'empty'      => 'empty',
			'!empty'     => 'not_empty',
			'check'      => 'not_empty',
			'!check'     => 'empty',
			'gt'         => 'gt',
			'lt'         => 'lt',
			'==contains' => 'contains',
			'!=contains' => 'not_contains',
		);
		if ( ! isset( $ops[ $cond ] ) ) {
			return null;
		}
		if ( isset( $labels[ $value ] ) ) {
			$value = $labels[ $value ];
		}
		return array(
			'op'    => $ops[ $cond ],
			'value' => in_array( $ops[ $cond ], array( 'empty', 'not_empty' ), true ) ? '' : $value,
		);
	}

	/**
	 * Notice on the option groups list while there is something to import.
	 */
	public function notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'edit-' . SCLT_Plugin::CPT_OPTION_GROUP !== $screen->id || ! current_user_can( 'edit_products' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['sclt_apf_done'] ) ) {
			$n     = absint( $_GET['sclt_apf_done'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$notes = get_transient( 'sclt_apf_notes_' . get_current_user_id() );
			echo '<div class="notice notice-success"><p>';
			/* translators: %d: number of option groups. */
			echo esc_html( sprintf( _n( 'Imported %d option group from Advanced Product Fields as a draft.', 'Imported %d option groups from Advanced Product Fields as drafts.', $n, 'storecanvas-lite' ), $n ) ) . ' ';
			echo esc_html__( 'Open each one, check the fields and products, then publish it. Turn off Advanced Product Fields for those products at the same time so shoppers do not see the fields twice.', 'storecanvas-lite' );
			echo '</p>';
			if ( is_array( $notes ) && $notes ) {
				echo '<ul style="list-style:disc;margin-left:20px">';
				foreach ( array_slice( $notes, 0, 40 ) as $line ) {
					echo '<li>' . esc_html( (string) $line ) . '</li>';
				}
				echo '</ul>';
			}
			echo '</div>';
			delete_transient( 'sclt_apf_notes_' . get_current_user_id() );
			return;
		}
		$todo = self::sources();
		if ( ! $todo ) {
			return;
		}
		echo '<div class="notice notice-info"><p>';
		/* translators: %d: number of field groups. */
		echo esc_html( sprintf( _n( 'Found %d field group from Advanced Product Fields.', 'Found %d field groups from Advanced Product Fields.', count( $todo ), 'storecanvas-lite' ), count( $todo ) ) ) . ' ';
		echo esc_html__( 'Copy them into option groups here as drafts. Advanced Product Fields is not changed.', 'storecanvas-lite' );
		echo '</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		wp_nonce_field( self::ACTION );
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Import from Advanced Product Fields', 'storecanvas-lite' ) . '</button></p></form></div>';
	}

	public function handle() {
		if ( ! current_user_can( 'edit_products' ) ) {
			wp_die( esc_html__( 'Forbidden', 'storecanvas-lite' ) );
		}
		check_admin_referer( self::ACTION );
		$known = array_keys( SCLT_Product_Options::field_types() );
		$made  = 0;
		$notes = array();
		foreach ( self::sources() as $src ) {
			list( $key, $title, $data, $product_id ) = $src;
			list( $fields, $field_notes )            = self::map_group( $data, $known );
			if ( ! $fields ) {
				continue;
			}
			$clean = array();
			foreach ( $fields as $f ) {
				$clean[] = SCLT_Product_Options::sanitize_field_row( $f );
			}
			$post_id = wp_insert_post(
				array(
					'post_type'   => SCLT_Plugin::CPT_OPTION_GROUP,
					'post_status' => 'draft',
					'post_title'  => $title,
				),
				true
			);
			if ( is_wp_error( $post_id ) || ! $post_id ) {
				continue;
			}
			update_post_meta( $post_id, SCLT_Option_Groups::META_FIELDS, $clean );
			if ( $product_id ) {
				$ids  = array( $product_id );
				$note = '';
			} else {
				list( $ids, $note ) = self::product_ids( $data );
			}
			update_post_meta( $post_id, SCLT_Option_Groups::META_PRODUCTS, $ids );
			update_post_meta( $post_id, SCLT_Option_Groups::META_CATS, array() );
			update_post_meta( $post_id, self::META_SOURCE, $key );
			++$made;
			foreach ( array_merge( $note ? array( $note ) : array(), $field_notes ) as $n ) {
				$notes[] = $title . ': ' . $n;
			}
		}
		if ( method_exists( 'SCLT_Option_Groups', 'invalidate_cache' ) ) {
			SCLT_Option_Groups::invalidate_cache();
		}
		set_transient( 'sclt_apf_notes_' . get_current_user_id(), $notes, HOUR_IN_SECONDS );
		wp_safe_redirect( admin_url( 'edit.php?post_type=' . SCLT_Plugin::CPT_OPTION_GROUP . '&post_status=draft&sclt_apf_done=' . $made ) );
		exit;
	}
}
