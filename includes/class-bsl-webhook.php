<?php
defined( 'ABSPATH' ) || exit;

class BSL_Webhook {

    public static function init() {
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
    }

    public static function register_routes() {
        register_rest_route( 'bsl/v1', '/webhook', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'handle' ],
            'permission_callback' => '__return_true',
        ] );
    }

    public static function handle( WP_REST_Request $request ) {
        $body   = $request->get_body();
        $data   = json_decode( $body, true );
        $secret = get_option( 'bsl_webhook_secret', '' );

        // Verify HMAC signature if secret is configured
        if ( $secret ) {
            $sig = $request->get_header( 'x-bxt-signature' );
            $expected = hash_hmac( 'sha256', $body, $secret );
            if ( ! hash_equals( $expected, $sig ?? '' ) ) {
                return new WP_REST_Response( [ 'error' => 'Invalid signature' ], 403 );
            }
        }

        $type              = $data['type'] ?? '';
        $shipping_order_id = $data['shippingOrderId'] ?? '';
        $external_id       = $data['shipmentExternalId'] ?? '';

        if ( ! $shipping_order_id ) {
            return new WP_REST_Response( [ 'error' => 'Missing shippingOrderId' ], 400 );
        }

        // Find the WooCommerce order
        $order = null;
        if ( $external_id ) {
            $order = wc_get_order( intval( $external_id ) );
        }

        // Fallback: search by meta
        if ( ! $order ) {
            $order = self::find_order_by_boxtal_id( $shipping_order_id );
        }

        if ( ! $order ) {
            return new WP_REST_Response( [ 'status' => 'order_not_found' ], 200 );
        }

        // Determine if this is forward or return
        $meta_prefix = '_bsl_forward_';
        $raw_return = $order->get_meta( '_bsl_return_order_id', true );
        if ( $raw_return === $shipping_order_id || ( $raw_return && strpos( $raw_return, $shipping_order_id ) !== false ) ) {
            $meta_prefix = '_bsl_return_';
        }

        switch ( $type ) {
            case 'DOCUMENT_CREATED':
                self::handle_document( $order, $data, $meta_prefix, $shipping_order_id );
                $order->save();
                break;
            case 'TRACKING_CHANGED':
                // handle_tracking does its own fresh read + save for HPOS compatibility
                self::handle_tracking( $order, $data, $meta_prefix );
                break;
        }

        return new WP_REST_Response( [ 'status' => 'ok' ], 200 );
    }

    /* ─── Handle document created ──────────────────────── */
    private static function handle_document( $order, $data, $prefix, $shipping_order_id ) {
        $nb_colis   = intval( $order->get_meta( $prefix . 'nb_colis', true ) ) ?: 1;
        $type_label = ( $prefix === '_bsl_return_' ) ? 'retour' : 'aller';

        // Fetch documents from API (more reliable than webhook payload)
        $doc_result = BSL_Api::get_documents( $shipping_order_id );
        $api_docs   = $doc_result['success'] ? ( $doc_result['data']['content'] ?? [] ) : [];

        // Collect ALL label URLs
        $label_urls = [];
        foreach ( $api_docs as $doc ) {
            if ( ( $doc['type'] ?? '' ) === 'LABEL' && ! empty( $doc['url'] ) ) {
                $label_urls[] = $doc['url'];
            }
        }

        // Fallback to webhook payload
        if ( empty( $label_urls ) ) {
            $webhook_docs = $data['payload']['documents'] ?? [];
            foreach ( $webhook_docs as $doc ) {
                if ( ( $doc['type'] ?? '' ) === 'LABEL' && ! empty( $doc['url'] ) ) {
                    $label_urls[] = $doc['url'];
                }
            }
        }

        if ( ! empty( $label_urls ) ) {
            if ( count( $label_urls ) > 1 ) {
                $order->update_meta_data( $prefix . 'label_url', wp_json_encode( $label_urls ) );
            } else {
                $order->update_meta_data( $prefix . 'label_url', $label_urls[0] );
            }

            $colis_txt = $nb_colis > 1 ? ' (' . $nb_colis . ' colis, ' . count( $label_urls ) . ' bordereau(x))' : '';
            $order->add_order_note( sprintf(
                '[Boxtal] Bordereau %s disponible%s',
                $type_label,
                $colis_txt
            ) );
        }
    }

    /* ─── Handle tracking changed ────────────────────── */
    private static function handle_tracking( $order, $data, $prefix ) {
        $trackings = $data['payload']['trackings'] ?? [];
        if ( empty( $trackings ) ) return;

        // Don't add return tracking to AST
        if ( $prefix === '_bsl_return_' ) return;

        $order_id = $order->get_id();

        // Re-read order fresh to get latest meta (avoids stale cache from concurrent webhooks)
        $order = wc_get_order( $order_id );
        if ( ! $order ) return;

        $carrier_code = $order->get_meta( $prefix . 'carrier', true );
        $carrier_name = BSL_Ajax::resolve_carrier_name( $carrier_code );
        $operator     = explode( '-', $carrier_code )[0] ?? '';

        $existing = $order->get_meta( '_wc_shipment_tracking_items', true );
        if ( ! is_array( $existing ) ) $existing = [];

        $existing_numbers = array_map( function( $t ) {
            return $t['tracking_number'] ?? '';
        }, $existing );

        $new_numbers = [];

        foreach ( $trackings as $pkg ) {
            $number     = $pkg['trackingNumber'] ?? '';
            $package_id = $pkg['packageId'] ?? '';
            $url        = $pkg['packageTrackingUrl'] ?? '';

            $candidates = array_filter( array_unique( [ $number, $package_id ] ) );

            foreach ( $candidates as $tracking_num ) {
                if ( in_array( $tracking_num, $existing_numbers, true ) ) continue;
                if ( in_array( $tracking_num, $new_numbers, true ) ) continue;

                $track_url = '';
                if ( $tracking_num === $package_id && $url ) {
                    // packageTrackingUrl corresponds to packageId
                    $track_url = $url;
                } elseif ( $url && $package_id ) {
                    // For other candidates, build URL by replacing packageId with this tracking number
                    $track_url = str_replace( $package_id, $tracking_num, $url );
                } elseif ( $operator === 'POFR' ) {
                    $track_url = 'https://www.laposte.fr/outils/suivre-vos-envois?code=' . $tracking_num;
                }

                if ( ! $order->get_meta( '_bsl_tracking_number', true ) ) {
                    $order->update_meta_data( '_bsl_tracking_number', $tracking_num );
                    $order->update_meta_data( '_bsl_tracking_url', $track_url );
                }

                $existing[] = [
                    'tracking_provider'        => $carrier_name,
                    'custom_tracking_provider' => '',
                    'custom_tracking_link'     => $track_url,
                    'tracking_number'          => $tracking_num,
                    'date_shipped'             => current_time( 'timestamp' ),
                    'tracking_id'              => md5( $tracking_num . $carrier_name ),
                ];
                $existing_numbers[] = $tracking_num;
                $new_numbers[]      = $tracking_num;
            }
        }

        $order->update_meta_data( '_wc_shipment_tracking_items', $existing );

        if ( ! empty( $new_numbers ) ) {
            $status = $trackings[0]['status'] ?? '';
            $msg    = $trackings[0]['message'] ?? '';
            $order->add_order_note( sprintf(
                '[Boxtal] Suivi mis à jour — %s : %s — %d N° : %s',
                $status,
                $msg,
                count( $new_numbers ),
                implode( ', ', $new_numbers )
            ) );
        }

        $order->save();
    }

    /* ─── Find order by Boxtal shipping order ID ─────── */
    private static function find_order_by_boxtal_id( $boxtal_id ) {
        $orders = wc_get_orders( [
            'meta_key'   => '_bsl_forward_order_id',
            'meta_value' => $boxtal_id,
            'limit'      => 1,
        ] );
        if ( $orders ) return $orders[0];

        $orders = wc_get_orders( [
            'meta_key'   => '_bsl_return_order_id',
            'meta_value' => $boxtal_id,
            'limit'      => 1,
        ] );
        return $orders ? $orders[0] : null;
    }
}
