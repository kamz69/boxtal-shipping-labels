<?php
/**
 * "Imprimer" button in WooCommerce orders list.
 * Generates label if needed → prints PDF via proxy → marks order completed.
 */
defined( 'ABSPATH' ) || exit;

class BSL_Quick_Actions {

    public static function init() {
        add_filter( 'manage_woocommerce_page_wc-orders_columns', [ __CLASS__, 'add_column' ], 20 );
        add_filter( 'manage_edit-shop_order_columns', [ __CLASS__, 'add_column' ], 20 );
        add_action( 'manage_woocommerce_page_wc-orders_custom_column', [ __CLASS__, 'render_column' ], 10, 2 );
        add_action( 'manage_shop_order_posts_custom_column', [ __CLASS__, 'render_column_legacy' ], 10, 2 );
        add_action( 'wp_ajax_bsl_quick_print', [ __CLASS__, 'ajax_print' ] );
        add_action( 'admin_footer', [ __CLASS__, 'footer_js' ] );
        add_action( 'woocommerce_admin_order_preview_end', [ __CLASS__, 'render_preview_button' ] );
        add_filter( 'woocommerce_admin_order_preview_get_order_details', [ __CLASS__, 'add_preview_data' ], 10, 2 );
    }

    public static function add_column( $cols ) {
        $cols['bsl_print'] = 'Boxtal';
        return $cols;
    }

    public static function render_column( $col, $order ) {
        if ( 'bsl_print' !== $col ) return;
        if ( is_numeric( $order ) ) $order = wc_get_order( $order );
        if ( $order ) self::button( $order );
    }

    public static function render_column_legacy( $col, $post_id ) {
        if ( 'bsl_print' !== $col ) return;
        $order = wc_get_order( $post_id );
        if ( $order ) self::button( $order );
    }

    private static function button( $order ) {
        $carrier = BSL_Settings::get_carrier_for_order( $order );
        if ( ! $carrier ) {
            echo '<span style="color:#999;font-size:11px">—</span>';
            return;
        }
        if ( $order->get_meta( '_bsl_printed', true ) ) {
            echo '<span style="color:green;font-size:12px">✅ Imprimée</span>';
            return;
        }
        echo '<a href="#" class="button button-small bsl-print-btn" data-order="'
            . esc_attr( $order->get_id() ) . '" style="font-size:11px;white-space:nowrap">🖨 Imprimer</a>';
    }

    /* ── Add order ID to preview modal data ── */
    public static function add_preview_data( $data, $order ) {
        $data['bsl_order_id'] = $order->get_id();
        $data['bsl_printed']  = (bool) $order->get_meta( '_bsl_printed', true );
        $data['bsl_has_carrier'] = (bool) BSL_Settings::get_carrier_for_order( $order );
        return $data;
    }

    /* ── Button in order preview modal ── */
    public static function render_preview_button() {
        ?>
        <# if ( data.bsl_has_carrier ) { #>
        <div style="padding:10px 20px;border-top:1px solid #eee">
            <# if ( data.bsl_printed ) { #>
                <span style="color:green;font-size:12px">✅ Bordereau déjà imprimé</span>
            <# } else { #>
                <a href="#" class="button button-primary bsl-print-btn" data-order="{{{data.bsl_order_id}}}" style="width:100%;text-align:center">🖨 Imprimer le bordereau</a>
            <# } #>
        </div>
        <# } #>
        <?php
    }

    /* ── AJAX: generate if needed + return proxy URL + complete order ── */
    public static function ajax_print() {
        check_ajax_referer( 'bsl_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_send_json_error( 'Permission refusée.' );

        $order = wc_get_order( intval( $_POST['order_id'] ?? 0 ) );
        if ( ! $order ) wp_send_json_error( 'Commande introuvable.' );

        $carrier = BSL_Settings::get_carrier_for_order( $order );
        if ( ! $carrier ) wp_send_json_error( 'Aucun transporteur mappé.' );

        $label_url = $order->get_meta( '_bsl_forward_label_url', true );

        // Generate shipping order if needed (reuse auto_generate logic)
        if ( ! $label_url ) {
            if ( ! $order->get_meta( '_bsl_forward_order_id', true ) ) {
                BSL_Ajax::auto_generate( $order->get_id() );
            }

            // Poll for label (webhook delivers it asynchronously)
            for ( $i = 0; $i < 8; $i++ ) {
                sleep( 2 );
                $label_url = get_post_meta( $order->get_id(), '_bsl_forward_label_url', true );
                if ( $label_url ) break;
            }
            if ( ! $label_url ) {
                wp_send_json_error( 'Bordereau en cours de génération. Réessayez dans quelques secondes.' );
            }
        }

        // Mark printed + complete immediately
        $order = wc_get_order( $order->get_id() ); // re-read fresh
        $order->update_meta_data( '_bsl_printed', current_time( 'mysql' ) );
        if ( ! in_array( $order->get_status(), [ 'completed', 'cancelled', 'refunded' ], true ) ) {
            $order->set_status( 'completed', '[Boxtal] Étiquette imprimée — commande terminée.' );
        }
        $order->save();

        // Return proxy URL
        $proxy_url = admin_url( 'admin-ajax.php' ) . '?action=bsl_proxy_pdf&nonce=' . wp_create_nonce( 'bsl_nonce' ) . '&url=' . urlencode( $label_url );
        wp_send_json_success( [ 'url' => $proxy_url ] );
    }

    /* ── JS ── */
    public static function footer_js() {
        $s = get_current_screen();
        if ( ! $s || ! in_array( $s->id, [ 'edit-shop_order', 'woocommerce_page_wc-orders' ], true ) ) return;
        $nonce = wp_create_nonce( 'bsl_nonce' );
        $ajax  = admin_url( 'admin-ajax.php' );
        ?>
        <style>.column-bsl_print{width:120px;text-align:center}</style>
        <script>
        jQuery(function($){
            $(document).on('click','.bsl-print-btn',function(e){
                e.preventDefault();
                var $b=$(this), id=$b.data('order');
                $b.prop('disabled',true).html('⏳…');
                $.post('<?php echo $ajax;?>',{action:'bsl_quick_print',nonce:'<?php echo $nonce;?>',order_id:id},function(r){
                    if(r.success){
                        var iframe = document.getElementById('bsl-print-frame');
                        if (!iframe) {
                            iframe = document.createElement('iframe');
                            iframe.id = 'bsl-print-frame';
                            iframe.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:none;';
                            document.body.appendChild(iframe);
                        }
                        iframe.src = r.data.url;
                        iframe.onload = function() {
                            // Listen for window regaining focus after print dialog closes
                            var printed = false;
                            window.addEventListener('focus', function onFocus() {
                                if (printed) return;
                                printed = true;
                                window.removeEventListener('focus', onFocus);
                                location.reload();
                            });
                            iframe.contentWindow.print();
                        };
                    }else{
                        alert(r.data||'Erreur');
                        $b.prop('disabled',false).html('🖨 Imprimer');
                    }
                }).fail(function(){alert('Erreur réseau');$b.prop('disabled',false).html('🖨 Imprimer');});
            });
        });
        </script>
        <?php
    }
}
