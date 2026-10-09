<?php
defined( 'ABSPATH' ) || exit;

class BSL_Ajax {

    public static function init() {
        add_action( 'wp_ajax_bsl_generate_label', [ __CLASS__, 'generate' ] );
        add_action( 'wp_ajax_bsl_mark_printed', [ __CLASS__, 'mark_printed' ] );
        add_action( 'wp_ajax_bsl_check_label', [ __CLASS__, 'check_label' ] );
        add_action( 'wp_ajax_bsl_proxy_pdf', [ __CLASS__, 'proxy_pdf' ] );
        add_action( 'wp_ajax_bsl_create_subscriptions', [ __CLASS__, 'create_subscriptions' ] );
        add_action( 'wp_ajax_bsl_refresh_subscriptions', [ __CLASS__, 'refresh_subscriptions' ] );
    }

    /* ─── Check if label is ready (polling) ────────────── */
    public static function check_label() {
        check_ajax_referer( 'bsl_nonce', 'nonce' );
        $order = wc_get_order( intval( $_POST['order_id'] ?? 0 ) );
        if ( ! $order ) wp_send_json_error();

        $type   = sanitize_text_field( $_POST['type'] ?? 'forward' );
        $prefix = ( $type === 'return' ) ? '_bsl_return_' : '_bsl_forward_';
        $label  = get_post_meta( $order->get_id(), $prefix . 'label_url', true );
        wp_send_json_success( [ 'ready' => ! empty( $label ) ] );
    }

    /* ─── Mark order as printed + complete ────────────── */
    public static function mark_printed() {
        check_ajax_referer( 'bsl_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_send_json_error( 'Permission refusée.' );

        $order = wc_get_order( intval( $_POST['order_id'] ?? 0 ) );
        if ( ! $order ) wp_send_json_error( 'Commande introuvable.' );

        if ( ! $order->get_meta( '_bsl_printed', true ) ) {
            $order->update_meta_data( '_bsl_printed', current_time( 'mysql' ) );
            if ( ! in_array( $order->get_status(), [ 'completed', 'cancelled', 'refunded' ], true ) ) {
                $order->set_status( 'completed', '[Boxtal] Étiquette imprimée — commande terminée.' );
            }
            $order->save();
        }
        wp_send_json_success();
    }

    /* ─── Proxy PDF: serve Boxtal PDF inline from our domain ── */
    public static function proxy_pdf() {
        if ( ! isset( $_GET['nonce'] ) || ! wp_verify_nonce( $_GET['nonce'], 'bsl_nonce' ) ) {
            wp_die( 'Forbidden', 403 );
        }
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Forbidden', 403 );

        $url = esc_url_raw( $_GET['url'] ?? '' );
        if ( ! $url || strpos( $url, 'boxtal.com' ) === false ) {
            wp_die( 'Invalid URL', 400 );
        }

        $response = wp_remote_get( $url, [ 'timeout' => 30 ] );
        if ( is_wp_error( $response ) ) wp_die( 'Download failed', 502 );

        $body = wp_remote_retrieve_body( $response );
        header( 'Content-Type: application/pdf' );
        header( 'Content-Disposition: inline; filename="bordereau.pdf"' );
        header( 'Content-Length: ' . strlen( $body ) );
        header( 'Cache-Control: no-cache' );
        echo $body;
        exit;
    }

    /* ─── Create webhook subscriptions at Boxtal ─────── */
    public static function create_subscriptions() {
        check_ajax_referer( 'bsl_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_send_json_error( 'Permission refusée.' );

        $secret = get_option( 'bsl_webhook_secret', '' );
        if ( ! $secret ) {
            $secret = wp_generate_password( 32, false );
            update_option( 'bsl_webhook_secret', $secret );
        }

        $callback_url = rest_url( 'bsl/v1/webhook' );
        $events  = [ 'DOCUMENT_CREATED', 'TRACKING_CHANGED' ];
        $results = [];
        $errors  = [];

        // Fetch existing to avoid duplicates
        $existing = BSL_Api::list_subscriptions();
        $existing_types = [];
        if ( $existing['success'] && ! empty( $existing['data']['content'] ) ) {
            foreach ( $existing['data']['content'] as $sub ) {
                if ( ( $sub['status'] ?? '' ) === 'ACTIVE' && ( $sub['callbackUrl'] ?? '' ) === $callback_url ) {
                    $existing_types[] = $sub['eventType'] ?? '';
                }
            }
        }

        foreach ( $events as $event ) {
            if ( in_array( $event, $existing_types, true ) ) {
                $results[] = $event . ' : déjà active';
                continue;
            }
            $resp = BSL_Api::create_subscription( $event, $callback_url, $secret );
            if ( $resp['success'] ) {
                $results[] = $event . ' : créée ✅';
            } else {
                $errors[] = $event . ' : ' . ( $resp['error'] ?? 'erreur' );
            }
        }

        self::store_subscription_data();
        if ( $errors ) wp_send_json_error( implode( ' | ', $errors ) );
        wp_send_json_success( [ 'message' => implode( ' — ', $results ) ] );
    }

    /* ─── Refresh subscription status ──────────────────── */
    public static function refresh_subscriptions() {
        check_ajax_referer( 'bsl_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_send_json_error( 'Permission refusée.' );
        self::store_subscription_data();
        wp_send_json_success();
    }

    private static function store_subscription_data() {
        $resp = BSL_Api::list_subscriptions();
        if ( $resp['success'] && isset( $resp['data']['content'] ) ) {
            update_option( 'bsl_subscriptions_data', $resp['data']['content'] );
        }
    }

    /* ─── Schedule auto-generate with delay ──────────── */
    public static function schedule_auto_generate( $order_id ) {
        if ( ! wp_next_scheduled( 'bsl_auto_generate_label', [ $order_id ] ) ) {
            wp_schedule_single_event( time() + 60, 'bsl_auto_generate_label', [ $order_id ] );
        }
    }

    /* ─── Auto-generate label (called by cron after delay) ── */
    public static function auto_generate( $order_id ) {
        $order = wc_get_order( $order_id );
        if ( ! $order ) return;

        // Only generate if still in "processing"
        if ( $order->get_status() !== 'processing' ) return;

        // Skip if already generated
        if ( $order->get_meta( '_bsl_forward_order_id', true ) ) return;

        // Atomic database lock (INSERT IGNORE is truly atomic in MySQL)
        global $wpdb;
        $lock_key = 'bsl_auto_gen_' . $order_id;
        $locked = $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $lock_key, time()
        ) );
        if ( ! $locked ) return; // Another process already has the lock

        // Re-check with fresh read after acquiring lock
        $order = wc_get_order( $order_id );
        if ( $order->get_meta( '_bsl_forward_order_id', true ) ) {
            delete_option( $lock_key );
            return;
        }

        // Skip if no carrier mapped
        $carrier = BSL_Settings::get_carrier_for_order( $order );
        if ( ! $carrier ) {
            delete_option( $lock_key );
            return;
        }

        // Single colis with auto-calculated weight
        $result = BSL_Api::create_shipping_order( $order, $carrier, false );
        if ( ! $result['success'] ) {
            $order->add_order_note( '[Boxtal] Erreur génération auto : ' . $result['error'] );
            $order->save();
            delete_option( $lock_key );
            return;
        }

        $boxtal_id = $result['data']['content']['id'] ?? '';
        $status    = $result['data']['content']['status'] ?? '';

        $order->update_meta_data( '_bsl_forward_order_id', $boxtal_id );
        $order->update_meta_data( '_bsl_forward_status', $status );
        $order->update_meta_data( '_bsl_forward_carrier', $carrier );
        $order->update_meta_data( '_bsl_forward_nb_colis', 1 );

        self::fetch_and_save_tracking( $order, $boxtal_id );

        $order->add_order_note( sprintf(
            '[Boxtal] Étiquette aller générée automatiquement — Ref: %s — Transporteur: %s',
            $boxtal_id, $carrier
        ) );

        $order->save();
        delete_option( $lock_key );
    }

    /* ─── Generate shipping order ─────────────────────── */
    public static function generate() {
        check_ajax_referer( 'bsl_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_send_json_error( 'Permission refusée.' );

        $order_id = intval( $_POST['order_id'] ?? 0 );
        $type     = sanitize_text_field( $_POST['type'] ?? 'forward' );
        $order    = wc_get_order( $order_id );
        if ( ! $order ) wp_send_json_error( 'Commande introuvable.' );

        $carrier = BSL_Settings::get_carrier_for_order( $order );
        if ( ! $carrier ) wp_send_json_error( 'Aucun transporteur Boxtal mappé pour cette méthode d\'expédition.' );

        $is_return      = ( $type === 'return' );
        $is_reship      = ( $type === 'reship' );
        $is_reship_multi = ( $type === 'reship-multi' );

        // Use return carrier code if configured
        if ( $is_return ) {
            $return_carrier = BSL_Settings::get_return_carrier_for_order( $order );
            if ( $return_carrier ) $carrier = $return_carrier;
        }

        // Reship: archive previous shipment, save and return immediately
        if ( $is_reship || $is_reship_multi ) {
            self::archive_shipment( $order, $is_reship_multi );
            $order->save();
            wp_send_json_success( [
                'message' => 'Ancienne expédition archivée. Rechargez la page pour générer une nouvelle étiquette.',
                'reload'  => true,
            ] );
        }

        $meta_prefix = $is_return ? '_bsl_return_' : '_bsl_forward_';

        // Block if already exists
        if ( $order->get_meta( $meta_prefix . 'order_id', true ) ) {
            wp_send_json_error( 'Une commande d\'expédition ' . ( $is_return ? 'retour' : 'aller' ) . ' existe déjà.' );
        }

        // Collect package weights
        $package_weights = [];
        if ( ! empty( $_POST['package_weights'] ) && is_array( $_POST['package_weights'] ) ) {
            foreach ( $_POST['package_weights'] as $w ) {
                $w = floatval( $w );
                if ( $w > 0 ) $package_weights[] = $w;
            }
        }
        if ( $is_return && ! empty( $_POST['return_weight'] ) ) {
            $rw = floatval( $_POST['return_weight'] );
            if ( $rw > 0 ) $package_weights = [ $rw ];
        }

        $nb_colis = max( count( $package_weights ), 1 );

        // Call Boxtal API
        $result = BSL_Api::create_shipping_order( $order, $carrier, $is_return, $package_weights );
        if ( ! $result['success'] ) {
            $order->add_order_note( '[Boxtal] Erreur : ' . $result['error'] );
            wp_send_json_error( $result['error'] );
        }

        $boxtal_id = $result['data']['content']['id'] ?? '';
        $status    = $result['data']['content']['status'] ?? '';

        // Save meta
        $order->update_meta_data( $meta_prefix . 'order_id', $boxtal_id );
        $order->update_meta_data( $meta_prefix . 'status', $status );
        $order->update_meta_data( $meta_prefix . 'carrier', $carrier );
        $order->update_meta_data( $meta_prefix . 'nb_colis', $nb_colis );

        // Fetch tracking
        if ( ! $is_return && $boxtal_id ) {
            self::fetch_and_save_tracking( $order, $boxtal_id );
        }

        $colis_info = $nb_colis > 1 ? ' — ' . $nb_colis . ' colis' : '';
        $order->add_order_note( sprintf(
            '[Boxtal] Étiquette %s créée — Ref: %s — Transporteur: %s%s',
            $is_return ? 'retour' : 'aller',
            $boxtal_id, $carrier, $colis_info
        ) );

        // Mark as completed if requested
        if ( ( $_POST['mark_completed'] ?? '0' ) === '1'
             && ! in_array( $order->get_status(), [ 'completed', 'cancelled', 'refunded' ], true ) ) {
            $order->set_status( 'completed', '[Boxtal] Commande terminée après génération de l\'étiquette.' );
        }

        $order->save();

        wp_send_json_success( [
            'boxtal_id' => $boxtal_id,
            'status'    => $status,
            'nb_colis'  => $nb_colis,
            'message'   => sprintf( 'Commande créée (%d colis). Bordereau en attente…', $nb_colis ),
        ] );
    }

    /* ─── Archive previous shipment for reship ─────────── */
    private static function archive_shipment( $order, $clear_ast = false ) {
        $prev_id = $order->get_meta( '_bsl_forward_order_id', true );
        if ( ! $prev_id ) return;

        $history = $order->get_meta( '_bsl_shipment_history', true );
        if ( ! is_array( $history ) ) $history = [];

        $prev_ast = $order->get_meta( '_wc_shipment_tracking_items', true );
        $archived_nums = [];
        if ( is_array( $prev_ast ) ) {
            foreach ( $prev_ast as $t ) {
                if ( ! empty( $t['tracking_number'] ) ) $archived_nums[] = $t['tracking_number'];
            }
        }

        $history[] = [
            'boxtal_id'       => $prev_id,
            'label_url'       => $order->get_meta( '_bsl_forward_label_url', true ),
            'carrier'         => $order->get_meta( '_bsl_forward_carrier', true ),
            'nb_colis'        => $order->get_meta( '_bsl_forward_nb_colis', true ),
            'tracking_number' => $order->get_meta( '_bsl_tracking_number', true ),
            'tracking_url'    => $order->get_meta( '_bsl_tracking_url', true ),
            'tracking_items'  => $prev_ast,
            'archived_at'     => current_time( 'mysql' ),
            'reason'          => $clear_ast ? 'reship-multi' : 'reship',
        ];
        $prev_nb = $order->get_meta( '_bsl_forward_nb_colis', true ) ?: '1';
        $order->update_meta_data( '_bsl_shipment_history', $history );

        // Clear forward meta
        $keys = [ '_bsl_forward_order_id', '_bsl_forward_label_url', '_bsl_forward_status',
                  '_bsl_forward_carrier', '_bsl_forward_nb_colis',
                  '_bsl_tracking_number', '_bsl_tracking_url' ];

        // Multi-colis reship: also clear AST items
        if ( $clear_ast ) {
            $keys[] = '_wc_shipment_tracking_items';
        }

        foreach ( $keys as $key ) {
            $order->delete_meta_data( $key );
        }

        $order->add_order_note( sprintf(
            '[Boxtal] Réexpédition %s — Ancienne expédition archivée (ref: %s, %s colis, suivi: %s)',
            $clear_ast ? 'multi-colis' : 'un colis',
            $prev_id,
            $prev_nb,
            ! empty( $archived_nums ) ? implode( ', ', $archived_nums ) : 'N/A'
        ) );
    }

    /* ─── Fetch tracking and save to AST ───────────────── */
    public static function fetch_and_save_tracking( $order, $boxtal_id ) {
        $track = BSL_Api::get_tracking( $boxtal_id );
        if ( ! $track['success'] || empty( $track['data']['content'] ) ) return;

        $carrier_name = self::resolve_carrier_name( $order->get_meta( '_bsl_forward_carrier', true ) );
        $existing = $order->get_meta( '_wc_shipment_tracking_items', true );
        if ( ! is_array( $existing ) ) $existing = [];

        foreach ( $track['data']['content'] as $pkg ) {
            $number = $pkg['trackingNumber'] ?? '';
            $url    = $pkg['packageTrackingUrl'] ?? '';
            if ( ! $number ) continue;

            if ( ! $order->get_meta( '_bsl_tracking_number', true ) ) {
                $order->update_meta_data( '_bsl_tracking_number', $number );
                $order->update_meta_data( '_bsl_tracking_url', $url );
            }

            $found = false;
            foreach ( $existing as $ex ) {
                if ( ( $ex['tracking_number'] ?? '' ) === $number ) { $found = true; break; }
            }
            if ( ! $found ) {
                $existing[] = [
                    'tracking_provider'    => $carrier_name,
                    'custom_tracking_provider' => '',
                    'custom_tracking_link' => $url,
                    'tracking_number'      => $number,
                    'date_shipped'         => current_time( 'timestamp' ),
                    'tracking_id'          => md5( $number . $carrier_name ),
                ];
            }
        }
        $order->update_meta_data( '_wc_shipment_tracking_items', $existing );
    }

    /* ─── Map Boxtal operator code to carrier name ─────── */
    public static function resolve_carrier_name( $code ) {
        $map = [
            'MONR' => 'Mondial Relay', 'POFR' => 'Colissimo', 'CHRP' => 'Chronopost',
            'UPSE' => 'UPS', 'DHLE' => 'DHL Express', 'TNTE' => 'TNT Express',
            'SOGP' => 'Relais Colis', 'FEDX' => 'FedEx', 'DPDE' => 'DPD', 'GFRA' => 'GLS',
        ];
        $operator = explode( '-', $code )[0] ?? '';
        return $map[ $operator ] ?? $code;
    }
}
