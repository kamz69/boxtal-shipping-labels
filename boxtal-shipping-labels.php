<?php
/**
 * Plugin Name: Boxtal Shipping Labels
 * Plugin URI: https://example.com/boxtal-shipping-labels
 * Description: Génère des étiquettes de transport aller/retour via l'API Boxtal v3.1 depuis les commandes WooCommerce. Compatible HPOS, AST, Boxtal Connect.
 * Version: 1.0.0
 * Author: Custom Dev
 * Text Domain: boxtal-shipping-labels
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * WC requires at least: 8.0
 * WC tested up to: 9.6
 */

defined( 'ABSPATH' ) || exit;

define( 'BSL_VERSION', '1.0.0' );
define( 'BSL_DIR', plugin_dir_path( __FILE__ ) );
define( 'BSL_URL', plugin_dir_url( __FILE__ ) );
define( 'BSL_BASENAME', plugin_basename( __FILE__ ) );

// HPOS compat
add_action( 'before_woocommerce_init', function () {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
    }
} );

// Boot
add_action( 'plugins_loaded', function () {
    if ( ! class_exists( 'WooCommerce' ) ) {
        add_action( 'admin_notices', function () {
            echo '<div class="notice notice-error"><p>Boxtal Shipping Labels nécessite WooCommerce.</p></div>';
        } );
        return;
    }
    require_once BSL_DIR . 'includes/class-bsl-settings.php';
    require_once BSL_DIR . 'includes/class-bsl-api.php';
    require_once BSL_DIR . 'includes/class-bsl-order-metabox.php';
    require_once BSL_DIR . 'includes/class-bsl-ajax.php';
    require_once BSL_DIR . 'includes/class-bsl-webhook.php';
    require_once BSL_DIR . 'includes/class-bsl-quick-actions.php';
    BSL_Settings::init();
    BSL_Order_Metabox::init();
    BSL_Ajax::init();
    BSL_Webhook::init();
    BSL_Quick_Actions::init();

    // Schedule auto-generate with delay (allows other plugins to change status first)
    add_action( 'woocommerce_order_status_processing', [ 'BSL_Ajax', 'schedule_auto_generate' ], 10, 1 );
    add_action( 'bsl_auto_generate_label', [ 'BSL_Ajax', 'auto_generate' ], 10, 1 );
}, 20 );

// Assets
add_action( 'admin_enqueue_scripts', function () {
    $s = get_current_screen();
    if ( ! $s ) return;

    // HPOS: edit order screen can be 'woocommerce_page_wc-orders' or contain 'shop_order'
    $order = in_array( $s->id, [ 'woocommerce_page_wc-orders', 'shop_order' ], true )
             || strpos( $s->id, 'shop_order' ) !== false
             || ( $s->post_type === 'shop_order' );

    $cfg = 'woocommerce_page_boxtal-shipping-labels' === $s->id;
    if ( ! $order && ! $cfg ) return;
    wp_enqueue_style( 'bsl-admin', BSL_URL . 'assets/css/admin.css', [], BSL_VERSION );
    if ( $order ) {
        wp_enqueue_script( 'bsl-admin', BSL_URL . 'assets/js/admin.js', [ 'jquery' ], BSL_VERSION, true );
        wp_localize_script( 'bsl-admin', 'bsl', [
            'ajax' => admin_url( 'admin-ajax.php' ),
            'nonce' => wp_create_nonce( 'bsl_nonce' ),
        ] );
    }
} );

// Settings link
add_filter( 'plugin_action_links_' . BSL_BASENAME, function ( $l ) {
    array_unshift( $l, '<a href="' . admin_url( 'admin.php?page=boxtal-shipping-labels' ) . '">Réglages</a>' );
    return $l;
} );
