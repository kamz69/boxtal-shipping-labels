<?php
/**
 * Boxtal API v3.1 client.
 *
 * Endpoints used:
 *   POST /iam/account-app/token          → get bearer token
 *   POST /shipping/v3.1/shipping-order   → create shipping order
 *   GET  /shipping/v3.1/shipping-order/{id}                → get order
 *   GET  /shipping/v3.1/shipping-order/{id}/shipping-document → get labels
 *   GET  /shipping/v3.1/shipping-order/{id}/tracking        → get tracking
 *   POST /shipping/v3.1/subscription     → subscribe to webhooks
 *
 * Auth: Basic Auth (accessKey:secretKey) or Bearer token.
 */

defined( 'ABSPATH' ) || exit;

class BSL_Api {

    /* ─── Base URL ────────────────────────────────────── */
    public static function base_url() {
        return get_option( 'bsl_test_mode' )
            ? 'https://api.boxtal.build'
            : 'https://api.boxtal.com';
    }

    /* ─── Auth header (Basic) ─────────────────────────── */
    private static function auth_header() {
        $ak = get_option( 'bsl_api_access_key', '' );
        $sk = get_option( 'bsl_api_secret_key', '' );
        return 'Basic ' . base64_encode( $ak . ':' . $sk );
    }

    /* ─── Generic request ─────────────────────────────── */
    private static function request( $method, $path, $body = null, $query = [] ) {
        $url = self::base_url() . $path;
        if ( $query ) {
            $url .= '?' . http_build_query( $query );
        }

        $args = [
            'method'  => $method,
            'timeout' => 30,
            'headers' => [
                'Authorization' => self::auth_header(),
                'Content-Type'  => 'application/json',
                'Accept'        => 'application/json',
            ],
        ];
        if ( $body !== null ) {
            $args['body'] = wp_json_encode( $body );
        }

        $resp = wp_remote_request( $url, $args );

        if ( is_wp_error( $resp ) ) {
            return [ 'success' => false, 'error' => $resp->get_error_message() ];
        }

        $code = wp_remote_retrieve_response_code( $resp );
        $data = json_decode( wp_remote_retrieve_body( $resp ), true );

        if ( $code >= 200 && $code < 300 ) {
            return [ 'success' => true, 'data' => $data ];
        }

        // Build readable error
        $error_msg = 'HTTP ' . $code;
        if ( ! empty( $data['errors'] ) ) {
            $parts = [];
            foreach ( $data['errors'] as $e ) {
                $msg = $e['code'] ?? 'Unknown';
                if ( ! empty( $e['parameters'] ) ) {
                    foreach ( $e['parameters'] as $p ) {
                        $msg .= ' → ' . ( $p['field'] ?? '' ) . ' ' . ( $p['code'] ?? '' );
                    }
                }
                $parts[] = $msg;
            }
            $error_msg .= ': ' . implode( ' | ', $parts );
        }
        return [ 'success' => false, 'error' => $error_msg, 'data' => $data ];
    }

    /* ─── Parse carrier code ─────────────────────────── */
    private static function parse_carrier( $code ) {
        $p = explode( '-', $code, 2 );
        return [ 'operator' => $p[0] ?? '', 'service' => $p[1] ?? '' ];
    }

    /* ─── Relay point codes that require pickup/dropoff ─ */
    private static $relay_carriers = [
        'MONR-CpourToi',
        'MONR-CpourToiEurope',
        'POFR-ColissimoPickupStation',
        'POFR-ColissimoPickupStationInternational',
        'CHRP-Chrono2ShopDirect',
        'CHRP-Chrono2ShopEurope',
        'BMON-Relais',
        'BMON-DomicileEurope',

    ];

    public static function is_relay_carrier( $code ) {
        return in_array( $code, self::$relay_carriers, true );
    }

    /* ─── Get relay point from Boxtal Connect meta ───── */
    private static function get_relay_code( $order ) {
        // Boxtal Connect stores relay point data in multiple possible meta keys
        // Try all known locations

        // 1. bw_parcel_point (JSON object with code, name, address, etc.)
        $json = $order->get_meta( 'bw_parcel_point', true );
        if ( $json ) {
            $d = is_string( $json ) ? json_decode( $json, true ) : (array) $json;
            if ( ! empty( $d['code'] ) ) return (string) $d['code'];
            if ( ! empty( $d['parcelPoint']['code'] ) ) return (string) $d['parcelPoint']['code'];
        }

        // 2. bw_parcel_point_code (simple string)
        $code = $order->get_meta( 'bw_parcel_point_code', true );
        if ( $code ) return (string) $code;

        // 3. Underscore prefixed variants
        $json = $order->get_meta( '_bw_parcel_point', true );
        if ( $json ) {
            $d = is_string( $json ) ? json_decode( $json, true ) : (array) $json;
            if ( ! empty( $d['code'] ) ) return (string) $d['code'];
            if ( ! empty( $d['parcelPoint']['code'] ) ) return (string) $d['parcelPoint']['code'];
        }

        $code = $order->get_meta( '_bw_parcel_point_code', true );
        if ( $code ) return (string) $code;

        // 4. Boxtal Connect network-specific metas (some versions)
        $code = $order->get_meta( '_parcel_point_code', true );
        if ( $code ) return (string) $code;

        $code = $order->get_meta( 'parcel_point_code', true );
        if ( $code ) return (string) $code;

        return '';
    }

    /* ─── Sanitize string for Boxtal API ────────────── */
    private static function sanitize_api_string( $str ) {
        if ( ! $str ) return $str;

        // Replace curly apostrophes / quotes with space
        $str = str_replace( [ "\u{2019}", "\u{2018}", "\u{201C}", "\u{201D}", "'", "\xC2\xB4" ], ' ', $str );

        // Transliterate accented characters to ASCII (é→e, ë→e, ü→u, ç→c, etc.)
        if ( function_exists( 'iconv' ) ) {
            $converted = @iconv( 'UTF-8', 'ASCII//TRANSLIT//IGNORE', $str );
            if ( $converted !== false ) {
                $str = $converted;
            }
        }

        // Remove any remaining non-ASCII characters
        $str = preg_replace( '/[^\x20-\x7E]/', '', $str );

        // Collapse multiple spaces
        $str = preg_replace( '/\s+/', ' ', trim( $str ) );

        return $str;
    }

    /* ─── Build Address object (API v3 schema) ────────── */
    private static function build_address( $type, $contact, $location, $additional = '' ) {
        $addr = [
            'type'    => $type,
            'contact' => $contact,
            'location' => $location,
        ];
        if ( $additional ) {
            $addr['additionalInformation'] = $additional;
        }
        return $addr;
    }

    /* ─── Build sender address from settings ──────────── */
    private static function sender_address() {
        $type = get_option( 'bsl_sender_type', 'entreprise' ) === 'entreprise' ? 'BUSINESS' : 'RESIDENTIAL';

        $contact = [
            'firstName' => self::sanitize_api_string( get_option( 'bsl_sender_firstname', '' ) ),
            'lastName'  => self::sanitize_api_string( get_option( 'bsl_sender_lastname', '' ) ),
            'email'     => get_option( 'bsl_sender_email', '' ),
            'phone'     => get_option( 'bsl_sender_phone', '' ),
        ];
        $company = get_option( 'bsl_sender_company', '' );
        if ( $company ) $contact['company'] = self::sanitize_api_string( $company );

        $location = [
            'street'         => self::sanitize_api_string( get_option( 'bsl_sender_address', '' ) ),
            'city'           => self::sanitize_api_string( get_option( 'bsl_sender_city', '' ) ),
            'postalCode'     => get_option( 'bsl_sender_zipcode', '' ),
            'countryIsoCode' => get_option( 'bsl_sender_country', 'FR' ),
        ];

        return self::build_address( $type, $contact, $location );
    }

    /* ─── Build recipient address from order ──────────── */
    private static function recipient_address( $order ) {
        $contact = [
            'firstName' => self::sanitize_api_string( $order->get_shipping_first_name() ),
            'lastName'  => self::sanitize_api_string( $order->get_shipping_last_name() ),
            'email'     => $order->get_billing_email(),
            'phone'     => $order->get_billing_phone(),
        ];
        $company = $order->get_shipping_company();
        if ( $company ) $contact['company'] = self::sanitize_api_string( $company );

        $street = self::sanitize_api_string( $order->get_shipping_address_1() );
        $addr2  = self::sanitize_api_string( $order->get_shipping_address_2() );
        $city   = self::sanitize_api_string( $order->get_shipping_city() );

        $location = [
            'street'         => $street,
            'city'           => $city,
            'postalCode'     => $order->get_shipping_postcode(),
            'countryIsoCode' => $order->get_shipping_country(),
        ];

        $additional = $addr2 ?: '';
        $type = $company ? 'BUSINESS' : 'RESIDENTIAL';

        return self::build_address( $type, $contact, $location, $additional );
    }

    /* ─── Calculate total weight ─────────────────────── */
    private static function calc_weight( $order ) {
        $w = 0;
        foreach ( $order->get_items() as $item ) {
            $product = $item->get_product();
            if ( $product && $product->get_weight() ) {
                $w += floatval( $product->get_weight() ) * $item->get_quantity();
            }
        }
        return $w > 0 ? $w : floatval( get_option( 'bsl_default_weight', 1 ) );
    }

    /* ─── Next business day ──────────────────────────── */
    private static function next_business_day() {
        $d = new DateTime( 'now', new DateTimeZone( 'Europe/Paris' ) );
        $d->modify( '+1 day' );
        while ( in_array( $d->format( 'N' ), [ '6', '7' ] ) ) {
            $d->modify( '+1 day' );
        }
        return $d->format( 'Y-m-d' );
    }

    /* =================================================================
     *  CREATE SHIPPING ORDER (aller ou retour)
     *  POST /shipping/v3.1/shipping-order
     * ================================================================ */
    public static function create_shipping_order( $order, $carrier_code, $is_return = false, $package_weights = [] ) {

        // From / To
        if ( $is_return ) {
            $from = self::recipient_address( $order );
            $to   = self::sender_address();
        } else {
            $from = self::sender_address();
            $to   = self::recipient_address( $order );
        }

        // Total items value
        $items_value = 0;
        foreach ( $order->get_items() as $item ) {
            $items_value += floatval( $item->get_total() ) + floatval( $item->get_total_tax() );
        }
        if ( $items_value <= 0 ) $items_value = floatval( $order->get_subtotal() );
        if ( $items_value <= 0 ) $items_value = floatval( $order->get_total() );

        $currency   = $order->get_currency() ?: 'EUR';
        $content_id = get_option( 'bsl_content_category', 'content:v1:10120' );
        $order_num  = $order->get_order_number();
        $length     = intval( get_option( 'bsl_default_length', 20 ) );
        $width      = intval( get_option( 'bsl_default_width', 15 ) );
        $height     = intval( get_option( 'bsl_default_height', 10 ) );

        // Default to single package with auto-calculated weight
        if ( empty( $package_weights ) ) {
            $package_weights = [ self::calc_weight( $order ) ];
        }

        $nb = count( $package_weights );
        $value_per_pkg = round( $items_value / $nb, 2 );

        // Build packages array
        $packages = [];
        foreach ( $package_weights as $i => $w ) {
            $pkg_value = ( $i === $nb - 1 )
                ? round( $items_value - $value_per_pkg * ( $nb - 1 ), 2 )
                : $value_per_pkg;

            $desc = $nb > 1
                ? sprintf( 'Commande #%s — Colis %d/%d', $order_num, $i + 1, $nb )
                : sprintf( 'Commande #%s', $order_num );

            $packages[] = [
                'type'   => 'PARCEL',
                'weight' => round( floatval( $w ), 3 ),
                'length' => $length,
                'width'  => $width,
                'height' => $height,
                'value'  => [
                    'value'    => $pkg_value,
                    'currency' => $currency,
                ],
                'content' => [
                    'id'          => $content_id,
                    'description' => self::sanitize_api_string( $desc ),
                ],
            ];
        }

        // Shipment
        $shipment = [
            'externalId'  => (string) $order->get_id(),
            'fromAddress' => $from,
            'toAddress'   => $to,
            'packages'    => $packages,
        ];

        // Relay point (pickup / dropoff)
        if ( self::is_relay_carrier( $carrier_code ) ) {
            $relay = self::get_relay_code( $order );

            if ( ! $is_return ) {
                // Forward: relay is the pickup point for the recipient
                if ( ! $relay ) {
                    // Try to find nearest relay point automatically
                    $nearest = self::find_nearest_relay_point( $order, $carrier_code, false );
                    if ( $nearest && ! empty( $nearest['code'] ) ) {
                        $relay = $nearest['code'];
                        $order->add_order_note( sprintf(
                            '[Boxtal] ⚠ Point relais manquant — sélection automatique : %s (%s, %s)',
                            $nearest['code'],
                            $nearest['name'],
                            $nearest['city']
                        ) );
                    } else {
                        return [
                            'success' => false,
                            'error'   => 'Code point relais manquant et aucun point relais trouvé à proximité.',
                        ];
                    }
                }
                $shipment['pickupPointCode'] = $relay;
            } else {
                // Return: relay is the dropoff point for the sender (customer drops off)
                if ( $relay ) {
                    $shipment['dropOffPointCode'] = $relay;
                }
                // For return, pickupPointCode is not required — customer drops off the parcel
            }
        }

        // Return address = sender for forward shipments
        if ( ! $is_return ) {
            $shipment['returnAddress'] = self::sender_address();
        }

        // Body
        $body = [
            'shippingOfferCode'      => $carrier_code,
            'expectedTakingOverDate' => self::next_business_day(),
            'labelType'              => 'PDF_10x15',
            'insured'                => false,
            'shipment'               => $shipment,
        ];

        // Customs for international (outside FR)
        $dest_country = $is_return ? get_option( 'bsl_sender_country', 'FR' ) : $order->get_shipping_country();
        if ( $dest_country && $dest_country !== 'FR' && ! in_array( $dest_country, self::eu_countries(), true ) ) {
            $articles = [];
            foreach ( $order->get_items() as $item ) {
                $product = $item->get_product();
                $articles[] = [
                    'description'   => mb_substr( self::sanitize_api_string( $item->get_name() ), 0, 64 ),
                    'originCountry' => 'FR',
                    'quantity'      => $item->get_quantity(),
                    'unitWeight'    => $product && $product->get_weight() ? floatval( $product->get_weight() ) : 0.5,
                    'unitValue'     => [
                        'value'    => round( floatval( $item->get_total() ) / max( $item->get_quantity(), 1 ), 2 ),
                        'currency' => 'EUR',
                    ],
                ];
            }
            $body['shipment']['customsDeclaration'] = [
                'reason'   => $is_return ? 'RETURN' : 'SALE',
                'articles' => $articles,
            ];
        }

        $result = self::request( 'POST', '/shipping/v3.1/shipping-order', $body );

        // If phone validation error, retry with default phone number
        if ( ! $result['success'] && isset( $result['error'] ) && stripos( $result['error'], 'Phone' ) !== false ) {
            $default_phone = '0673732038';
            $original_phone = $is_return
                ? $body['shipment']['fromAddress']['contact']['phone']
                : $body['shipment']['toAddress']['contact']['phone'];
            if ( $is_return ) {
                $body['shipment']['fromAddress']['contact']['phone'] = $default_phone;
            } else {
                $body['shipment']['toAddress']['contact']['phone'] = $default_phone;
            }
            $result = self::request( 'POST', '/shipping/v3.1/shipping-order', $body );
            if ( $result['success'] ) {
                $order->add_order_note( sprintf(
                    '[Boxtal] ⚠ Numéro de téléphone invalide (%s) — remplacé par le numéro par défaut (%s)',
                    $original_phone,
                    $default_phone
                ) );
            }
        }

        // If pickup point code error, find nearest valid relay point for same carrier
        if ( ! $result['success'] && isset( $result['error'] ) && stripos( $result['error'], 'PickupPointCode' ) !== false ) {
            $original_point = $body['shipment']['pickupPointCode'] ?? '';
            $nearest = self::find_nearest_relay_point( $order, $carrier_code, $is_return );
            if ( $nearest ) {
                $body['shipment']['pickupPointCode'] = $nearest['code'];
                $alt_result = self::request( 'POST', '/shipping/v3.1/shipping-order', $body );
                if ( $alt_result['success'] ) {
                    $order->add_order_note( sprintf(
                        '[Boxtal] ⚠ Point relais invalide (%s) — remplacé par %s (%s, %s)',
                        $original_point,
                        $nearest['code'],
                        $nearest['name'],
                        $nearest['city']
                    ) );
                    return $alt_result;
                }
            }
        }

        return $result;
    }

    /* ─── Find nearest relay point for a carrier near customer address ── */
    private static function find_nearest_relay_point( $order, $carrier_code, $is_return ) {
        if ( $is_return ) {
            $country = get_option( 'bsl_sender_country', 'FR' );
            $postal  = get_option( 'bsl_sender_zip', '' );
            $city    = get_option( 'bsl_sender_city', '' );
            $street  = get_option( 'bsl_sender_address', '' );
        } else {
            $country = $order->get_shipping_country();
            $postal  = $order->get_shipping_postcode();
            $city    = $order->get_shipping_city();
            $street  = $order->get_shipping_address_1();
        }

        $params = [
            'countryIsoCode'    => $country,
            'postalCode'        => $postal,
            'city'              => $city,
            'street'            => $street,
            'shippingOfferCode' => $carrier_code,
            'operationType'     => 'ARRIVAL',
        ];

        $query = http_build_query( $params );
        $result = self::request( 'GET', '/shipping/v3.2/parcel-point-by-shipping-offer?' . $query );

        if ( ! $result['success'] || empty( $result['data']['content'] ) ) return null;

        // Return the first available point (nearest)
        foreach ( $result['data']['content'] as $item ) {
            $point = $item['parcelpoint'] ?? $item['parcelPoint'] ?? $item;
            $status = $point['status'] ?? '';
            if ( $status === 'AVAILABLE' || ! $status ) {
                return [
                    'code' => $point['code'] ?? '',
                    'name' => $point['name'] ?? '',
                    'city' => $point['location']['city'] ?? $point['city'] ?? '',
                ];
            }
        }

        return null;
    }

    /* ─── GET shipping order ─────────────────────────── */
    public static function get_shipping_order( $order_id ) {
        return self::request( 'GET', '/shipping/v3.1/shipping-order/' . $order_id );
    }

    /* ─── GET documents (labels) ─────────────────────── */
    public static function get_documents( $order_id ) {
        return self::request( 'GET', '/shipping/v3.1/shipping-order/' . $order_id . '/shipping-document' );
    }

    /* ─── GET tracking ───────────────────────────────── */
    public static function get_tracking( $order_id ) {
        return self::request( 'GET', '/shipping/v3.1/shipping-order/' . $order_id . '/tracking' );
    }

    /* ─── Create webhook subscription ────────────────── */
    public static function create_subscription( $event_type, $callback_url, $secret ) {
        return self::request( 'POST', '/shipping/v3.1/subscription', [
            'eventType'     => $event_type,
            'callbackUrl'   => $callback_url,
            'webhookSecret' => $secret,
        ] );
    }

    /* ─── List webhook subscriptions ─────────────────── */
    public static function list_subscriptions() {
        return self::request( 'GET', '/shipping/v3.1/subscription' );
    }

    /* ─── EU country list ────────────────────────────── */
    private static function eu_countries() {
        return [ 'AT','BE','BG','HR','CY','CZ','DK','EE','FI','FR','DE','GR','HU','IE','IT','LV','LT','LU','MT','NL','PL','PT','RO','SK','SI','ES','SE' ];
    }
}