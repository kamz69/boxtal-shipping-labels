<?php
defined( 'ABSPATH' ) || exit;

class BSL_Settings {

    public static function init() {
        add_action( 'admin_menu', [ __CLASS__, 'menu' ] );
        add_action( 'admin_init', [ __CLASS__, 'register' ] );
    }

    public static function menu() {
        add_submenu_page( 'woocommerce', 'Boxtal Shipping Labels', 'Boxtal Labels', 'manage_woocommerce', 'boxtal-shipping-labels', [ __CLASS__, 'page' ] );
    }

    public static function register() {
        $t = 'sanitize_text_field';

        // ── API ──
        foreach ( [ 'bsl_api_access_key', 'bsl_api_secret_key' ] as $k ) register_setting( 'bsl', $k, $t );
        register_setting( 'bsl', 'bsl_test_mode', [ 'type' => 'boolean', 'sanitize_callback' => 'rest_sanitize_boolean', 'default' => false ] );
        register_setting( 'bsl', 'bsl_content_category', $t );

        add_settings_section( 'bsl_api', 'Configuration API Boxtal v3', function () {
            echo '<p>Clés API v3 depuis votre espace développeur Boxtal.</p>';
        }, 'bsl' );

        self::field( 'bsl_api_access_key', 'Access Key', 'bsl_api' );
        self::field( 'bsl_api_secret_key', 'Secret Key', 'bsl_api', 'password' );
        add_settings_field( 'bsl_test_mode', 'Mode test', function () {
            $v = get_option( 'bsl_test_mode' );
            echo '<label><input type="checkbox" name="bsl_test_mode" value="1" ' . checked( $v, true, false ) . ' /> Activer (sandbox api.boxtal.build)</label>';
        }, 'bsl', 'bsl_api' );
        self::field( 'bsl_content_category', 'Catégorie contenu', 'bsl_api', 'text', 'content:v1:10120', 'Format: content:v1:XXXXX (voir GET /content-category)' );

        // ── Sender ──
        $sender = [
            'bsl_sender_company'   => 'Société',
            'bsl_sender_firstname' => 'Prénom',
            'bsl_sender_lastname'  => 'Nom',
            'bsl_sender_email'     => 'Email',
            'bsl_sender_phone'     => 'Téléphone (+33…)',
            'bsl_sender_address'   => 'Adresse (rue)',
            'bsl_sender_city'      => 'Ville',
            'bsl_sender_zipcode'   => 'Code postal',
            'bsl_sender_country'   => 'Pays (ISO 2)',
        ];
        foreach ( $sender as $k => $l ) register_setting( 'bsl', $k, $t );
        register_setting( 'bsl', 'bsl_sender_type', $t );

        add_settings_section( 'bsl_sender', 'Expéditeur', function () {
            echo '<p>Adresse d\'expédition (aller) / de réception (retour).</p>';
        }, 'bsl' );

        foreach ( $sender as $k => $l ) {
            $def = $k === 'bsl_sender_country' ? 'FR' : '';
            self::field( $k, $l, 'bsl_sender', 'text', $def );
        }
        add_settings_field( 'bsl_sender_type', 'Type', function () {
            $v = get_option( 'bsl_sender_type', 'entreprise' );
            echo '<select name="bsl_sender_type">';
            foreach ( [ 'entreprise' => 'Entreprise', 'particulier' => 'Particulier' ] as $k => $l ) {
                echo '<option value="' . esc_attr( $k ) . '" ' . selected( $v, $k, false ) . '>' . esc_html( $l ) . '</option>';
            }
            echo '</select>';
        }, 'bsl', 'bsl_sender' );

        // ── Mapping ──
        register_setting( 'bsl', 'bsl_carrier_mapping', [ 'type' => 'array', 'sanitize_callback' => function ( $in ) {
            if ( ! is_array( $in ) ) return [];
            return array_filter( array_map( 'sanitize_text_field', $in ) );
        }, 'default' => [] ] );
        register_setting( 'bsl', 'bsl_carrier_mapping_return', [ 'type' => 'array', 'sanitize_callback' => function ( $in ) {
            if ( ! is_array( $in ) ) return [];
            return array_filter( array_map( 'sanitize_text_field', $in ) );
        }, 'default' => [] ] );

        add_settings_section( 'bsl_map', 'Mappage méthode → transporteur Boxtal', function () {
            echo '<p>Format : <code>CODE_OPERATEUR-CodeService</code> (ex: MONR-CpourToi, POFR-ColissimoAccess). Le code retour peut être différent du code aller.</p>';
        }, 'bsl' );
        add_settings_field( 'bsl_carrier_mapping', '', [ __CLASS__, 'render_mapping' ], 'bsl', 'bsl_map' );

        // ── Package defaults ──
        foreach ( [ 'bsl_default_weight' => 1, 'bsl_default_length' => 20, 'bsl_default_width' => 15, 'bsl_default_height' => 10 ] as $k => $d ) {
            register_setting( 'bsl', $k, [ 'sanitize_callback' => 'floatval', 'default' => $d ] );
        }
        add_settings_section( 'bsl_pkg', 'Dimensions colis par défaut', null, 'bsl' );
        self::field( 'bsl_default_weight', 'Poids (kg)', 'bsl_pkg', 'number', '1', '', '0.1' );
        self::field( 'bsl_default_length', 'Longueur (cm)', 'bsl_pkg', 'number', '20' );
        self::field( 'bsl_default_width', 'Largeur (cm)', 'bsl_pkg', 'number', '15' );
        self::field( 'bsl_default_height', 'Hauteur (cm)', 'bsl_pkg', 'number', '10' );

        // ── Webhook ──
        register_setting( 'bsl', 'bsl_webhook_secret', $t );
        add_settings_section( 'bsl_wh', 'Webhooks', function () {
            $url = rest_url( 'bsl/v1/webhook' );
            echo '<p>URL de callback :<br><code>' . esc_html( $url ) . '</code></p>';
        }, 'bsl' );
        self::field( 'bsl_webhook_secret', 'Webhook Secret', 'bsl_wh', 'text', '', 'Clé HMAC pour vérifier l\'authenticité des callbacks Boxtal. Choisissez une chaîne aléatoire.' );

        // Subscription status + auto-create button
        add_settings_field( 'bsl_subscriptions', 'Souscriptions Boxtal', [ __CLASS__, 'render_subscriptions' ], 'bsl', 'bsl_wh' );
    }

    /* ── Helper: add simple text field ── */
    private static function field( $id, $label, $section, $type = 'text', $default = '', $desc = '', $step = '' ) {
        add_settings_field( $id, $label, function () use ( $id, $type, $default, $desc, $step ) {
            $v = get_option( $id, $default );
            $s = $step ? ' step="' . esc_attr( $step ) . '"' : '';
            $t = $type === 'password' ? 'password' : $type;
            printf( '<input type="%s" name="%s" value="%s" class="regular-text"%s />', esc_attr( $t ), esc_attr( $id ), esc_attr( $v ), $s );
            if ( $desc ) echo '<p class="description">' . esc_html( $desc ) . '</p>';
        }, 'bsl', $section );
    }

    /* ── Render carrier mapping table ── */
    public static function render_mapping() {
        $mapping        = get_option( 'bsl_carrier_mapping', [] );
        $mapping_return = get_option( 'bsl_carrier_mapping_return', [] );
        $zones   = WC_Shipping_Zones::get_zones();
        $zones[] = [ 'zone_id' => 0, 'zone_name' => 'Reste du monde' ];

        $methods = [];
        foreach ( $zones as $zd ) {
            $z = new WC_Shipping_Zone( $zd['zone_id'] );
            foreach ( $z->get_shipping_methods( true ) as $m ) {
                $rid = $m->get_rate_id();
                $methods[ $rid ] = $z->get_zone_name() . ' — ' . $m->get_title();
            }
        }

        if ( ! $methods ) {
            echo '<p>Aucune méthode d\'expédition active.</p>';
            return;
        }

        echo '<table class="widefat bsl-map-table"><thead><tr><th>Méthode WooCommerce</th><th>Code transporteur Aller</th><th>Code transporteur Retour</th></tr></thead><tbody>';
        foreach ( $methods as $rid => $label ) {
            $cur     = $mapping[ $rid ] ?? '';
            $cur_ret = $mapping_return[ $rid ] ?? '';
            printf(
                '<tr><td><label for="m_%1$s">%2$s</label><br><code style="font-size:11px">%1$s</code></td>'
                . '<td><input type="text" id="m_%1$s" name="bsl_carrier_mapping[%1$s]" value="%3$s" class="regular-text" /></td>'
                . '<td><input type="text" id="mr_%1$s" name="bsl_carrier_mapping_return[%1$s]" value="%4$s" class="regular-text" /></td></tr>',
                esc_attr( $rid ), esc_html( $label ), esc_attr( $cur ), esc_attr( $cur_ret )
            );
        }
        echo '</tbody></table>';
        echo '<p class="description">Codes courants aller : MONR-CpourToi, POFR-ColissimoAccess, CHRP-Chrono13<br>Codes courants retour : POFR-ColissimoRetour, MONR-CpourToiRetour, CHRP-ChronoRetour — Consultez votre espace Boxtal pour les codes exacts.</p>';
    }

    /* ── Resolve carrier code for an order ── */
    public static function get_carrier_for_order( $order ) {
        return self::get_mapped_carrier( $order, 'bsl_carrier_mapping' );
    }

    /* ── Resolve return carrier code for an order ── */
    public static function get_return_carrier_for_order( $order ) {
        return self::get_mapped_carrier( $order, 'bsl_carrier_mapping_return' );
    }

    private static function get_mapped_carrier( $order, $option_key ) {
        $mapping = get_option( $option_key, [] );
        foreach ( $order->get_shipping_methods() as $s ) {
            $rid = $s->get_method_id() . ':' . $s->get_instance_id();
            if ( ! empty( $mapping[ $rid ] ) ) return $mapping[ $rid ];
            if ( ! empty( $mapping[ $s->get_method_id() ] ) ) return $mapping[ $s->get_method_id() ];
        }
        return '';
    }

    /* ── Render subscriptions status + auto-create button ── */
    public static function render_subscriptions() {
        $subs = get_option( 'bsl_subscriptions_data', [] );
        $has_doc     = false;
        $has_track   = false;

        if ( $subs ) {
            echo '<table class="widefat" style="max-width:600px"><thead><tr><th>Type</th><th>Statut</th><th>ID</th></tr></thead><tbody>';
            foreach ( $subs as $sub ) {
                $type   = $sub['eventType'] ?? '?';
                $status = $sub['status'] ?? '?';
                $id     = $sub['id'] ?? '?';
                $color  = $status === 'ACTIVE' ? 'green' : 'orange';
                echo '<tr><td><code>' . esc_html( $type ) . '</code></td>';
                echo '<td style="color:' . $color . '"><strong>' . esc_html( $status ) . '</strong></td>';
                echo '<td>' . esc_html( $id ) . '</td></tr>';
                if ( $type === 'DOCUMENT_CREATED' && $status === 'ACTIVE' ) $has_doc = true;
                if ( $type === 'TRACKING_CHANGED' && $status === 'ACTIVE' ) $has_track = true;
            }
            echo '</tbody></table><br>';
        }

        if ( $has_doc && $has_track ) {
            echo '<p style="color:green">✅ Les deux souscriptions sont actives.</p>';
            echo '<button type="button" class="button" id="bsl-refresh-subs">Actualiser le statut</button> ';
        } else {
            if ( ! $subs ) {
                echo '<p style="color:orange">⚠️ Aucune souscription webhook configurée. Les étiquettes et le suivi ne seront pas reçus automatiquement.</p>';
            } else {
                echo '<p style="color:orange">⚠️ Souscriptions incomplètes.</p>';
            }
        }

        echo '<button type="button" class="button button-primary" id="bsl-create-subs">Créer les souscriptions automatiquement</button>';
        echo '<span id="bsl-subs-status" style="margin-left:12px"></span>';

        // Inline JS for the buttons
        $nonce = wp_create_nonce( 'bsl_nonce' );
        ?>
        <script>
        (function($){
            $('#bsl-create-subs').on('click', function(){
                var $btn = $(this), $st = $('#bsl-subs-status');
                $btn.prop('disabled', true);
                $st.html('<em>Création en cours…</em>');
                $.post(ajaxurl, { action: 'bsl_create_subscriptions', nonce: '<?php echo $nonce; ?>' }, function(r){
                    if (r.success) {
                        $st.html('<span style="color:green">' + r.data.message + '</span>');
                        setTimeout(function(){ location.reload(); }, 1500);
                    } else {
                        $st.html('<span style="color:red">' + (r.data || 'Erreur') + '</span>');
                        $btn.prop('disabled', false);
                    }
                }).fail(function(){ $st.html('<span style="color:red">Erreur réseau</span>'); $btn.prop('disabled', false); });
            });
            $('#bsl-refresh-subs').on('click', function(){
                var $btn = $(this), $st = $('#bsl-subs-status');
                $btn.prop('disabled', true);
                $st.html('<em>Actualisation…</em>');
                $.post(ajaxurl, { action: 'bsl_refresh_subscriptions', nonce: '<?php echo $nonce; ?>' }, function(r){
                    if (r.success) { location.reload(); }
                    else { $st.html('<span style="color:red">' + (r.data || 'Erreur') + '</span>'); $btn.prop('disabled', false); }
                }).fail(function(){ $st.html('<span style="color:red">Erreur réseau</span>'); $btn.prop('disabled', false); });
            });
        })(jQuery);
        </script>
        <?php
    }

    /* ── Settings page ── */
    public static function page() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) return;
        ?>
        <div class="wrap">
            <h1>Boxtal Shipping Labels</h1>
            <?php settings_errors( 'bsl' ); ?>
            <form method="post" action="options.php">
                <?php settings_fields( 'bsl' ); do_settings_sections( 'bsl' ); submit_button( 'Enregistrer' ); ?>
            </form>
        </div>
        <?php
    }
}
