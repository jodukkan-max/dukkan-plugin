<?php
/**
 * Low stock alerts for the app.
 *
 * GET  /dukkan-general-api/v1/stock-alerts
 *      Published products AND variations that are out of stock or low, using
 *      WooCommerce's own rules: a product's "Low stock threshold" (a variation
 *      falls back to its parent's), else the store's "Low stock threshold"
 *      (woocommerce_notify_low_stock_amount). Low = stock managed, quantity at
 *      or below the threshold, not already out of stock. Variable parents are
 *      not listed themselves (their variations are), unless the parent manages
 *      the stock for all its variations.
 *      Response: { threshold, out_count, low_count, items: [...], truncated }
 *      ?limit=1..1000 (default 500), ?counts_only=1 for the home card.
 *
 * POST /dukkan-general-api/v1/stock-alerts/settings
 *      { threshold?, notify_low?, notify_out? } -> the store's own settings
 *      (also used by WooCommerce's low / out-of-stock emails).
 *
 * Store keys (WooCommerce REST auth), like the app's other dukkan-* routes.
 *
 * @since 1.0.83
 */

defined( 'ABSPATH' ) || exit;

class Dukkan_Stock_Alerts {

	const NS = 'dukkan-general-api/v1';

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	public function routes() {
		register_rest_route(
			self::NS,
			'/stock-alerts',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_alerts' ),
				'permission_callback' => function () {
					return function_exists( 'wc_rest_check_post_permissions' ) && wc_rest_check_post_permissions( 'product', 'read' );
				},
				'args'                => array(
					'limit'       => array( 'type' => 'integer', 'default' => 500, 'minimum' => 1, 'maximum' => 1000 ),
					'counts_only' => array( 'type' => 'boolean', 'default' => false ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/stock-alerts/settings',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'save_settings' ),
				'permission_callback' => function () {
					return function_exists( 'wc_rest_check_manager_permissions' ) && wc_rest_check_manager_permissions( 'settings', 'edit' );
				},
				'args'                => array(
					'threshold'  => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => 100000 ),
					'notify_low' => array( 'type' => 'boolean' ),
					'notify_out' => array( 'type' => 'boolean' ),
				),
			)
		);
	}

	private static function settings(): array {
		return array(
			'threshold'  => max( 0, (int) get_option( 'woocommerce_notify_low_stock_amount', 2 ) ),
			'notify_low' => 'yes' === get_option( 'woocommerce_notify_low_stock', 'yes' ),
			'notify_out' => 'yes' === get_option( 'woocommerce_notify_no_stock', 'yes' ),
		);
	}

	public function save_settings( WP_REST_Request $request ) {
		if ( $request->has_param( 'threshold' ) ) {
			update_option( 'woocommerce_notify_low_stock_amount', (string) max( 0, (int) $request->get_param( 'threshold' ) ) );
		}
		if ( $request->has_param( 'notify_low' ) ) {
			update_option( 'woocommerce_notify_low_stock', $request->get_param( 'notify_low' ) ? 'yes' : 'no' );
		}
		if ( $request->has_param( 'notify_out' ) ) {
			update_option( 'woocommerce_notify_no_stock', $request->get_param( 'notify_out' ) ? 'yes' : 'no' );
		}
		return rest_ensure_response( self::settings() );
	}

	/**
	 * Candidate rows straight from WooCommerce's product lookup table (fast,
	 * one query), then checked against each product's own threshold.
	 */
	private static function rows(): array {
		global $wpdb;
		$lookup = $wpdb->prefix . 'wc_product_meta_lookup';
		$max    = 0;
		// The largest threshold in use decides which rows can possibly be low.
		$max = max(
			self::settings()['threshold'],
			(int) $wpdb->get_var( "SELECT MAX(CAST(meta_value AS SIGNED)) FROM {$wpdb->postmeta} WHERE meta_key = '_low_stock_amount' AND meta_value <> ''" )
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = $wpdb->prepare(
			"SELECT p.ID AS id, p.post_parent AS parent, p.post_type AS type, l.stock_quantity AS qty, l.stock_status AS status,
			        ms.meta_value AS manage, la.meta_value AS low_amount, pla.meta_value AS parent_low_amount, pms.meta_value AS parent_manage
			   FROM {$wpdb->posts} p
			   JOIN {$lookup} l ON l.product_id = p.ID
			   LEFT JOIN {$wpdb->posts} pp ON pp.ID = p.post_parent
			   LEFT JOIN {$wpdb->postmeta} ms ON ms.post_id = p.ID AND ms.meta_key = '_manage_stock'
			   LEFT JOIN {$wpdb->postmeta} la ON la.post_id = p.ID AND la.meta_key = '_low_stock_amount'
			   LEFT JOIN {$wpdb->postmeta} pla ON pla.post_id = p.post_parent AND pla.meta_key = '_low_stock_amount'
			   LEFT JOIN {$wpdb->postmeta} pms ON pms.post_id = p.post_parent AND pms.meta_key = '_manage_stock'
			  WHERE p.post_status = 'publish'
			    AND ( ( p.post_type = 'product' ) OR ( p.post_type = 'product_variation' AND pp.post_status = 'publish' ) )
			    AND ( l.stock_status = 'outofstock' OR ( ms.meta_value = 'yes' AND l.stock_quantity IS NOT NULL AND l.stock_quantity <= %d ) )",
			$max
		);
		return (array) $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	public function get_alerts( WP_REST_Request $request ) {
		$settings = self::settings();
		$store    = $settings['threshold'];
		$out      = array();
		$low      = array();
		$rows     = self::rows();

		// Variable parents whose variations are listed are left out (their
		// "out of stock" just mirrors the variations).
		$parents_with_children = array();
		foreach ( $rows as $r ) {
			if ( 'product_variation' === $r['type'] ) {
				$parents_with_children[ (int) $r['parent'] ] = true;
			}
		}

		foreach ( $rows as $r ) {
			$id     = (int) $r['id'];
			$is_var = 'product_variation' === $r['type'];
			if ( ! $is_var && isset( $parents_with_children[ $id ] ) && 'yes' !== $r['manage'] ) {
				continue;
			}
			if ( ! $is_var && 'yes' !== $r['manage'] && 'outofstock' === $r['status'] ) {
				// A variable product without its own stock: listed only when no
				// variation is (e.g. all variations are hidden/drafts).
				$product = wc_get_product( $id );
				if ( $product && $product->is_type( 'variable' ) && $product->get_children() && isset( $parents_with_children[ $id ] ) ) {
					continue;
				}
			}
			// A variation without its own stock follows its parent: skip it, the parent row covers it.
			if ( $is_var && 'yes' !== $r['manage'] && 'outofstock' !== $r['status'] ) {
				continue;
			}
			$threshold = '' !== (string) $r['low_amount'] && null !== $r['low_amount'] ? (int) $r['low_amount']
				: ( $is_var && '' !== (string) $r['parent_low_amount'] && null !== $r['parent_low_amount'] ? (int) $r['parent_low_amount'] : $store );
			if ( 'outofstock' === $r['status'] ) {
				$out[] = array( $r, $threshold );
			} elseif ( 'yes' === $r['manage'] && null !== $r['qty'] && (float) $r['qty'] <= $threshold ) {
				$low[] = array( $r, $threshold );
			}
		}

		$resp = array(
			'threshold'  => $store,
			'notify_low' => $settings['notify_low'],
			'notify_out' => $settings['notify_out'],
			'out_count'  => count( $out ),
			'low_count'  => count( $low ),
		);
		if ( $request->get_param( 'counts_only' ) ) {
			return rest_ensure_response( $resp );
		}

		// Out of stock first, then lowest quantity first.
		usort( $low, function ( $a, $b ) {
			return (float) $a[0]['qty'] <=> (float) $b[0]['qty'];
		} );
		$all   = array_merge( $out, $low );
		$limit = (int) $request->get_param( 'limit' );
		$items = array();
		foreach ( array_slice( $all, 0, $limit ) as $pair ) {
			$item = self::item( $pair[0], $pair[1] );
			if ( $item ) {
				$items[] = $item;
			}
		}
		$resp['items']     = $items;
		$resp['truncated'] = count( $all ) > $limit;
		return rest_ensure_response( $resp );
	}

	private static function item( array $r, int $threshold ) {
		$product = wc_get_product( (int) $r['id'] );
		if ( ! $product ) {
			return null;
		}
		$is_var = $product->is_type( 'variation' );
		$parent = $is_var ? wc_get_product( $product->get_parent_id() ) : null;
		$image  = wp_get_attachment_image_url( $product->get_image_id() ? $product->get_image_id() : ( $parent ? $parent->get_image_id() : 0 ), 'thumbnail' );
		$attrs  = array();
		if ( $is_var ) {
			foreach ( $product->get_variation_attributes( false ) as $name => $value ) {
				$label = wc_attribute_label( $name, $product );
				$term  = taxonomy_exists( $name ) ? get_term_by( 'slug', $value, $name ) : null;
				$attrs[] = $label . ': ' . ( $term ? $term->name : ( '' === $value ? __( 'Any', 'dukkan-plugin' ) : $value ) );
			}
		}
		return array(
			'id'             => $product->get_id(),
			'parent_id'      => $is_var ? $product->get_parent_id() : 0,
			'name'           => wp_strip_all_tags( $parent ? $parent->get_name() : $product->get_name() ),
			'variation'      => implode( ', ', $attrs ),
			'sku'            => (string) $product->get_sku(),
			'price'          => (string) $product->get_price(),
			'image'          => $image ? $image : '',
			'manage_stock'   => 'yes' === $r['manage'],
			'stock_quantity' => null === $r['qty'] ? null : (int) $r['qty'],
			'stock_status'   => (string) $r['status'],
			'low_threshold'  => $threshold,
		);
	}
}
