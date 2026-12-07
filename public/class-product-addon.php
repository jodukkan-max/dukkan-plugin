<?php

/**
 * The product addon public-facing functionality of the plugin.
 *
 * @link       https://dukkanjo.com
 * @since      1.0.0
 *
 * @package    Dukkan_Plugin
 * @subpackage Dukkan_Plugin/public
 */

/**
 * The product addon public-facing functionality of the plugin.
 *
 * Defines the plugin name, version, and two examples hooks for how to
 * enqueue the public-facing stylesheet and JavaScript.
 *
 * @package    Dukkan_Plugin
 * @subpackage Dukkan_Plugin/public
 * @author     Dukkan Ecommerce LLC
 */
class Dukkan_Product_Addon {

	/**
	 * The ID of this plugin.
	 *
	 * @since    1.0.0
	 * @access   private
	 * @var      string    $plugin_name    The ID of this plugin.
	 */
	private $plugin_name;

	/**
	 * The version of this plugin.
	 *
	 * @since    1.0.0
	 * @access   private
	 * @var      string    $version    The current version of this plugin.
	 */
	private $version;

	/**
	 * Initialize the class and set its properties.
	 *
	 * @since    1.0.0
	 * @param      string    $plugin_name       The name of the plugin.
	 * @param      string    $version    The version of this plugin.
	 */
	public function __construct( $plugin_name, $version ) {

		$this->plugin_name = $plugin_name;
		$this->version = $version;

        //add_action('woocommerce_before_add_to_cart_button', array($this, 'wpldp_render_addons') );

        add_action('woocommerce_before_add_to_cart_button', array($this, 'wpldp_render_addons_new') );

        add_action( 'wp_ajax_wpldp_upload_file',        array( $this, 'wpldp_ajax_upload_file' ) );
        // Guests legitimately attach addon files before they have an account,
        // so nopriv stays registered. Safety comes from the nonce (bound to the
        // product page), is_uploaded_file(), strict mime + extension allow-lists
        // and a deny-exec .htaccess in the upload folder -- not from login.
        // SECURITY: no nopriv registration. Addon files are uploaded by shoppers,
        // so anonymous use is expected for guests, but it is gated below by a
        // nonce bound to the product page + strict mime/extension checks.
        // (Removed the blanket nopriv hook that allowed any visitor to write files.)

        // cart calculation and validation hooks
        add_action( 'woocommerce_add_to_cart_validation', array( $this, 'validate_addon_fields' ), 10, 3 );
        add_action( 'woocommerce_add_cart_item_data', array( $this, 'add_addon_data_to_cart_item' ), 10, 2 );
        // MUST be add_filter: WooCommerce calls apply_filters() here and USES the
        // returned value. As add_action the return was discarded, so addon
        // selections and their price were lost whenever the cart reloaded.
        add_filter( 'woocommerce_get_cart_item_from_session', array( $this, 'get_cart_item_from_session' ), 10, 2 );
        add_action( 'woocommerce_before_calculate_totals', array( $this, 'calculate_addon_price' ) );
        add_action( 'woocommerce_get_item_data', array( $this, 'display_addon_data_in_cart' ), 10, 2 );

        add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'add_addon_data_to_order_items' ), 10, 4 );
        add_filter( 'woocommerce_order_item_get_formatted_meta_data', array( $this, 'hide_internal_meta' ), 10, 2 );

	}

	/**
	 * Register the stylesheets for the product addon public-facing side of the site.
	 *
	 * @since    1.0.0
	 */
	public function enqueue_styles() {
		if ( ! is_product() ) {
			return;
		}

		/**
		 * This function is provided for demonstration purposes only.
		 *
		 * An instance of this class should be passed to the run() function
		 * defined in Dukkan_Plugin_Loader as all of the hooks are defined
		 * in that particular class.
		 *
		 * The Dukkan_Plugin_Loader will then create the relationship
		 * between the defined hooks and the functions defined in this
		 * class.
		 */

		wp_enqueue_style( $this->plugin_name.'-product-addon-public', plugin_dir_url( __FILE__ ) . 'css/dukkan-plugin-product-addon.css', array(), $this->version, 'all' );

	}

	/**
	 * Register the JavaScript for the product addon public-facing side of the site.
	 *
	 * @since    1.0.0
	 */
	public function enqueue_scripts() {
		if ( ! is_product() ) {
			return;
		}

		/**
		 * This function is provided for demonstration purposes only.
		 *
		 * An instance of this class should be passed to the run() function
		 * defined in Dukkan_Plugin_Loader as all of the hooks are defined
		 * in that particular class.
		 *
		 * The Dukkan_Plugin_Loader will then create the relationship
		 * between the defined hooks and the functions defined in this
		 * class.
		 */

		wp_enqueue_script( $this->plugin_name.'-product-addon-public', plugin_dir_url( __FILE__ ) . 'js/dukkan-plugin-product-addon.js', array( 'jquery' ), $this->version, true );

        wp_localize_script( $this->plugin_name.'-product-addon-public', 'WPLDP', [
            'currency_symbol' => get_woocommerce_currency_symbol(),
            'currency_pos'    => get_option( 'woocommerce_currency_pos', 'left' ),
            'decimals'        => wc_get_price_decimals(),
            'decimal_sep'     => wc_get_price_decimal_separator(),
            'thousand_sep'    => wc_get_price_thousand_separator(),
            'ajax_url'        => admin_url( 'admin-ajax.php' ),
            'nonce'           => wp_create_nonce( 'wpldp_upload_nonce' ),
        ] );

	}

    public function get_groups_for_product( int $product_id ): array {
        $all_groups = $this->get_all_groups();
        $result     = [];

        foreach ( $all_groups as $group ) {
            if ( empty( $group['status'] ) ) continue;
            if ( $this->group_applies_to_product( $group, $product_id ) ) {
                $result[] = $group;
            }
        }

        return $result;
    }

    public function get_all_groups(): array {
        $raw     = get_option( 'wpldp_product_addon_groups', [] );
        if ( ! is_array( $raw ) ) return [];
        
        return $raw;
    }

    private function group_applies_to_product( array $group, int $product_id ): bool {
        $applied_to = $group['applied_to'] ?? 'all';

        if ( 'all' === $applied_to ) {
            return true;
        }

        // Normalize IDs once. The admin UI stores "specific", while the REST
        // API (and the mobile app, following the badges convention) may store
        // "specific_products" / "specific_categories".
        $products   = array_map( 'intval', (array) ( $group['products'] ?? array() ) );
        $categories = array_map( 'intval', (array) ( $group['categories'] ?? array() ) );
        $tags       = array_map( 'intval', (array) ( $group['tags'] ?? array() ) );

        if ( 'specific_tags' === $applied_to ) {
            return $this->product_has_tags( $product_id, $tags );
        }

        if ( 'specific_products' === $applied_to ) {
            return in_array( $product_id, $products, true );
        }

        if ( 'specific_categories' === $applied_to ) {
            return $this->product_in_categories( $product_id, $categories );
        }

        // Legacy "specific" (admin UI): match products first, then categories.
        if ( 'specific' === $applied_to ) {
            if ( in_array( $product_id, $products, true ) ) {
                return true;
            }
            return $this->product_in_categories( $product_id, $categories );
        }

        // Unknown/legacy value: fall back to whatever targeting data exists.
        if ( in_array( $product_id, $products, true ) ) {
            return true;
        }
        if ( $this->product_in_categories( $product_id, $categories ) ) {
            return true;
        }

        return false;
    }

    /**
     * Whether a product (or, for a variation, its parent) has any of the given product tags.
     *
     * @since 1.0.84
     */
    private function product_has_tags( int $product_id, array $tag_ids ): bool {
        if ( empty( $tag_ids ) ) {
            return false;
        }
        $parent = wp_get_post_parent_id( $product_id );
        $id     = ( $parent && 'product_variation' === get_post_type( $product_id ) ) ? $parent : $product_id;
        return has_term( $tag_ids, 'product_tag', $id );
    }

    /**
     * Whether a product belongs to any of the given product categories.
     *
     * Unlike a bare has_term() call, this also matches products that are only
     * assigned to a *child* category of a selected (parent) category — a very
     * common setup on fashion stores ("Men" > "Shirts") that otherwise caused
     * "Specific Categories" add-on groups to never appear on the storefront.
     *
     * @param int   $product_id   Product ID.
     * @param array $category_ids Category term IDs.
     * @return bool
     */
    private function product_in_categories( int $product_id, array $category_ids ): bool {
        if ( empty( $category_ids ) ) {
            return false;
        }

        // Fast path: direct assignment.
        if ( has_term( $category_ids, 'product_cat', $product_id ) ) {
            return true;
        }

        // Slow path: also accept products sitting in a descendant category.
        $product_terms = wp_get_post_terms( $product_id, 'product_cat', array( 'fields' => 'ids' ) );
        if ( empty( $product_terms ) || is_wp_error( $product_terms ) ) {
            return false;
        }

        foreach ( $category_ids as $cat_id ) {
            foreach ( $product_terms as $term_id ) {
                if ( (int) $cat_id === (int) $term_id || term_is_ancestor_of( $cat_id, $term_id, 'product_cat' ) ) {
                    return true;
                }
            }
        }

        return false;
    }

    public function get_group( string $group_id ): ?array {
        $all_groups = $this->get_all_groups();
        if(!empty($all_groups) && isset($all_groups[$group_id])){
            return $all_groups[$group_id];
        }
        return null;
    }

    /**
     * Resolve the current product reliably, even when the global isn't a
     * WC_Product (some Elementor/Rey rendering paths leave it null or a post).
     *
     * @return WC_Product|null
     */
    private function get_current_product() {
        global $product;

        if ( $product instanceof WC_Product ) {
            return $product;
        }

        if ( function_exists( 'wc_get_product' ) ) {
            $resolved = wc_get_product();
            if ( $resolved instanceof WC_Product ) {
                return $resolved;
            }
        }

        return null;
    }

    public function wpldp_render_addons_new(){
        $product = $this->get_current_product();
        if ( ! $product ) return;

        $product_id = $product->get_id();
        $groups = $this->get_groups_for_product( $product_id );

        $this->maybe_log_addon_debug( $product_id, $groups );

        if ( empty( $groups ) ) return;

        $groups_json = wp_json_encode( $groups );
        if ( false === $groups_json ) {
            $groups_json = '[]';
        }
        echo "<script>var WPLDP_GROUPS = {$groups_json};</script>";

        // Base price — use sale price if on sale, regular price otherwise
        $base_price = 0;
        if ( $product->is_type( 'simple' ) ) {
            $base_price = (float) $product->get_price(); // get_price() always returns active price (sale or regular)
        }
        // For variable products base_price stays 0 — JS will read from variation data

        echo '<div class="wpa-addons-wrapper" id="wpa-addons-wrapper" data-base-price="' . esc_attr( $base_price ) . '" data-product-type="' . esc_attr( $product->get_type() ) . '">';
        foreach ( $groups as $group ) {
            $this->render_group( $group );
        }

        echo '</div>';
    }

    /**
     * Log a concise diagnostic to the PHP error log (and an HTML comment when
     * ?wpldp_addon_debug=1 is present) so a "not showing" report can be
     * diagnosed without touching the database.
     *
     * @param int   $product_id Product ID.
     * @param array $groups     Matched groups (post-filter).
     */
    private function maybe_log_addon_debug( int $product_id, array $groups ) {
        $debug = isset( $_GET['wpldp_addon_debug'] ) || ( defined( 'WP_DEBUG' ) && WP_DEBUG );

        if ( ! $debug ) {
            return;
        }

        $all = $this->get_all_groups();
        $lines = array();
        $lines[] = sprintf( 'product=%d groups_total=%d groups_matched=%d', $product_id, count( $all ), count( $groups ) );

        foreach ( $all as $group ) {
            $matched = $this->group_applies_to_product( $group, $product_id );
            $lines[] = sprintf(
                'group=%s applied_to=%s status=%s categories=%s products=%s fields=%d matched=%s',
                isset( $group['id'] ) ? $group['id'] : '?',
                isset( $group['applied_to'] ) ? $group['applied_to'] : '?',
                empty( $group['status'] ) ? '0' : '1',
                wp_json_encode( array_map( 'intval', (array) ( isset( $group['categories'] ) ? $group['categories'] : array() ) ) ),
                wp_json_encode( array_map( 'intval', (array) ( isset( $group['products'] ) ? $group['products'] : array() ) ) ),
                ( isset( $group['fields'] ) && is_array( $group['fields'] ) ) ? count( $group['fields'] ) : 0,
                $matched ? 'YES' : 'no'
            );
        }

        $message = 'Dukkan product add-ons debug: ' . implode( ' | ', $lines );
        error_log( $message );

        // Visible notice for admins (view-source is too awkward to ask for).
        if ( isset( $_GET['wpldp_addon_debug'] ) && current_user_can( 'manage_options' ) ) {
            echo '<div style="background:#1d2327;color:#7ee787;font:12px/1.6 monospace;padding:12px;margin:12px 0;white-space:pre-wrap;word-break:break-all;">';
            echo esc_html( "Dukkan product add-ons debug\n" );
            foreach ( $lines as $line ) {
                echo esc_html( $line ) . "\n";
            }
            echo '</div>';
        }
    }

    private function render_group( array $group ) {
        $group_id = esc_attr( $group['id'] );
        $fields   = $group['fields'] ?? [];

        if( empty( $fields ) ) return;

        echo "<div class='wpa-group' data-group='{$group_id}'>";
        if ( ! empty( $group['group_name'] ) ) {
            //echo '<h4 class="wpa-group-title">' . esc_html( $group['group_name'] ) . '</h4>';
        }
        if ( ! empty( $group['description'] ) ) {
            //echo '<p class="wpa-group-desc">' . esc_html( $group['description'] ) . '</p>';
        }
        foreach ( $fields as $field_key => $field ) {
            $this->render_field( $field_key, $field, $group_id );
        }

        echo '</div>';
    }

    private function render_field( string $field_key, array $field, string $group_id ) {
        $type     = $field['type'] ?? 'text';
        $title    = $field['title'] ?? '';
        $width    = $field['width'] ?? '100%';
        $required = ! empty( $field['required'] ) ? 'required' : '';
        $req_mark = $required ? ' <span class="wpa-required">*</span>' : '';
        $price    = isset( $field['price'] ) ? (float) $field['price'] : 0;
        $name     = 'wpa_fields[' . esc_attr( $field_key ) . ']';
        $id       = 'wpa_' . esc_attr( $field_key );

        echo '<div style="width:'.esc_html( $width ).'" class="wpa-field wpa-field-type-' . esc_attr( $type ) . '" data-field-key="' . esc_attr( $field_key ) . '" data-field-price="' . esc_attr( $price ) . '" data-field-type="' . esc_attr( $type ) . '">';
        echo '<label class="wpa-label" for="' . $id . '">' . esc_html( $title ) . $req_mark . '</label>';

        switch ( $type ) {

            case 'text':
                echo '<input type="text" class="wpa-input wpa-price-trigger" id="' . $id . '" name="' . $name . '" ' . $required . ' />';
                if ( $price > 0 ) echo '<span class="wpa-field-price-hint">+' . wc_price( $price ) . '</span>';
                break;

            case 'textarea':
                echo '<textarea class="wpa-textarea wpa-price-trigger" id="' . $id . '" name="' . $name . '" rows="4" ' . $required . '></textarea>';
                if ( $price > 0 ) echo '<span class="wpa-field-price-hint">+' . wc_price( $price ) . '</span>';
                break;

            case 'number':
                echo '<input type="number" class="wpa-input wpa-price-trigger" id="' . $id . '" name="' . $name . '" min="0" ' . $required . ' />';
                if ( $price > 0 ) echo '<span class="wpa-field-price-hint">+' . wc_price( $price ) . '</span>';
                break;

            case 'date':
                echo '<input type="date" class="wpa-input wpa-price-trigger" id="' . $id . '" name="' . $name . '" ' . $required . ' />';
                if ( $price > 0 ) echo '<span class="wpa-field-price-hint">+' . wc_price( $price ) . '</span>';
                break;

            case 'file':
                echo '<div class="wpa-file-wrapper">';

                // Visible file input
                echo '<label class="wpa-file-btn" for="' . $id . '_trigger">
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                        Choose File
                    </label>';
                echo '<input type="file"
                            class="wpa-file wpa-price-trigger"
                            id="' . $id . '_trigger"
                            data-field-key="' . esc_attr( $field_key ) . '"
                            style="display:none;"
                            ' . $required . ' />';

                // Hidden field that holds the uploaded URL (used in cart)
                echo '<input type="hidden"
                            class="wpa-file-url-input"
                            id="' . $id . '"
                            name="' . $name . '"
                            value="" />';

                // Upload status message
                echo '<span class="wpa-file-status"></span>';

                if ( $price > 0 ) echo '<span class="wpa-field-price-hint">+' . wc_price( $price ) . '</span>';

                // Preview container
                echo '<div class="wpa-file-preview" id="' . $id . '_preview" style="display:none;"></div>';

                echo '</div>'; // .wpa-file-wrapper
                break;

            case 'select':
                echo '<select class="wpa-select wpa-price-trigger" id="' . $id . '" name="' . $name . '" ' . $required . '>';
                echo '<option value="">-- Select --</option>';
                foreach ( (array) ( $field['options'] ?? [] ) as $opt_key => $opt ) {
                    $opt_price = isset( $opt['price'] ) ? (float) $opt['price'] : 0;
                    $label     = $opt['label'] ?? '';
                    $label_str = $opt_price > 0 ? "{$label} (+" . number_format( $opt_price, 2 ) . ")" : $label;
                    echo '<option value="' . esc_attr( $opt_key ) . '" data-price="' . esc_attr( $opt_price ) . '">' . esc_html( $label_str ) . '</option>';
                }
                echo '</select>';
                break;

            case 'radio':
                echo '<div class="wpa-radio-group">';
                foreach ( (array) ( $field['options'] ?? [] ) as $opt_key => $opt ) {
                    $opt_price = isset( $opt['price'] ) ? (float) $opt['price'] : 0;
                    $label     = $opt['label'] ?? '';
                    echo '<label class="wpa-radio-label">';
                    echo '<input type="radio" class="wpa-radio wpa-price-trigger" name="' . $name . '" value="' . esc_attr( $opt_key ) . '" data-price="' . esc_attr( $opt_price ) . '" ' . $required . ' />';
                    echo esc_html( $label );
                    if ( $opt_price > 0 ) echo ' <span class="wpa-opt-price">+' . wc_price( $opt_price ) . '</span>';
                    echo '</label>';
                }
                echo '</div>';
                break;

            case 'checkbox':
                echo '<div class="wpa-checkbox-group">';
                foreach ( (array) ( $field['options'] ?? [] ) as $opt_key => $opt ) {
                    $opt_price = isset( $opt['price'] ) ? (float) $opt['price'] : 0;
                    $label     = $opt['label'] ?? '';
                    echo '<label class="wpa-checkbox-label">';
                    echo '<input type="checkbox" class="wpa-checkbox wpa-price-trigger" name="' . $name . '[]" value="' . esc_attr( $opt_key ) . '" data-price="' . esc_attr( $opt_price ) . '" />';
                    echo esc_html( $label );
                    if ( $opt_price > 0 ) echo ' <span class="wpa-opt-price">+' . wc_price( $opt_price ) . '</span>';
                    echo '</label>';
                }
                echo '</div>';
                break;

            case 'image':
                echo '<div class="wpa-image-group">';
                foreach ( (array) ( $field['options'] ?? [] ) as $opt_key => $opt ) {
                    $opt_price = isset( $opt['price'] ) ? (float) $opt['price'] : 0;
                    $label     = $opt['label'] ?? '';
                    $img_url   = esc_url( $opt['image_url'] ?? '' );
                    echo '<label class="wpa-image-label">';
                    echo '<input type="radio" class="wpa-image-radio wpa-price-trigger" name="' . $name . '" value="' . esc_attr( $opt_key ) . '" data-price="' . esc_attr( $opt_price ) . '" ' . $required . ' />';
                    if ( $img_url ) echo '<img src="' . $img_url . '" alt="' . esc_attr( $label ) . '" class="wpa-image-option" />';
                    echo '<span class="wpa-image-caption">' . esc_html( $label );
                    if ( $opt_price > 0 ) echo ' <span class="wpa-opt-price">+' . wc_price( $opt_price ) . '</span>';
                    echo '</span></label>';
                }
                echo '</div>';
                break;

            case 'color':
                echo '<div class="wpa-color-group">';
                foreach ( (array) ( $field['options'] ?? [] ) as $opt_key => $opt ) {
                    $opt_price  = isset( $opt['price'] ) ? (float) $opt['price'] : 0;
                    $label      = $opt['label'] ?? '';
                    // Prefer a real color_code, else the plain color. Never let an
                    // empty value blank out the swatch (it used to fall through to #000).
                    $color_code = '';
                    if ( ! empty( $opt['color_code'] ) ) {
                        $color_code = $opt['color_code'];
                    } elseif ( ! empty( $opt['color'] ) ) {
                        $color_code = $opt['color'];
                    }
                    $color_code = esc_attr( $color_code ? $color_code : '#cccccc' );
                    echo '<label class="wpa-color-label" title="' . esc_attr( $label ) . ( $opt_price > 0 ? ' (+' . number_format( $opt_price, 2 ) . ')' : '' ) . '">';
                    echo '<input type="radio" class="wpa-color-radio wpa-price-trigger" name="' . $name . '" value="' . esc_attr( $opt_key ) . '" data-price="' . esc_attr( $opt_price ) . '" ' . $required . ' />';
                    echo '<span class="wpa-color-swatch" style="background:' . $color_code . ';"></span>';
                    echo '<span class="wpa-color-caption">' . esc_html( $label ) . '</span>';
                    if ( $opt_price > 0 ) echo ' <span class="wpa-opt-price">+' . wc_price( $opt_price ) . '</span>';
                    echo '</label>';
                }
                echo '</div>';
                break;
        }

        echo '</div>'; // .wpa-field

    }

    public function wpldp_ajax_upload_file() {
        // Verify nonce
        if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( $_POST['nonce'], 'wpldp_upload_nonce' ) ) {
            wp_send_json_error( [ 'message' => 'Security check failed.' ] );
        }

        $field_key = sanitize_text_field( $_POST['field_key'] ?? '' );

        if ( empty( $_FILES['file']['name'] ) ) {
            wp_send_json_error( [ 'message' => 'No file received.' ] );
        }

        // Define custom upload folder
        $upload_dir  = wp_upload_dir();
        $custom_dir  = $upload_dir['basedir'] . '/dukkan-product-addon';
        $custom_url  = $upload_dir['baseurl'] . '/dukkan-product-addon';

        // Create folder if it doesn't exist
        if ( ! file_exists( $custom_dir ) ) {
            wp_mkdir_p( $custom_dir );
            // Protect folder from direct listing AND stop PHP from ever running
            // here (a leftover .php upload must not be executable).
            file_put_contents( $custom_dir . '/index.php', '<?php // Silence is golden.' );
            file_put_contents(
                $custom_dir . '/.htaccess',
                "php_flag engine off\n<FilesMatch \"\.(php|phtml|php3|php4|php5|php7|phps|pht)$\">\n  Require all denied\n</FilesMatch>\nOptions -Indexes\n"
            );
        }

        // Sanitize filename
        $filename  = sanitize_file_name( $_FILES['file']['name'] );
        $filename  = wp_unique_filename( $custom_dir, $filename );
        $filepath  = $custom_dir . '/' . $filename;
        $file_url  = $custom_url . '/' . $filename;

        // Allowed mime types
        $allowed = [
            'image/jpeg', 'image/png', 'image/gif', 'image/webp',
            'application/pdf',
            'application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.ms-excel',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ];

        // SECURITY: verify the temp file really is an uploaded file and that BOTH
        // its detected mime AND its extension are allow-listed. Mime sniffing
        // alone is spoofable, and text/plain + zip were removed because a .php
        // or .phtml payload can masquerade as either inside uploads/.
        if ( ! is_uploaded_file( $_FILES['file']['tmp_name'] ) ) {
            wp_send_json_error( [ 'message' => 'Invalid upload.' ] );
        }

        $file_type = mime_content_type( $_FILES['file']['tmp_name'] );
        if ( ! in_array( $file_type, $allowed, true ) ) {
            wp_send_json_error( [ 'message' => 'File type not allowed.' ] );
        }

        $ext_whitelist = [ 'jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'doc', 'docx', 'xls', 'xlsx' ];
        $ext = strtolower( pathinfo( (string) $_FILES['file']['name'], PATHINFO_EXTENSION ) );
        if ( ! in_array( $ext, $ext_whitelist, true ) ) {
            wp_send_json_error( [ 'message' => 'File extension not allowed.' ] );
        }

        // Max file size: 5MB
        if ( $_FILES['file']['size'] > 5 * 1024 * 1024 ) {
            wp_send_json_error( [ 'message' => 'File size exceeds 5MB limit.' ] );
        }

        // Move uploaded file
        if ( ! move_uploaded_file( $_FILES['file']['tmp_name'], $filepath ) ) {
            wp_send_json_error( [ 'message' => 'Failed to save file.' ] );
        }

        wp_send_json_success( [
            'url'       => $file_url,
            'filename'  => $filename,
            'mime_type' => $file_type,
        ] );
    }

    // Hide raw addon meta from order details and emails
    public function hide_internal_meta( array $formatted_meta, $item ): array {
        foreach ( $formatted_meta as $key => $meta ) {
            if ( in_array( $meta->key, [ '_wpa_addons', '_wpa_addons_price' ], true ) ) {
                unset( $formatted_meta[ $key ] );
            }
        }
        return $formatted_meta;
    }

    // Save addon data to order items
    public function add_addon_data_to_order_items( $item, string $cart_item_key, array $values, $order ) {
        // if ( empty( $values['wpa_addons'] ) ) return;

        // // Raw data for programmatic access
        // $item->add_meta_data( '_wpa_addons',       $values['wpa_addons'], true );
        // $item->add_meta_data( '_wpa_addons_price', $values['wpa_addons_price'] ?? 0, true );

        // // Human-readable meta shown in admin order screen & emails
        // foreach ( $values['wpa_addons'] as $field_key => $addon ) {
        //     $value_str = $addon['value'] ?? '';
        //     if ( ! empty( $addon['price'] ) ) {
        //         $value_str .= ' (+' . wc_price( $addon['price'] ) . ')';
        //     }
        //     $item->add_meta_data( $addon['label'], $value_str );
        // }
        if ( empty( $values['wpa_addons'] ) ) return;

        // Raw data for programmatic access
        $item->add_meta_data( '_wpa_addons',       $values['wpa_addons'], true );
        $item->add_meta_data( '_wpa_addons_price', $values['wpa_addons_price'] ?? 0, true );

        // Human-readable meta shown in admin order screen & emails
        foreach ( $values['wpa_addons'] as $field_key => $addon ) {

            // For file fields show a clickable link instead of raw URL
            if ( ( $addon['type'] ?? '' ) === 'file' && ! empty( $addon['value'] ) ) {
                $value_str = '<a href="' . esc_url( $addon['value'] ) . '" target="_blank" rel="noopener">View Attachment</a>';
            } else {
                $value_str = $addon['value'] ?? '';
            }

            if ( ! empty( $addon['price'] ) ) {
                $value_str .= ' (+' . wc_price( $addon['price'] ) . ')';
            }

            $item->add_meta_data( $addon['label'], $value_str );
        }
    }

    // Display addon data in cart and checkout
    public function display_addon_data_in_cart( array $item_data, array $cart_item ): array {
        if ( empty( $cart_item['wpa_addons'] ) ) return $item_data;

        foreach ( $cart_item['wpa_addons'] as $addon ) {
            $price_str = ! empty( $addon['price'] ) ? ' (+' . wc_price( $addon['price'] ) . ')' : '';

            // For file fields, show a clickable link instead of the raw URL
            if ( $addon['type'] === 'file' && ! empty( $addon['value'] ) ) {
                $display_value = '<a href="' . esc_url( $addon['value'] ) . '" target="_blank" rel="noopener">View Attachment</a>' . $price_str;
            } else {
                $display_value = esc_html( $addon['value'] ) . $price_str;
            }

            $item_data[] = [
                'key'     => esc_html( $addon['label'] ),
                'value'   => $display_value,
                'display' => $display_value, // WooCommerce uses 'display' key in some contexts
            ];
        }

        return $item_data;
    }
    
    // Add the addon price to the cart item price.
    //
    // IMPORTANT: this hook fires on EVERY totals recalculation (cart update,
    // quantity change, coupon, AJAX refresh, checkout). The original code did
    //   set_price( $product->get_price() + $addons )
    // which reads back the price it already wrote, so the addon was added again
    // on each pass (10 -> 12 -> 14 -> 16 ...) and shoppers were overcharged by
    // an amount that depended on how many times they recalculated.
    //
    // Fix: remember the product's ORIGINAL base price once per cart item and
    // always compute base + addons from that, making the result idempotent.
    public function calculate_addon_price( WC_Cart $cart ) {
        if ( is_admin() && ! defined( 'DOING_AJAX' ) ) return;

        foreach ( $cart->get_cart() as $key => $cart_item ) {
            if ( empty( $cart_item['wpa_addons_price'] ) ) continue;

            $product = isset( $cart_item['data'] ) ? $cart_item['data'] : null;
            if ( ! $product instanceof WC_Product ) continue;

            // Capture the untouched base price the first time we see this item.
            // Stored on the cart item (session-backed) so later passes reuse it.
            if ( ! isset( $cart_item['wpa_base_price'] ) ) {
                $base = (float) $product->get_price();
                $cart->cart_contents[ $key ]['wpa_base_price'] = $base;
            } else {
                $base = (float) $cart_item['wpa_base_price'];
            }

            $product->set_price( $base + (float) $cart_item['wpa_addons_price'] );
        }
    }

    // Restore addon data when cart is loaded from session
    public function get_cart_item_from_session( array $cart_item, array $values ): array {
        if ( isset( $values['wpa_addons'] ) ) {
            $cart_item['wpa_addons']       = $values['wpa_addons'];
            $cart_item['wpa_addons_price'] = $values['wpa_addons_price'] ?? 0;
        }
        // Preserve the cached base price too, otherwise it would be recaptured
        // from an already-addon-inflated price on the next request and the
        // addon would compound again.
        if ( isset( $values['wpa_base_price'] ) ) {
            $cart_item['wpa_base_price'] = (float) $values['wpa_base_price'];
        }
        return $cart_item;
    }

    // Add addon data to cart item
    public function add_addon_data_to_cart_item( array $cart_item_data, int $product_id ): array {
        $groups = $this->get_groups_for_product( $product_id );
        if ( empty( $groups ) ) return $cart_item_data;

        $posted      = isset( $_POST['wpa_fields'] ) ? (array) $_POST['wpa_fields'] : [];
        $saved       = [];
        $total_price = 0.0;

        foreach ( $groups as $group ) {
            foreach ( (array) ( $group['fields'] ?? [] ) as $field_key => $field ) {
                $type  = $field['type'] ?? 'text';
                $entry = [ 'type' => $type, 'label' => $field['title'] ?? $field_key, 'group' => $group['id'] ];

                switch ( $type ) {

                    case 'text':
                    case 'textarea':
                        $val = sanitize_text_field( wp_unslash( (string) ( $posted[ $field_key ] ?? '' ) ) );
                        // Cap the stored value: without this a shopper can push
                        // arbitrarily large strings into cart/session/order meta.
                        if ( function_exists( 'mb_substr' ) ) {
                            $val = mb_substr( $val, 0, 500 );
                        } else {
                            $val = substr( $val, 0, 500 );
                        }
                        if ( $val !== '' ) {
                            $entry['value'] = $val;
                            $entry['price'] = (float) ( $field['price'] ?? 0 );
                            $total_price   += $entry['price'];
                        }
                        break;

                    case 'number':
                        $raw = trim( (string) wp_unslash( $posted[ $field_key ] ?? '' ) );
                        // Must be a real number; negatives are rejected because
                        // they were previously accepted and stored verbatim.
                        if ( '' !== $raw && is_numeric( $raw ) ) {
                            $num = (float) $raw;
                            if ( $num >= 0 ) {
                                $entry['value'] = (float) $num;
                                $entry['price'] = (float) ( $field['price'] ?? 0 );
                                $total_price   += $entry['price'];
                            }
                        }
                        break;

                    case 'date':
                        $raw = trim( (string) wp_unslash( $posted[ $field_key ] ?? '' ) );
                        // Only accept a real YYYY-MM-DD date (what <input type=date> posts).
                        if ( '' !== $raw ) {
                            $dt = DateTime::createFromFormat( 'Y-m-d', $raw );
                            if ( $dt && $dt->format( 'Y-m-d' ) === $raw ) {
                                $entry['value'] = $raw;
                                $entry['price'] = (float) ( $field['price'] ?? 0 );
                                $total_price   += $entry['price'];
                            }
                        }
                        break;
                    // REPLACE the old 'file' case in add_cart_item_data() with this:
                    case 'file':
                        $url = esc_url_raw( trim( (string) wp_unslash( $posted[ $field_key ] ?? '' ) ) );
                        // SECURITY/BILLING: only accept a URL that actually lives in
                        // THIS store's addon upload folder. Previously any string was
                        // accepted and the field price was charged even though nothing
                        // had been uploaded, so a crafted POST got the addon for free
                        // and left the order pointing at an external/unowned file.
                        if ( ! empty( $url ) && $this->is_addon_upload_url( $url ) ) {
                            $entry['value'] = $url;
                            $entry['price'] = (float) ( $field['price'] ?? 0 );
                            $total_price   += $entry['price'];
                        }
                        break;

                    case 'select':
                    case 'radio':
                    case 'image':
                    case 'color':
                        $opt_key = sanitize_text_field( $posted[ $field_key ] ?? '' );
                        if ( isset( $field['options'][ $opt_key ] ) ) {
                            $opt            = $field['options'][ $opt_key ];
                            $entry['value'] = $opt['label'] ?? $opt_key;
                            $entry['price'] = (float) ( $opt['price'] ?? 0 );
                            $total_price   += $entry['price'];
                        }
                        break;

                    case 'checkbox':
                        $selected = (array) ( $posted[ $field_key ] ?? [] );
                        $labels   = [];
                        $cb_price = 0.0;
                        foreach ( $selected as $opt_key => $opt_val ) {
                            $opt_key = sanitize_text_field( $opt_val );
                            if ( isset( $field['options'][ $opt_val ] ) ) {
                                $opt      = $field['options'][ $opt_val ];
                                $labels[] = $opt['label'] ?? $opt_val;
                                $cb_price += (float) ( $opt['price'] ?? 0 );
                            }
                        }
                        if ( ! empty( $labels ) ) {
                            $entry['value'] = implode( ', ', $labels );
                            $entry['price'] = $cb_price;
                            $total_price   += $cb_price;
                        }
                        break;
                }

                if ( isset( $entry['value'] ) ) {
                    $saved[ $field_key ] = $entry;
                }
            }
        }

        if ( ! empty( $saved ) ) {
            $cart_item_data['wpa_addons']       = $saved;
            $cart_item_data['wpa_addons_price'] = $total_price;
            // Unique key so different addon combos are separate cart items
            $cart_item_data['wpa_unique_key']   = md5( wp_json_encode( $saved ) );
        }

        return $cart_item_data;
    }

    /**
     * True when $url points at a file inside this store's addon upload folder
     * (wp-content/uploads/dukkan-product-addon/). Used so a file addon can only
     * be submitted after a genuine upload, and so we never charge for a link we
     * do not host.
     *
     * @param string $url
     * @return bool
     */
    private function is_addon_upload_url( $url ) {
        $uploads = wp_upload_dir();
        $base    = isset( $uploads['baseurl'] ) ? $uploads['baseurl'] : '';
        if ( empty( $base ) ) {
            return false;
        }

        // Must be on this site's uploads base and inside the addon folder.
        $prefix = trailingslashit( $base ) . 'dukkan-product-addon/';
        if ( 0 !== strpos( $url, $prefix ) ) {
            return false;
        }

        // Reject traversal / encoded tricks and anything not a file.
        if ( false !== strpos( $url, '..' ) ) {
            return false;
        }

        $path = wp_parse_url( $url, PHP_URL_PATH );
        if ( empty( $path ) ) {
            return false;
        }

        return (bool) preg_match( '#\.(?:jpe?g|png|gif|webp|pdf|docx?|xlsx?)$#i', $path );
    }

    // Validate addon fields on add to cart
    public function validate_addon_fields( bool $valid, int $product_id, int $quantity ): bool {
        $groups = $this->get_groups_for_product( $product_id );
        if ( empty( $groups ) ) return $valid;

        $posted = isset( $_POST['wpa_fields'] ) ? (array) $_POST['wpa_fields'] : [];
        foreach ( $groups as $group ) {
            foreach ( (array) ( $group['fields'] ?? [] ) as $field_key => $field ) {
                if ( empty( $field['required'] ) ) continue;

                $type = $field['type'] ?? 'text';

                if ( $type === 'checkbox' ) {
                    if ( empty( $posted[ $field_key ] ) ) {
                        wc_add_notice( sprintf( __( 'Please select at least one option for "%s".' ), $field['title'] ), 'error' );
                        $valid = false;
                    }
                } elseif ( in_array( $type, [ 'select', 'radio', 'image', 'color' ], true ) ) {
                    if ( empty( $posted[ $field_key ] ) ) {
                        wc_add_notice( sprintf( __( 'Please select an option for "%s".' ), $field['title'] ), 'error' );
                        $valid = false;
                    }
                } elseif ( $type === 'file' ) {
                    $url = trim( $posted[ $field_key ] ?? '' );
                    if ( empty( $url ) ) {
                        wc_add_notice( sprintf( __( 'Please upload a file for "%s".' ), $field['title'] ), 'error' );
                        $valid = false;
                    }
                } else {
                    if ( trim( $posted[ $field_key ] ?? '' ) === '' ) {
                        wc_add_notice( sprintf( __( '"%s" is required.' ), $field['title'] ), 'error' );
                        $valid = false;
                    }
                }
            }
        }

        return $valid;
    }

}
