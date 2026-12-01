<?php

/**
 * The dynamic-pricing-api functionality of the plugin.
 *
 * Bridges between the app and WCDPD (WooCommerce Dynamic Pricing & Discounts).
 * Supports simple adjustment and bulk pricing rules.
 * Rules appear in WooCommerce > PricePep (WCDPD) dashboard.
 *
 * @link       https://dukkanjo.com
 * @since      1.0.1
 *
 * @package    Dukkan_Plugin
 * @subpackage Dukkan_Plugin/api
 */

class Dukkan_Plugin_Dynamic_Pricing_API {

	/**
	 * The ID of this plugin.
	 */
	private $plugin_name;

	/**
	 * The version of this plugin.
	 */
	private $version;

	// --- Valid rule methods (method field) ---
	private static $VALID_METHODS = array( 'simple', 'bulk', 'bogo', 'bogo_repeat' );

	// --- Pricing methods for simple rules ---
	private static $SIMPLE_PRICING_METHODS = array(
		'discount__amount',
		'discount__percentage',
		'fee__amount',
		'fee__percentage',
		'fixed__price',
	);

	// --- Pricing methods for bulk quantity ranges ---
	// NOTE: fees are NOT valid for bulk. The 'fixed__price_per_range' is unique to bulk.
	private static $BULK_PRICING_METHODS = array(
		'discount__amount',
		'discount__percentage',
		'fixed__price',
		'fixed__price_per_range',
	);

	// --- Pricing methods for BOGO rules ---
	private static $BOGO_PRICING_METHODS = array(
		'discount__percentage',
		'discount__amount',
		'fixed__price',
	);

	// --- Quantity grouping modes for bulk/tiered ---
	private static $QUANTITIES_BASED_ON = array(
		'individual__product',
		'individual__variation',
		'individual__configuration',
		'cumulative__all',
		'cumulative__categories',
	);

	// --- Product/category list methods ---
	private static $LIST_METHODS = array( 'in_list', 'not_in_list' );

	// --- Condition type keys accepted by the API in the conditions array ---
	private static $CONDITION_TYPES = array( 'cart__quantity', 'cart__subtotal', 'cart__count', 'cart__coupons', 'time__date', 'time__weekdays', 'product__attributes', 'product__tags', 'product__variation', 'product__product', 'product__category' );

	// --- Date operators (time__date) and list operators (time__weekdays) ---
	private static $DATE_METHODS = array( 'from', 'to', 'specific_date' );

	// --- Method options for list_advanced conditions (attributes, tags) ---
	private static $LIST_ADVANCED_METHODS = array(
		'at_least_one',
		'all',
		'only',
		'none',
	);

	// --- Maps condition type to the field key WCDPD stores its value under ---
	private static $CONDITION_FIELD_MAP = array(
		'product__attributes' => 'product_attributes',
		'product__tags'       => 'product_tags',
		'product__variation'  => 'product_variations',
		'product__product'    => 'products',
		'product__category'   => 'product_categories',
	);

	// --- Numeric comparison operators for cart__quantity conditions ---
	private static $NUMERIC_METHODS = array(
		'at_least',
		'more_than',
		'not_more_than',
		'less_than',
	);

	// --- Method options for cart__coupons conditions ---
	private static $COUPON_METHODS = array(
		'at_least_one_any',
		'at_least_one',
		'all',
		'only',
		'none',
		'none_at_all',
	);

	// -------------------------------------------------------------------------
	// Constructor
	// -------------------------------------------------------------------------

	public function __construct( $plugin_name, $version ) {
		$this->plugin_name = $plugin_name;
		$this->version     = $version;
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	// -------------------------------------------------------------------------
	// Route Registration
	// -------------------------------------------------------------------------

	/**
	 * Only the store's own app or admins may read or change offers: the
	 * store's WooCommerce keys (sent by the app, like its other Dukkan routes)
	 * or a logged-in user who manages the shop. Before 1.0.80 these routes
	 * were open to anyone.
	 */
	public function can_read() {
		return function_exists( 'wc_rest_check_manager_permissions' ) && wc_rest_check_manager_permissions( 'settings', 'read' );
	}

	public function can_edit() {
		return function_exists( 'wc_rest_check_manager_permissions' ) && wc_rest_check_manager_permissions( 'settings', 'edit' );
	}

	public function register_routes() {

		register_rest_route( 'dukkan-dynamic-pricing/v1', '/rules', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_rules' ),
			'permission_callback' => array( $this, 'can_read' ),
		));

		register_rest_route( 'dukkan-dynamic-pricing/v1', '/rules', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'create_rule' ),
			'permission_callback' => array( $this, 'can_edit' ),
		));

		register_rest_route( 'dukkan-dynamic-pricing/v1', '/rules/(?P<uid>[a-zA-Z0-9_]+)', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_rule' ),
			'permission_callback' => array( $this, 'can_read' ),
		));

		register_rest_route( 'dukkan-dynamic-pricing/v1', '/rules/(?P<uid>[a-zA-Z0-9_]+)', array(
			'methods'             => 'PUT',
			'callback'            => array( $this, 'update_rule' ),
			'permission_callback' => array( $this, 'can_edit' ),
		));

		register_rest_route( 'dukkan-dynamic-pricing/v1', '/rules/(?P<uid>[a-zA-Z0-9_]+)', array(
			'methods'             => 'DELETE',
			'callback'            => array( $this, 'delete_rule' ),
			'permission_callback' => array( $this, 'can_edit' ),
		));

		register_rest_route( 'dukkan-dynamic-pricing/v1', '/products/search', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'search_products' ),
			'permission_callback' => array( $this, 'can_read' ),
		));

		register_rest_route( 'dukkan-dynamic-pricing/v1', '/status', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_status' ),
			'permission_callback' => array( $this, 'can_read' ),
		));
	}

	// =====================================================================
	// GET /status  —  Report whether the WCDPD (WooCommerce Dynamic Pricing
	// & Discounts) plugin is installed and active.
	// =====================================================================

	/** Percentage discounts above 100% would make prices negative: refuse them. @since 1.0.81 */
	private function check_percentages( $body ) {
		$pairs = array( array( $body['pricing_method'] ?? '', $body['pricing_value'] ?? null ), array( $body['bogo_pricing_method'] ?? '', $body['bogo_pricing_value'] ?? null ) );
		foreach ( (array) ( $body['quantity_ranges'] ?? array() ) as $qr ) {
			if ( is_array( $qr ) ) { $pairs[] = array( $qr['pricing_method'] ?? '', $qr['pricing_value'] ?? null ); }
		}
		foreach ( $pairs as $p ) {
			if ( false !== strpos( (string) $p[0], 'percentage' ) && is_numeric( $p[1] ) && (float) $p[1] > 100 && 0 === strpos( (string) $p[0], 'discount' ) ) {
				return new WP_Error( 'invalid_percentage', 'A percentage discount can be at most 100%.', array( 'status' => 400 ) );
			}
		}
		return null;
	}

	public function get_status( $request ) {
		$active = class_exists( 'RP_WCDPD_Settings' );
		return new WP_REST_Response(
			array(
				'wcdpd_active' => $active,
			),
			200
		);
	}

	// =====================================================================
	// GET /rules  —  List rules (supports ?method=simple|bulk filter)
	// =====================================================================

	public function get_rules( $request ) {
		$context = (string) $request->get_param( 'context' );
		$data    = array();
		if ( 'cart_discounts' !== $context ) {
			$data = array_map( array( $this, 'to_response' ), $this->load_rules( $request->get_param( 'method' ) ) );
		}
		// ?context=cart_discounts (only cart) or ?context=all (both). Default: product offers only (older apps).
		if ( in_array( $context, array( 'cart_discounts', 'all' ), true ) ) {
			$data = array_merge( $data, array_map( array( $this, 'cart_to_response' ), $this->load_all_rules( 'cart_discounts' ) ) );
		}
		return new WP_REST_Response( array_values( $data ), 200 );
	}

	// =====================================================================
	// GET /rules/{uid}
	// =====================================================================

	public function get_rule( $request ) {
		$uid  = $request->get_param( 'uid' );
		$rule = $this->find_rule( $uid );

		if ( ! $rule ) {
			$cart = $this->find_rule( $uid, 'cart_discounts' );
			if ( $cart ) {
				return new WP_REST_Response( $this->cart_to_response( $cart ), 200 );
			}
			return new WP_Error( 'rule_not_found', 'Rule not found.', array( 'status' => 404 ) );
		}

		return new WP_REST_Response( $this->to_response( $rule ), 200 );
	}

	// =====================================================================
	// POST /rules  —  Create a new rule (simple or bulk)
	// =====================================================================

	public function create_rule( $request ) {
		$body = $request->get_json_params() ?: $request->get_body_params();
		if ( 'cart_discounts' === ( $body['context'] ?? '' ) ) {
			return $this->create_cart_discount( $body );
		}
		$err = $this->check_percentages( $body );
		if ( $err ) return $err;

		$rule_method       = sanitize_text_field( $body['method'] ?? 'simple' );
		$product_uids      = $body['product_uids'] ?? null;
		$product_method    = sanitize_text_field( $body['product_method'] ?? 'in_list' );
		$cat_uids          = $body['product_category_uids'] ?? null;
		$cat_method        = sanitize_text_field( $body['product_category_method'] ?? 'in_list' );
		$conditions        = $body['conditions'] ?? null;
		$note              = sanitize_textarea_field( $body['note'] ?? '' );
		$public_note       = sanitize_textarea_field( $body['public_note'] ?? '' );

		// --- Validate method ---
		if ( ! in_array( $rule_method, self::$VALID_METHODS, true ) ) {
			return new WP_Error( 'invalid_method',
				'method must be one of: ' . implode( ', ', self::$VALID_METHODS ),
				array( 'status' => 400 ) );
		}

		// --- Common validation ---
		$has_products   = is_array( $product_uids ) && ! empty( $product_uids );
		$has_cats       = is_array( $cat_uids ) && ! empty( $cat_uids );
		$has_attributes = false;
		$has_tags       = false;
		$has_variations = false;
		if ( is_array( $conditions ) ) {
			foreach ( $conditions as $c ) {
				$t = $c['type'] ?? '';
				if ( 'product__attributes' === $t ) $has_attributes = true;
				if ( 'product__tags' === $t )       $has_tags       = true;
				if ( 'product__variation' === $t )  $has_variations  = true;
			}
		}
		if ( ! $has_products && ! $has_cats && ! $has_attributes && ! $has_tags && ! $has_variations ) {
			// For BOGO, also check for product__product / product__category in conditions
			$has_cond_product = false;
			$has_cond_cat     = false;
			if ( is_array( $conditions ) ) {
				foreach ( $conditions as $c ) {
					$t = $c['type'] ?? '';
					if ( 'product__product' === $t )  $has_cond_product = true;
					if ( 'product__category' === $t ) $has_cond_cat     = true;
				}
			}
			if ( ! $has_cond_product && ! $has_cond_cat ) {
				return new WP_Error( 'missing_filter',
					'At least one product filter is required: product_uids, product_category_uids, or a condition with product__product, product__category, product__attributes, product__tags, or product__variation.',
					array( 'status' => 400 ) );
			}
		}
		if ( ! in_array( $product_method, self::$LIST_METHODS, true ) ) {
			return new WP_Error( 'invalid_product_method',
				'product_method must be: ' . implode( ' or ', self::$LIST_METHODS ),
				array( 'status' => 400 ) );
		}
		if ( ! in_array( $cat_method, self::$LIST_METHODS, true ) ) {
			return new WP_Error( 'invalid_category_method',
				'product_category_method must be: ' . implode( ' or ', self::$LIST_METHODS ),
				array( 'status' => 400 ) );
		}

		// --- Build base rule ---
		$rule = array(
			'uid'         => 'rp_wcdpd_' . md5( uniqid( 'rule', true ) ),
			'exclusivity' => 'all',
			'note'        => $note,
			'public_note' => $public_note,
			'method'      => $rule_method,
			'conditions'  => array(),
		);
		if ( isset( $body['enabled'] ) && ! $body['enabled'] ) {
			$this->set_enabled( $rule, false );
		}

		// --- Method-specific fields ---
		if ( 'simple' === $rule_method ) {
			// SIMPLE: requires top-level pricing_method + pricing_value
			$pricing_method = sanitize_text_field( $body['pricing_method'] ?? '' );
			$pricing_value  = $body['pricing_value'] ?? null;

			if ( ! in_array( $pricing_method, self::$SIMPLE_PRICING_METHODS, true ) ) {
				return new WP_Error( 'invalid_pricing_method',
					'pricing_method must be one of: ' . implode( ', ', self::$SIMPLE_PRICING_METHODS ),
					array( 'status' => 400 ) );
			}
			if ( ! is_numeric( $pricing_value ) || $pricing_value < 0 ) {
				return new WP_Error( 'invalid_pricing_value',
					'pricing_value must be >= 0.', array( 'status' => 400 ) );
			}
			$rule['pricing_method'] = $pricing_method;
			$rule['pricing_value']  = (float) $pricing_value;

		} elseif ( in_array( $rule_method, array( 'bogo', 'bogo_repeat' ), true ) ) {
			// BOGO: requires quantities_based_on, purchase/receive quantities, bogo pricing
			$qty_based_on        = sanitize_text_field( $body['quantities_based_on'] ?? '' );
			$purchase_qty        = $body['bogo_purchase_quantity'] ?? null;
			$receive_qty         = $body['bogo_receive_quantity'] ?? null;
			$bogo_pricing_method = sanitize_text_field( $body['bogo_pricing_method'] ?? '' );
			$bogo_pricing_value  = $body['bogo_pricing_value'] ?? null;
			$bogo_product_conds  = $body['bogo_product_conditions'] ?? null;

			if ( ! in_array( $qty_based_on, self::$QUANTITIES_BASED_ON, true ) ) {
				return new WP_Error( 'invalid_quantities_based_on',
					'quantities_based_on must be one of: ' . implode( ', ', self::$QUANTITIES_BASED_ON ),
					array( 'status' => 400 ) );
			}
			if ( ! is_numeric( $purchase_qty ) || (int) $purchase_qty < 1 ) {
				return new WP_Error( 'invalid_bogo_purchase_quantity',
					'bogo_purchase_quantity must be an integer >= 1.', array( 'status' => 400 ) );
			}
			if ( ! is_numeric( $receive_qty ) || (int) $receive_qty < 1 ) {
				return new WP_Error( 'invalid_bogo_receive_quantity',
					'bogo_receive_quantity must be an integer >= 1.', array( 'status' => 400 ) );
			}
			if ( ! in_array( $bogo_pricing_method, self::$BOGO_PRICING_METHODS, true ) ) {
				return new WP_Error( 'invalid_bogo_pricing_method',
					'bogo_pricing_method must be one of: ' . implode( ', ', self::$BOGO_PRICING_METHODS ),
					array( 'status' => 400 ) );
			}
			if ( ! is_numeric( $bogo_pricing_value ) || $bogo_pricing_value < 0 ) {
				return new WP_Error( 'invalid_bogo_pricing_value',
					'bogo_pricing_value must be >= 0.', array( 'status' => 400 ) );
			}

			$rule['quantities_based_on']    = $qty_based_on;
			$rule['bogo_purchase_quantity'] = (int) $purchase_qty;
			$rule['bogo_receive_quantity']  = (int) $receive_qty;
			$rule['bogo_pricing_method']    = $bogo_pricing_method;
			$rule['bogo_pricing_value']     = (float) $bogo_pricing_value;

			// Validate and store bogo_product_conditions (optional for XX, required for XY)
			$rule['bogo_product_conditions'] = array();
			if ( is_array( $bogo_product_conds ) ) {
				foreach ( $bogo_product_conds as $i => $gc ) {
					$err = $this->validate_cart_condition( $gc, $i );
					if ( is_wp_error( $err ) ) return $err;
					$rule['bogo_product_conditions'][] = $this->build_cart_condition( $gc );
				}
			}

		} else {
			// BULK: requires quantities_based_on + quantity_ranges
			$qty_based_on    = sanitize_text_field( $body['quantities_based_on'] ?? '' );
			$quantity_ranges = $body['quantity_ranges'] ?? null;

			if ( ! in_array( $qty_based_on, self::$QUANTITIES_BASED_ON, true ) ) {
				return new WP_Error( 'invalid_quantities_based_on',
					'quantities_based_on must be one of: ' . implode( ', ', self::$QUANTITIES_BASED_ON ),
					array( 'status' => 400 ) );
			}
			if ( ! is_array( $quantity_ranges ) || empty( $quantity_ranges ) ) {
				return new WP_Error( 'missing_quantity_ranges',
					'quantity_ranges must be a non-empty array.', array( 'status' => 400 ) );
			}

			$validated_ranges = array();
			foreach ( $quantity_ranges as $i => $qr ) {
				$err = $this->validate_quantity_range( $qr, $i );
				if ( is_wp_error( $err ) ) return $err;
				$validated_ranges[] = $this->build_quantity_range( $qr );
			}
			$rule['quantities_based_on'] = $qty_based_on;
			$rule['quantity_ranges']     = $validated_ranges;
		}

		// --- Build conditions (shared) ---
		// Product condition
		if ( $has_products ) {
			$validated = array();
			foreach ( $product_uids as $pid ) {
				$product = wc_get_product( $pid );
				if ( ! $product ) {
					return new WP_Error( 'invalid_product',
						"Product ID $pid does not exist.", array( 'status' => 400 ) );
				}
				$validated[] = (string) $pid;
			}
			$rule['conditions'][] = array(
				'uid'           => 'rp_wcdpd_' . md5( uniqid( 'cond', true ) ),
				'type'          => 'product__product',
				'method_option' => $product_method,
				'products'      => $validated,
			);
		}
		// Category condition
		if ( $has_cats ) {
			$validated = array();
			foreach ( $cat_uids as $cid ) {
				$term = get_term( $cid, 'product_cat' );
				if ( ! $term || is_wp_error( $term ) ) {
					return new WP_Error( 'invalid_category',
						"Category ID $cid does not exist.", array( 'status' => 400 ) );
				}
				$validated[] = (string) $cid;
			}
			$rule['conditions'][] = array(
				'uid'                => 'rp_wcdpd_' . md5( uniqid( 'cond', true ) ),
				'type'               => 'product__category',
				'method_option'      => $cat_method,
				'product_categories' => $validated,
			);
		}
		// Cart conditions
		if ( is_array( $conditions ) ) {
			foreach ( $conditions as $i => $c ) {
				$err = $this->validate_cart_condition( $c, $i );
				if ( is_wp_error( $err ) ) return $err;
				$rule['conditions'][] = $this->build_cart_condition( $c );
			}
		}

		$this->append_rule( $rule );
		return new WP_REST_Response( $this->to_response( $rule ), 201 );
	}

	// =====================================================================
	// PUT /rules/{uid}  —  Update an existing rule
	// =====================================================================

	public function update_rule( $request ) {
		$uid = $request->get_param( 'uid' );
		$old = $this->find_rule( $uid );
		$body = $request->get_json_params() ?: $request->get_body_params();
		if ( ! $old ) {
			$cart = $this->find_rule( $uid, 'cart_discounts' );
			if ( $cart ) {
				return $this->update_cart_discount( $cart, (array) $body );
			}
			return new WP_Error( 'rule_not_found', 'Rule not found.', array( 'status' => 404 ) );
		}
		$err = $this->check_percentages( (array) $body );
		if ( $err ) return $err;
		if ( isset( $body['enabled'] ) ) {
			$this->set_enabled( $old, (bool) $body['enabled'] );
		}

		$is_simple   = ( $old['method'] ?? 'simple' ) === 'simple';

		if ( empty( $body ) ) {
			return new WP_Error( 'empty_body', 'Request body is required.', array( 'status' => 400 ) );
		}

		// --- Note / public_note ---
		if ( isset( $body['note'] ) ) {
			$old['note'] = sanitize_textarea_field( $body['note'] );
		}
		if ( isset( $body['public_note'] ) ) {
			$old['public_note'] = sanitize_textarea_field( $body['public_note'] );
		}

		// --- Simple: pricing_method / pricing_value ---
		if ( $is_simple && isset( $body['pricing_method'] ) ) {
			$pm = sanitize_text_field( $body['pricing_method'] );
			if ( ! in_array( $pm, self::$SIMPLE_PRICING_METHODS, true ) ) {
				return new WP_Error( 'invalid_pricing_method',
					'pricing_method must be one of: ' . implode( ', ', self::$SIMPLE_PRICING_METHODS ),
					array( 'status' => 400 ) );
			}
			$old['pricing_method'] = $pm;
		}
		if ( $is_simple && isset( $body['pricing_value'] ) ) {
			if ( ! is_numeric( $body['pricing_value'] ) || $body['pricing_value'] < 0 ) {
				return new WP_Error( 'invalid_pricing_value', 'pricing_value must be >= 0.',
					array( 'status' => 400 ) );
			}
			$old['pricing_value'] = (float) $body['pricing_value'];
		}

		// --- Bulk: quantities_based_on ---
		if ( ! $is_simple && isset( $body['quantities_based_on'] ) ) {
			$qbo = sanitize_text_field( $body['quantities_based_on'] );
			if ( ! in_array( $qbo, self::$QUANTITIES_BASED_ON, true ) ) {
				return new WP_Error( 'invalid_quantities_based_on',
					'quantities_based_on must be one of: ' . implode( ', ', self::$QUANTITIES_BASED_ON ),
					array( 'status' => 400 ) );
			}
			$old['quantities_based_on'] = $qbo;
		}

		// --- Bulk: quantity_ranges (bulk only, not BOGO) ---
		if ( ! $is_simple && ! in_array( $old['method'] ?? '', array( 'bogo', 'bogo_repeat' ), true ) && isset( $body['quantity_ranges'] ) ) {
			$qr = $body['quantity_ranges'];
			if ( ! is_array( $qr ) || empty( $qr ) ) {
				return new WP_Error( 'missing_quantity_ranges',
					'quantity_ranges must be a non-empty array.', array( 'status' => 400 ) );
			}
			$validated = array();
			foreach ( $qr as $i => $r ) {
				$err = $this->validate_quantity_range( $r, $i );
				if ( is_wp_error( $err ) ) return $err;
				$validated[] = $this->build_quantity_range( $r );
			}
			$old['quantity_ranges'] = $validated;
		}

		// --- BOGO: bogo_purchase_quantity / bogo_receive_quantity ---
		if ( in_array( $old['method'] ?? '', array( 'bogo', 'bogo_repeat' ), true ) ) {
			if ( isset( $body['bogo_purchase_quantity'] ) ) {
				$pq = $body['bogo_purchase_quantity'];
				if ( ! is_numeric( $pq ) || (int) $pq < 1 ) {
					return new WP_Error( 'invalid_bogo_purchase_quantity',
						'bogo_purchase_quantity must be an integer >= 1.', array( 'status' => 400 ) );
				}
				$old['bogo_purchase_quantity'] = (int) $pq;
			}
			if ( isset( $body['bogo_receive_quantity'] ) ) {
				$rq = $body['bogo_receive_quantity'];
				if ( ! is_numeric( $rq ) || (int) $rq < 1 ) {
					return new WP_Error( 'invalid_bogo_receive_quantity',
						'bogo_receive_quantity must be an integer >= 1.', array( 'status' => 400 ) );
				}
				$old['bogo_receive_quantity'] = (int) $rq;
			}
			if ( isset( $body['bogo_pricing_method'] ) ) {
				$bpm = sanitize_text_field( $body['bogo_pricing_method'] );
				if ( ! in_array( $bpm, self::$BOGO_PRICING_METHODS, true ) ) {
					return new WP_Error( 'invalid_bogo_pricing_method',
						'bogo_pricing_method must be one of: ' . implode( ', ', self::$BOGO_PRICING_METHODS ),
						array( 'status' => 400 ) );
				}
				$old['bogo_pricing_method'] = $bpm;
			}
			if ( isset( $body['bogo_pricing_value'] ) ) {
				$bpv = $body['bogo_pricing_value'];
				if ( ! is_numeric( $bpv ) || $bpv < 0 ) {
					return new WP_Error( 'invalid_bogo_pricing_value',
						'bogo_pricing_value must be >= 0.', array( 'status' => 400 ) );
				}
				$old['bogo_pricing_value'] = (float) $bpv;
			}
			// bogo_product_conditions
			if ( isset( $body['bogo_product_conditions'] ) ) {
				$bgc = $body['bogo_product_conditions'];
				if ( ! is_array( $bgc ) ) {
					return new WP_Error( 'invalid_bogo_product_conditions',
						'bogo_product_conditions must be an array.', array( 'status' => 400 ) );
				}
				$validated = array();
				foreach ( $bgc as $i => $gc ) {
					$err = $this->validate_cart_condition( $gc, $i );
					if ( is_wp_error( $err ) ) return $err;
					$validated[] = $this->build_cart_condition( $gc );
				}
				$old['bogo_product_conditions'] = $validated;
			}
		}

		// --- Conditions (shared) ---
		$update_products   = isset( $body['product_uids'] );
		$update_categories = isset( $body['product_category_uids'] );
		$update_cart_cond  = isset( $body['conditions'] );
		$new_conditions    = array();

		if ( $update_products ) {
			$pids = $body['product_uids'];
			if ( ! is_array( $pids ) || empty( $pids ) ) {
				return new WP_Error( 'invalid_product_uids',
					'product_uids must be a non-empty array.', array( 'status' => 400 ) );
			}
			$pm = isset( $body['product_method'] )
				? sanitize_text_field( $body['product_method'] ) : null;
			if ( $pm && ! in_array( $pm, self::$LIST_METHODS, true ) ) {
				return new WP_Error( 'invalid_product_method',
					'product_method must be: ' . implode( ' or ', self::$LIST_METHODS ),
					array( 'status' => 400 ) );
			}
			if ( ! $pm ) {
				foreach ( $old['conditions'] as $oc ) {
					if ( 'product__product' === ( $oc['type'] ?? '' ) ) {
						$pm = $oc['method_option']; break;
					}
				}
				$pm = $pm ?: 'in_list';
			}
			foreach ( $pids as $pid ) {
				if ( ! wc_get_product( $pid ) ) {
					return new WP_Error( 'invalid_product',
						"Product ID $pid does not exist.", array( 'status' => 400 ) );
				}
			}
			$new_conditions[] = array(
				'uid'           => 'rp_wcdpd_' . md5( uniqid( 'cond', true ) ),
				'type'          => 'product__product',
				'method_option' => $pm,
				'products'      => array_map( 'strval', $pids ),
			);
		} elseif ( empty( $body['replace_targets'] ) ) {
			$new_pm = isset( $body['product_method'] ) ? sanitize_text_field( $body['product_method'] ) : null;
			foreach ( $old['conditions'] as $oc ) {
				if ( 'product__product' === ( $oc['type'] ?? '' ) ) {
					if ( $new_pm ) $oc['method_option'] = $new_pm;
					$new_conditions[] = $oc;
				}
			}
		}

		if ( $update_categories ) {
			$cids = $body['product_category_uids'];
			if ( ! is_array( $cids ) || empty( $cids ) ) {
				return new WP_Error( 'invalid_category_uids',
					'product_category_uids must be a non-empty array.', array( 'status' => 400 ) );
			}
			$cm = isset( $body['product_category_method'] )
				? sanitize_text_field( $body['product_category_method'] ) : null;
			if ( $cm && ! in_array( $cm, self::$LIST_METHODS, true ) ) {
				return new WP_Error( 'invalid_category_method',
					'product_category_method must be: ' . implode( ' or ', self::$LIST_METHODS ),
					array( 'status' => 400 ) );
			}
			if ( ! $cm ) {
				foreach ( $old['conditions'] as $oc ) {
					if ( 'product__category' === ( $oc['type'] ?? '' ) ) {
						$cm = $oc['method_option']; break;
					}
				}
				$cm = $cm ?: 'in_list';
			}
			foreach ( $cids as $cid ) {
				$term = get_term( $cid, 'product_cat' );
				if ( ! $term || is_wp_error( $term ) ) {
					return new WP_Error( 'invalid_category',
						"Category ID $cid does not exist.", array( 'status' => 400 ) );
				}
			}
			$new_conditions[] = array(
				'uid'                => 'rp_wcdpd_' . md5( uniqid( 'cond', true ) ),
				'type'               => 'product__category',
				'method_option'      => $cm,
				'product_categories' => array_map( 'strval', $cids ),
			);
		} elseif ( empty( $body['replace_targets'] ) ) {
			$new_cm = isset( $body['product_category_method'] ) ? sanitize_text_field( $body['product_category_method'] ) : null;
			foreach ( $old['conditions'] as $oc ) {
				if ( 'product__category' === ( $oc['type'] ?? '' ) ) {
					if ( $new_cm ) $oc['method_option'] = $new_cm;
					$new_conditions[] = $oc;
				}
			}
		}

		if ( $update_cart_cond ) {
			if ( ! is_array( $body['conditions'] ) ) {
				return new WP_Error( 'invalid_conditions',
					'conditions must be an array.', array( 'status' => 400 ) );
			}
			foreach ( $body['conditions'] as $i => $c ) {
				$err = $this->validate_cart_condition( $c, $i );
				if ( is_wp_error( $err ) ) return $err;
				$new_conditions[] = $this->build_cart_condition( $c );
			}
			// Conditions the app can't show (set in wp-admin, e.g. customer role)
			// are kept, so saving from the app never removes them.
			foreach ( $old['conditions'] as $oc ) {
				if ( ! in_array( $oc['type'] ?? '', self::$CONDITION_TYPES, true ) ) {
					$new_conditions[] = $oc;
				}
			}
		} else {
			foreach ( $old['conditions'] as $oc ) {
				$t = $oc['type'] ?? '';
				if ( 'product__product' !== $t && 'product__category' !== $t ) {
					$new_conditions[] = $oc;
				}
			}
		}

		$old['conditions'] = $new_conditions;
		$this->replace_rule( $uid, $old );

		return new WP_REST_Response( $this->to_response( $old ), 200 );
	}

	// =====================================================================
	// DELETE /rules/{uid}
	// =====================================================================

	public function delete_rule( $request ) {
		$uid   = $request->get_param( 'uid' );
		$all   = $this->load_all_rules();
		$index = null;

		foreach ( $all as $i => $r ) {
			if ( ( $r['uid'] ?? '' ) === $uid ) {
				$index = $i; break;
			}
		}

		if ( null === $index ) {
			$cart = $this->load_all_rules( 'cart_discounts' );
			foreach ( $cart as $i => $r ) {
				if ( ( $r['uid'] ?? '' ) === $uid ) {
					unset( $cart[ $i ] );
					$this->save_all_rules( $cart, 'cart_discounts' );
					return new WP_REST_Response( array( 'deleted' => true, 'uid' => $uid ), 200 );
				}
			}
			return new WP_Error( 'rule_not_found', 'Rule not found.', array( 'status' => 404 ) );
		}

		unset( $all[ $index ] );
		$this->save_all_rules( array_values( $all ) );

		return new WP_REST_Response( array( 'deleted' => true, 'uid' => $uid ), 200 );
	}

	// =====================================================================
	// CART DISCOUNTS (context = cart_discounts) @since 1.0.81
	// A discount on the whole order, e.g. "10% off orders over 50".
	// =====================================================================

	private static $CART_PRICING_METHODS = array( 'discount__percentage', 'discount__amount' );
	private static $CART_CONDITION_TYPES = array( 'cart__quantity', 'cart__subtotal', 'cart__count', 'cart__coupons', 'time__date', 'time__weekdays' );

	/** Checks and builds cart-discount conditions; returns array or WP_Error. */
	private function cart_conditions_from( $list ) {
		if ( ! is_array( $list ) ) {
			return new WP_Error( 'invalid_conditions', 'conditions must be an array.', array( 'status' => 400 ) );
		}
		$out = array();
		foreach ( $list as $i => $c ) {
			$type = ( $c['type'] ?? '' ) === 'cart__item_count' ? 'cart__count' : ( $c['type'] ?? '' );
			if ( ! in_array( $type, self::$CART_CONDITION_TYPES, true ) ) {
				return new WP_Error( 'invalid_condition_type', 'Condition #' . ( $i + 1 ) . ': cart discounts can use: ' . implode( ', ', self::$CART_CONDITION_TYPES ), array( 'status' => 400 ) );
			}
			$err = $this->validate_cart_condition( $c, $i );
			if ( is_wp_error( $err ) ) return $err;
			$out[] = $this->build_cart_condition( $c );
		}
		return $out;
	}

	private function check_cart_pricing( $pm, $pv ) {
		if ( ! in_array( $pm, self::$CART_PRICING_METHODS, true ) ) {
			return new WP_Error( 'invalid_pricing_method', 'pricing_method must be one of: ' . implode( ', ', self::$CART_PRICING_METHODS ), array( 'status' => 400 ) );
		}
		if ( ! is_numeric( $pv ) || $pv <= 0 ) {
			return new WP_Error( 'invalid_pricing_value', 'pricing_value must be more than 0.', array( 'status' => 400 ) );
		}
		if ( 'discount__percentage' === $pm && $pv > 100 ) {
			return new WP_Error( 'invalid_percentage', 'A percentage discount can be at most 100%.', array( 'status' => 400 ) );
		}
		return null;
	}

	private function create_cart_discount( $body ) {
		$title = sanitize_text_field( (string) ( $body['title'] ?? '' ) );
		if ( '' === $title ) {
			return new WP_Error( 'missing_title', 'title is required: customers see it at checkout, e.g. "10% off orders over 50".', array( 'status' => 400 ) );
		}
		$pm  = sanitize_text_field( (string) ( $body['pricing_method'] ?? '' ) );
		$pv  = $body['pricing_value'] ?? null;
		$err = $this->check_cart_pricing( $pm, $pv );
		if ( $err ) return $err;
		$conds = $this->cart_conditions_from( $body['conditions'] ?? array() );
		if ( is_wp_error( $conds ) ) return $conds;

		$rule = array(
			'uid'            => 'rp_wcdpd_' . md5( uniqid( 'rule', true ) ),
			'exclusivity'    => 'all',
			'title'          => $title,
			'note'           => sanitize_textarea_field( (string) ( $body['note'] ?? '' ) ),
			'public_note'    => sanitize_textarea_field( (string) ( $body['public_note'] ?? '' ) ),
			'method'         => 'simple',
			'pricing_method' => $pm,
			'pricing_value'  => (float) $pv,
			'conditions'     => $conds,
		);
		if ( isset( $body['enabled'] ) && ! $body['enabled'] ) {
			$this->set_enabled( $rule, false );
		}
		$this->append_rule( $rule, 'cart_discounts' );
		return new WP_REST_Response( $this->cart_to_response( $rule ), 201 );
	}

	private function update_cart_discount( $old, $body ) {
		if ( empty( $body ) ) {
			return new WP_Error( 'empty_body', 'Request body is required.', array( 'status' => 400 ) );
		}
		if ( isset( $body['title'] ) ) {
			$t = sanitize_text_field( (string) $body['title'] );
			if ( '' === $t ) {
				return new WP_Error( 'missing_title', 'title cannot be empty.', array( 'status' => 400 ) );
			}
			$old['title'] = $t;
		}
		foreach ( array( 'note', 'public_note' ) as $k ) {
			if ( isset( $body[ $k ] ) ) { $old[ $k ] = sanitize_textarea_field( (string) $body[ $k ] ); }
		}
		if ( isset( $body['pricing_method'] ) || isset( $body['pricing_value'] ) ) {
			$pm  = sanitize_text_field( (string) ( $body['pricing_method'] ?? $old['pricing_method'] ?? '' ) );
			$pv  = $body['pricing_value'] ?? ( $old['pricing_value'] ?? null );
			$err = $this->check_cart_pricing( $pm, $pv );
			if ( $err ) return $err;
			$old['pricing_method'] = $pm;
			$old['pricing_value']  = (float) $pv;
		}
		if ( isset( $body['conditions'] ) ) {
			$conds = $this->cart_conditions_from( $body['conditions'] );
			if ( is_wp_error( $conds ) ) return $conds;
			// Keep conditions set in wp-admin that the app can't show.
			foreach ( (array) ( $old['conditions'] ?? array() ) as $oc ) {
				if ( ! in_array( $oc['type'] ?? '', self::$CART_CONDITION_TYPES, true ) ) {
					$conds[] = $oc;
				}
			}
			$old['conditions'] = $conds;
		}
		if ( isset( $body['enabled'] ) ) {
			$this->set_enabled( $old, (bool) $body['enabled'] );
		}
		$this->replace_rule( $old['uid'], $old, 'cart_discounts' );
		return new WP_REST_Response( $this->cart_to_response( $old ), 200 );
	}

	private function cart_to_response( $rule ) {
		$conds = array();
		foreach ( (array) ( $rule['conditions'] ?? array() ) as $c ) {
			$r = $this->condition_to_response( $c );
			if ( $r ) { $conds[] = $r; }
		}
		return array(
			'uid'            => $rule['uid'] ?? '',
			'context'        => 'cart_discounts',
			'enabled'        => 'disabled' !== ( $rule['exclusivity'] ?? 'all' ),
			'method'         => 'cart_discount',
			'title'          => $rule['title'] ?? '',
			'note'           => $rule['note'] ?? '',
			'public_note'    => $rule['public_note'] ?? '',
			'pricing_method' => $rule['pricing_method'] ?? '',
			'pricing_value'  => isset( $rule['pricing_value'] ) ? (float) $rule['pricing_value'] : 0,
			'conditions'     => $conds,
		);
	}

	// =====================================================================
	// GET /products/search
	// =====================================================================

	public function search_products( $request ) {
		$search   = $request->get_param( 'search' ) ?: '';
		$per_page = max( 1, min( 100, (int) ( $request->get_param( 'per_page' ) ?: 10 ) ) );

		$args = array(
			'limit'   => $per_page,
			'status'  => 'publish',
			'orderby' => 'title',
			'order'   => 'ASC',
		);
		if ( $search ) {
			$args['s'] = $search;
		}

		$results = array();
		foreach ( wc_get_products( $args ) as $p ) {
			$results[] = array(
				'id'    => $p->get_id(),
				'name'  => $p->get_name(),
				'sku'   => $p->get_sku(),
				'price' => $p->get_price(),
				'type'  => $p->get_type(),
			);
		}

		return new WP_REST_Response( $results, 200 );
	}

	// =====================================================================
	// RESPONSE FORMATTING
	// =====================================================================

	private function to_response( $rule ) {
		$pids    = array();
		$pmethod = 'in_list';
		$cids    = array();
		$cmethod = 'in_list';
		$conds   = array();

		foreach ( ( $rule['conditions'] ?? array() ) as $c ) {
			$t = $c['type'] ?? '';
			// The first product / category list is the top-level one; any more come back as conditions.
			if ( 'product__product' === $t && ! $pids ) {
				$pids    = array_map( 'intval', $c['products'] ?? array() );
				$pmethod = $c['method_option'] ?? 'in_list';
			} elseif ( 'product__product' === $t ) {
				$conds[] = array( 'type' => $t, 'method_option' => $c['method_option'] ?? 'in_list', 'products' => array_map( 'intval', $c['products'] ?? array() ) );
			} elseif ( 'product__category' === $t && ! $cids ) {
				$cids    = array_map( 'intval', $c['product_categories'] ?? array() );
				$cmethod = $c['method_option'] ?? 'in_list';
			} elseif ( 'product__category' === $t ) {
				$conds[] = array( 'type' => $t, 'method_option' => $c['method_option'] ?? 'in_list', 'product_categories' => array_map( 'intval', $c['product_categories'] ?? array() ) );
			} elseif ( 'cart__quantity' === $t ) {
				$conds[] = array(
					'type'          => $t,
					'method_option' => $c['method_option'] ?? '',
					'value'         => isset( $c['decimal'] ) ? (float) $c['decimal'] : 0,
				);
			} elseif ( 'cart__coupons' === $t ) {
				$conds[] = array(
					'type'          => $t,
					'method_option' => $c['method_option'] ?? '',
					'coupons'       => self::coupon_codes( $c['coupons'] ?? array() ),
				);
			} elseif ( 'cart__subtotal' === $t ) {
				$conds[] = array( 'type' => $t, 'method_option' => $c['method_option'] ?? '', 'value' => isset( $c['decimal'] ) ? (float) $c['decimal'] : 0 );
			} elseif ( 'cart__count' === $t ) {
				$conds[] = array( 'type' => $t, 'method_option' => $c['method_option'] ?? '', 'value' => isset( $c['number'] ) ? (int) $c['number'] : 0 );
			} elseif ( 'time__date' === $t ) {
				$conds[] = array( 'type' => $t, 'method_option' => $c['method_option'] ?? '', 'date' => (string) ( $c['date'] ?? '' ) );
			} elseif ( 'time__weekdays' === $t ) {
				$conds[] = array( 'type' => $t, 'method_option' => $c['method_option'] ?? '', 'weekdays' => array_map( 'strval', (array) ( $c['weekdays'] ?? array() ) ) );
			} elseif ( 'product__attributes' === $t ) {
				$conds[] = array(
					'type'               => $t,
					'method_option'      => $c['method_option'] ?? '',
					'product_attributes' => isset( $c['product_attributes'] ) ? array_map( 'intval', $c['product_attributes'] ) : array(),
				);
			} elseif ( 'product__tags' === $t ) {
				$conds[] = array(
					'type'          => $t,
					'method_option' => $c['method_option'] ?? '',
					'product_tags'  => isset( $c['product_tags'] ) ? array_map( 'intval', $c['product_tags'] ) : array(),
				);
			} elseif ( 'product__variation' === $t ) {
				$conds[] = array(
					'type'                => $t,
					'method_option'       => $c['method_option'] ?? '',
					'product_variations'  => isset( $c['product_variations'] ) ? array_map( 'intval', $c['product_variations'] ) : array(),
				);
			}
		}

		$method = $rule['method'] ?? 'simple';
		$resp   = array(
			'uid'                     => $rule['uid'],
			'context'                 => 'product_pricing',
			'enabled'                 => 'disabled' !== ( $rule['exclusivity'] ?? 'all' ),
			'method'                  => $method,
			'note'                    => $rule['note'] ?? '',
			'public_note'             => $rule['public_note'] ?? '',
			'product_uids'            => $pids,
			'product_method'          => $pmethod,
			'product_category_uids'   => $cids,
			'product_category_method' => $cmethod,
			'conditions'              => $conds,
		);

		if ( 'simple' === $method ) {
			$resp['pricing_method'] = $rule['pricing_method'] ?? '';
			$resp['pricing_value']  = (float) ( $rule['pricing_value'] ?? 0 );
		} elseif ( in_array( $method, array( 'bogo', 'bogo_repeat' ), true ) ) {
			// BOGO fields
			$resp['quantities_based_on']    = $rule['quantities_based_on'] ?? '';
			$resp['bogo_purchase_quantity'] = (int) ( $rule['bogo_purchase_quantity'] ?? 0 );
			$resp['bogo_receive_quantity']  = (int) ( $rule['bogo_receive_quantity'] ?? 0 );
			$resp['bogo_pricing_method']    = $rule['bogo_pricing_method'] ?? '';
			$resp['bogo_pricing_value']     = (float) ( $rule['bogo_pricing_value'] ?? 0 );
			// Format bogo_product_conditions
			$bogo_conds = array();
			foreach ( ( $rule['bogo_product_conditions'] ?? array() ) as $bc ) {
				$bogo_conds[] = $this->condition_to_response( $bc );
			}
			$resp['bogo_product_conditions'] = $bogo_conds;
		} else {
			// Bulk — no top-level pricing; instead return quantities config + ranges
			$resp['quantities_based_on'] = $rule['quantities_based_on'] ?? '';
			$ranges = array();
			foreach ( ( $rule['quantity_ranges'] ?? array() ) as $qr ) {
				$ranges[] = array(
					'from'            => (int) ( $qr['from'] ?? 0 ),
					'to'              => isset( $qr['to'] ) ? ( $qr['to'] === null ? null : (int) $qr['to'] ) : null,
					'pricing_method'  => $qr['pricing_method'] ?? '',
					'pricing_value'   => (float) ( $qr['pricing_value'] ?? 0 ),
				);
			}
			$resp['quantity_ranges'] = $ranges;
		}

		return $resp;
	}

	// =====================================================================
	// SINGLE CONDITION TO RESPONSE HELPER
	// =====================================================================

	private function condition_to_response( $c ) {
		$t = $c['type'] ?? '';
		if ( 'cart__quantity' === $t ) {
			return array(
				'type'          => $t,
				'method_option' => $c['method_option'] ?? '',
				'value'         => isset( $c['decimal'] ) ? (float) $c['decimal'] : 0,
			);
		} elseif ( 'cart__coupons' === $t ) {
			return array(
				'type'          => $t,
				'method_option' => $c['method_option'] ?? '',
				'coupons'       => self::coupon_codes( $c['coupons'] ?? array() ),
			);
		} elseif ( 'cart__subtotal' === $t ) {
			return array( 'type' => $t, 'method_option' => $c['method_option'] ?? '', 'value' => isset( $c['decimal'] ) ? (float) $c['decimal'] : 0 );
		} elseif ( 'cart__count' === $t ) {
			return array( 'type' => $t, 'method_option' => $c['method_option'] ?? '', 'value' => isset( $c['number'] ) ? (int) $c['number'] : 0 );
		} elseif ( 'time__date' === $t ) {
			return array( 'type' => $t, 'method_option' => $c['method_option'] ?? '', 'date' => (string) ( $c['date'] ?? '' ) );
		} elseif ( 'time__weekdays' === $t ) {
			return array( 'type' => $t, 'method_option' => $c['method_option'] ?? '', 'weekdays' => array_map( 'strval', (array) ( $c['weekdays'] ?? array() ) ) );
		} elseif ( 'product__attributes' === $t ) {
			return array(
				'type'               => $t,
				'method_option'      => $c['method_option'] ?? '',
				'product_attributes' => isset( $c['product_attributes'] ) ? array_map( 'intval', $c['product_attributes'] ) : array(),
			);
		} elseif ( 'product__tags' === $t ) {
			return array(
				'type'          => $t,
				'method_option' => $c['method_option'] ?? '',
				'product_tags'  => isset( $c['product_tags'] ) ? array_map( 'intval', $c['product_tags'] ) : array(),
			);
		} elseif ( 'product__variation' === $t ) {
			return array(
				'type'                => $t,
				'method_option'       => $c['method_option'] ?? '',
				'product_variations'  => isset( $c['product_variations'] ) ? array_map( 'intval', $c['product_variations'] ) : array(),
			);
		} elseif ( 'product__product' === $t ) {
			return array(
				'type'          => $t,
				'method_option' => $c['method_option'] ?? '',
				'products'      => isset( $c['products'] ) ? array_map( 'intval', $c['products'] ) : array(),
			);
		} elseif ( 'product__category' === $t ) {
			return array(
				'type'               => $t,
				'method_option'      => $c['method_option'] ?? '',
				'product_categories' => isset( $c['product_categories'] ) ? array_map( 'intval', $c['product_categories'] ) : array(),
			);
		}
		return $c;
	}

	// =====================================================================
	// QUANTITY RANGE HELPERS (BULK)
	// =====================================================================

	private function validate_quantity_range( $qr, $i ) {
		if ( ! isset( $qr['from'] ) || ! is_numeric( $qr['from'] ) || $qr['from'] < 0 ) {
			return new WP_Error( 'invalid_range_from',
				'Range #' . ( $i + 1 ) . ': from must be a positive integer.',
				array( 'status' => 400 ) );
		}
		if ( ! isset( $qr['pricing_method'] ) || ! in_array( $qr['pricing_method'], self::$BULK_PRICING_METHODS, true ) ) {
			return new WP_Error( 'invalid_range_pricing_method',
				'Range #' . ( $i + 1 ) . ': pricing_method must be one of: ' . implode( ', ', self::$BULK_PRICING_METHODS ),
				array( 'status' => 400 ) );
		}
		if ( ! isset( $qr['pricing_value'] ) || ! is_numeric( $qr['pricing_value'] ) || $qr['pricing_value'] < 0 ) {
			return new WP_Error( 'invalid_range_pricing_value',
				'Range #' . ( $i + 1 ) . ': pricing_value must be a positive number.',
				array( 'status' => 400 ) );
		}
		return true;
	}

	private function build_quantity_range( $qr ) {
		return array(
			'uid'            => 'rp_wcdpd_' . md5( uniqid( 'qr', true ) ),
			'from'           => abs( intval( $qr['from'] ) ),
			'to'             => ( isset( $qr['to'] ) && is_numeric( $qr['to'] ) ) ? abs( intval( $qr['to'] ) ) : null,
			'pricing_method' => $qr['pricing_method'],
			'pricing_value'  => (float) $qr['pricing_value'],
		);
	}

	// =====================================================================
	// CART CONDITION HELPERS
	// =====================================================================

	private function validate_cart_condition( $c, $i ) {
		$label = 'Condition #' . ( $i + 1 );
		if ( isset( $c['type'] ) && 'cart__item_count' === $c['type'] ) {
			$c['type'] = 'cart__count'; // the app's older name
		}
		if ( isset( $c['type'] ) && in_array( $c['type'], array( 'cart__subtotal', 'cart__count' ), true ) ) {
			if ( ! isset( $c['method_option'] ) || ! in_array( $c['method_option'], self::$NUMERIC_METHODS, true ) ) {
				return new WP_Error( 'invalid_condition_method', $label . ': method_option must be one of: ' . implode( ', ', self::$NUMERIC_METHODS ), array( 'status' => 400 ) );
			}
			if ( ! isset( $c['value'] ) || ! is_numeric( $c['value'] ) || $c['value'] < 0 ) {
				return new WP_Error( 'invalid_condition_value', $label . ': value must be a positive number.', array( 'status' => 400 ) );
			}
		}
		if ( isset( $c['type'] ) && 'time__date' === $c['type'] ) {
			if ( ! isset( $c['method_option'] ) || ! in_array( $c['method_option'], self::$DATE_METHODS, true ) ) {
				return new WP_Error( 'invalid_condition_method', $label . ': method_option must be one of: ' . implode( ', ', self::$DATE_METHODS ), array( 'status' => 400 ) );
			}
			$d = isset( $c['date'] ) ? (string) $c['date'] : '';
			$dt = DateTime::createFromFormat( '!Y-m-d', $d );
			if ( ! $dt || $dt->format( 'Y-m-d' ) !== $d ) {
				return new WP_Error( 'invalid_condition_date', $label . ': date must look like 2026-12-25.', array( 'status' => 400 ) );
			}
		}
		if ( isset( $c['type'] ) && 'time__weekdays' === $c['type'] ) {
			if ( ! isset( $c['method_option'] ) || ! in_array( $c['method_option'], self::$LIST_METHODS, true ) ) {
				return new WP_Error( 'invalid_condition_method', $label . ': method_option must be one of: ' . implode( ', ', self::$LIST_METHODS ), array( 'status' => 400 ) );
			}
			$w = isset( $c['weekdays'] ) && is_array( $c['weekdays'] ) ? $c['weekdays'] : array();
			if ( ! $w || array_diff( array_map( 'strval', $w ), array( '0', '1', '2', '3', '4', '5', '6' ) ) ) {
				return new WP_Error( 'invalid_condition_weekdays', $label . ': weekdays must be a non-empty list of 0 (Sunday) to 6 (Saturday).', array( 'status' => 400 ) );
			}
		}

		if ( ! isset( $c['type'] ) || ! in_array( $c['type'], self::$CONDITION_TYPES, true ) ) {
			return new WP_Error( 'invalid_condition_type',
				$label . ': type must be one of: ' . implode( ', ', self::$CONDITION_TYPES ),
				array( 'status' => 400 ) );
		}

		if ( 'cart__quantity' === $c['type'] ) {
			if ( ! isset( $c['method_option'] ) || ! in_array( $c['method_option'], self::$NUMERIC_METHODS, true ) ) {
				return new WP_Error( 'invalid_condition_method',
					$label . ': method_option must be one of: ' . implode( ', ', self::$NUMERIC_METHODS ),
					array( 'status' => 400 ) );
			}
			if ( ! isset( $c['value'] ) || ! is_numeric( $c['value'] ) || $c['value'] < 0 ) {
				return new WP_Error( 'invalid_condition_value',
					$label . ': value must be a positive number.',
					array( 'status' => 400 ) );
			}
		}

		if ( 'cart__coupons' === $c['type'] ) {
			if ( ! isset( $c['method_option'] ) || ! in_array( $c['method_option'], self::$COUPON_METHODS, true ) ) {
				return new WP_Error( 'invalid_condition_method',
					$label . ': method_option must be one of: ' . implode( ', ', self::$COUPON_METHODS ),
					array( 'status' => 400 ) );
			}
			// Coupons field is only required for operators that need a selection.
			$needs_coupons = in_array( $c['method_option'], array( 'at_least_one', 'all', 'only', 'none' ), true );
			if ( $needs_coupons && ( ! isset( $c['coupons'] ) || ! is_array( $c['coupons'] ) || empty( $c['coupons'] ) ) ) {
				return new WP_Error( 'invalid_condition_coupons',
					$label . ': coupons must be a non-empty array.',
					array( 'status' => 400 ) );
			}
			foreach ( (array) ( $c['coupons'] ?? array() ) as $code ) {
				$known = is_numeric( $code ) ? get_post_type( (int) $code ) === 'shop_coupon' : wc_get_coupon_id_by_code( (string) $code );
				if ( ! $known ) {
					return new WP_Error( 'invalid_condition_coupons',
						sprintf( '%s: there is no coupon with the code "%s".', $label, sanitize_text_field( (string) $code ) ),
						array( 'status' => 400 ) );
				}
			}
		}

		if ( 'product__attributes' === $c['type'] ) {
			if ( ! isset( $c['method_option'] ) || ! in_array( $c['method_option'], self::$LIST_ADVANCED_METHODS, true ) ) {
				return new WP_Error( 'invalid_condition_method',
					$label . ': method_option must be one of: ' . implode( ', ', self::$LIST_ADVANCED_METHODS ),
					array( 'status' => 400 ) );
			}
			if ( ! isset( $c['product_attributes'] ) || ! is_array( $c['product_attributes'] ) || empty( $c['product_attributes'] ) ) {
				return new WP_Error( 'invalid_condition_attributes',
					$label . ': product_attributes must be a non-empty array of attribute term IDs.',
					array( 'status' => 400 ) );
			}
		}

		if ( 'product__tags' === $c['type'] ) {
			if ( ! isset( $c['method_option'] ) || ! in_array( $c['method_option'], self::$LIST_ADVANCED_METHODS, true ) ) {
				return new WP_Error( 'invalid_condition_method',
					$label . ': method_option must be one of: ' . implode( ', ', self::$LIST_ADVANCED_METHODS ),
					array( 'status' => 400 ) );
			}
			if ( ! isset( $c['product_tags'] ) || ! is_array( $c['product_tags'] ) || empty( $c['product_tags'] ) ) {
				return new WP_Error( 'invalid_condition_tags',
					$label . ': product_tags must be a non-empty array of product tag term IDs.',
					array( 'status' => 400 ) );
			}
		}

		if ( 'product__variation' === $c['type'] ) {
			if ( ! isset( $c['method_option'] ) || ! in_array( $c['method_option'], self::$LIST_METHODS, true ) ) {
				return new WP_Error( 'invalid_condition_method',
					$label . ': method_option must be one of: ' . implode( ', ', self::$LIST_METHODS ),
					array( 'status' => 400 ) );
			}
			if ( ! isset( $c['product_variations'] ) || ! is_array( $c['product_variations'] ) || empty( $c['product_variations'] ) ) {
				return new WP_Error( 'invalid_condition_variations',
					$label . ': product_variations must be a non-empty array of variation IDs.',
					array( 'status' => 400 ) );
			}
		}

		if ( 'product__product' === $c['type'] ) {
			if ( ! isset( $c['method_option'] ) || ! in_array( $c['method_option'], self::$LIST_METHODS, true ) ) {
				return new WP_Error( 'invalid_condition_method',
					$label . ': method_option must be one of: ' . implode( ', ', self::$LIST_METHODS ),
					array( 'status' => 400 ) );
			}
			if ( ! isset( $c['products'] ) || ! is_array( $c['products'] ) || empty( $c['products'] ) ) {
				return new WP_Error( 'invalid_condition_products',
					$label . ': products must be a non-empty array of product IDs.',
					array( 'status' => 400 ) );
			}
			foreach ( $c['products'] as $pid ) {
				if ( ! wc_get_product( $pid ) ) {
					return new WP_Error( 'invalid_product',
						$label . ": Product ID $pid does not exist.", array( 'status' => 400 ) );
				}
			}
		}

		if ( 'product__category' === $c['type'] ) {
			if ( ! isset( $c['method_option'] ) || ! in_array( $c['method_option'], self::$LIST_METHODS, true ) ) {
				return new WP_Error( 'invalid_condition_method',
					$label . ': method_option must be one of: ' . implode( ', ', self::$LIST_METHODS ),
					array( 'status' => 400 ) );
			}
			if ( ! isset( $c['product_categories'] ) || ! is_array( $c['product_categories'] ) || empty( $c['product_categories'] ) ) {
				return new WP_Error( 'invalid_condition_categories',
					$label . ': product_categories must be a non-empty array of category IDs.',
					array( 'status' => 400 ) );
			}
			foreach ( $c['product_categories'] as $cid ) {
				$term = get_term( $cid, 'product_cat' );
				if ( ! $term || is_wp_error( $term ) ) {
					return new WP_Error( 'invalid_category',
						$label . ": Category ID $cid does not exist.", array( 'status' => 400 ) );
				}
			}
		}

		return true;
	}

	/** Stored coupon IDs as the codes people type (unknown IDs are left out). */
	private static function coupon_codes( $ids ) {
		$codes = array();
		foreach ( (array) $ids as $id ) {
			$code = get_the_title( (int) $id );
			if ( $code ) {
				$codes[] = wc_strtolower( $code );
			}
		}
		return $codes;
	}

	private function build_cart_condition( $c ) {
		if ( 'cart__item_count' === ( $c['type'] ?? '' ) ) {
			$c['type'] = 'cart__count';
		}
		$cond = array(
			'uid'           => 'rp_wcdpd_' . md5( uniqid( 'cond', true ) ),
			'type'          => $c['type'],
			'method_option' => $c['method_option'],
		);

		if ( 'cart__subtotal' === $c['type'] ) {
			$cond['decimal'] = (string) $c['value'];
		}
		if ( 'cart__count' === $c['type'] ) {
			$cond['number'] = (string) (int) $c['value'];
		}
		if ( 'time__date' === $c['type'] ) {
			$cond['date'] = (string) $c['date'];
		}
		if ( 'time__weekdays' === $c['type'] ) {
			$cond['weekdays'] = array_values( array_unique( array_map( 'strval', $c['weekdays'] ) ) );
		}

		if ( 'cart__quantity' === $c['type'] ) {
			$cond['decimal'] = (string) $c['value'];
		}

		if ( 'cart__coupons' === $c['type'] ) {
			$cond['coupons'] = array();
			foreach ( ( isset( $c['coupons'] ) ? (array) $c['coupons'] : array() ) as $code ) {
				$id = is_numeric( $code ) && get_post_type( (int) $code ) === 'shop_coupon' ? (int) $code : wc_get_coupon_id_by_code( (string) $code );
				if ( $id ) {
					$cond['coupons'][] = (string) $id;
				}
			}
		}

		if ( 'product__attributes' === $c['type'] ) {
			$cond['product_attributes'] = array_map( 'strval', $c['product_attributes'] );
		}

		if ( 'product__tags' === $c['type'] ) {
			$cond['product_tags'] = array_map( 'strval', $c['product_tags'] );
		}

		if ( 'product__variation' === $c['type'] ) {
			$cond['product_variations'] = array_map( 'strval', $c['product_variations'] );
		}

		if ( 'product__product' === $c['type'] ) {
			$cond['products'] = array_map( 'strval', $c['products'] );
		}

		if ( 'product__category' === $c['type'] ) {
			$cond['product_categories'] = array_map( 'strval', $c['product_categories'] );
		}

		return $cond;
	}

	// =====================================================================
	// WCDPD DATA ACCESS
	// =====================================================================

	private static $WCDPD_VERSION = '1';

	private function load_all_rules( $context = 'product_pricing' ) {
		$settings = get_option( 'rp_wcdpd_settings', array() );
		return is_array( $settings[ self::$WCDPD_VERSION ][ $context ] ?? null )
			? $settings[ self::$WCDPD_VERSION ][ $context ]
			: array();
	}

	/**
	 * Load rules, optionally filtered by method (simple|bulk).
	 */
	private function load_rules( $method = null ) {
		$all = $this->load_all_rules();
		if ( $method && in_array( $method, self::$VALID_METHODS, true ) ) {
			return array_values( array_filter( $all, function ( $r ) use ( $method ) {
				return ( $r['method'] ?? '' ) === $method;
			} ) );
		}
		return $all;
	}

	private function save_all_rules( $rules, $context = 'product_pricing' ) {
		$settings = get_option( 'rp_wcdpd_settings', array() );
		if ( ! isset( $settings[ self::$WCDPD_VERSION ] ) ) {
			$settings[ self::$WCDPD_VERSION ] = array();
		}
		$settings[ self::$WCDPD_VERSION ][ $context ] = array_values( $rules );
		update_option( 'rp_wcdpd_settings', $settings );
		wp_cache_delete( 'rp_wcdpd_settings', 'options' );
		$this->bust_wcdpd_cache();
		$this->refresh_storefront();
	}

	/**
	 * Prices are in cached product and shop pages: refresh them after any
	 * change, so customers see the new offer (or stop seeing a removed one).
	 * @since 1.0.81
	 */
	private function refresh_storefront() {
		if ( function_exists( 'dukkan_auto_purge_full_site' ) ) {
			dukkan_auto_purge_full_site();
		}
	}

	private function append_rule( $rule, $context = 'product_pricing' ) {
		$all   = $this->load_all_rules( $context );
		$all[] = $rule;
		$this->save_all_rules( $all, $context );
	}

	private function replace_rule( $uid, $new_rule, $context = 'product_pricing' ) {
		$all = $this->load_all_rules( $context );
		foreach ( $all as $i => $r ) {
			if ( ( $r['uid'] ?? '' ) === $uid ) {
				$all[ $i ] = $new_rule; break;
			}
		}
		$this->save_all_rules( $all, $context );
	}

	private function find_rule( $uid, $context = 'product_pricing' ) {
		foreach ( $this->load_all_rules( $context ) as $r ) {
			if ( ( $r['uid'] ?? '' ) === $uid ) {
				return $r;
			}
		}
		return null;
	}

	/** On/off for any rule: the pricing plugin turns a rule off with exclusivity "disabled". */
	private function set_enabled( &$rule, $enabled ) {
		$cur = $rule['exclusivity'] ?? 'all';
		if ( ! $enabled && 'disabled' !== $cur ) {
			$rule['dukkan_exclusivity'] = $cur; // restored when turned back on
			$rule['exclusivity']        = 'disabled';
		} elseif ( $enabled && 'disabled' === $cur ) {
			$prev = $rule['dukkan_exclusivity'] ?? 'all';
			$rule['exclusivity'] = in_array( $prev, array( 'all', 'this', 'other' ), true ) ? $prev : 'all';
			unset( $rule['dukkan_exclusivity'] );
		}
	}

	/**
	 * Bump WCDPD settings revision so the admin panel picks up changes.
	 */
	private function bust_wcdpd_cache() {
		if ( class_exists( 'RP_WCDPD_Settings' ) && method_exists( 'RP_WCDPD_Settings', 'reset_settings_revision' ) ) {
			RP_WCDPD_Settings::reset_settings_revision();
		}
	}
}
