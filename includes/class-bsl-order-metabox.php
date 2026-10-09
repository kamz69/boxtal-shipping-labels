<?php
defined( 'ABSPATH' ) || exit;

class BSL_Order_Metabox {

    public static function init() {
        add_action( 'add_meta_boxes', [ __CLASS__, 'add' ], 30, 2 );
    }

    public static function add( $post_type, $post_or_order ) {
        $screen_ids = [ 'shop_order', 'woocommerce_page_wc-orders' ];
        if ( ! in_array( $post_type, $screen_ids, true ) ) return;

        add_meta_box(
            'bsl_shipping_labels',
            '📦 Boxtal — Étiquettes de transport',
            [ __CLASS__, 'render' ],
            $post_type,
            'side',
            'high'
        );
    }

    /* ── Calculate total order weight ── */
    private static function calc_order_weight( $order ) {
        $weight = 0;
        foreach ( $order->get_items() as $item ) {
            $product = $item->get_product();
            if ( $product && $product->get_weight() ) {
                $weight += floatval( $product->get_weight() ) * $item->get_quantity();
            }
        }
        return $weight > 0 ? $weight : floatval( get_option( 'bsl_default_weight', 1 ) );
    }

    public static function render( $post_or_order ) {
        $order = ( $post_or_order instanceof WC_Order ) ? $post_or_order : wc_get_order( $post_or_order->ID );
        if ( ! $order ) { echo '<p>Commande introuvable.</p>'; return; }

        $order_id  = $order->get_id();
        $carrier   = BSL_Settings::get_carrier_for_order( $order );
        $is_relay  = $carrier ? BSL_Api::is_relay_carrier( $carrier ) : false;

        // Relay code lookup
        $relay_code = '';
        $relay_source = '';
        if ( $is_relay ) {
            foreach ( [ 'bw_parcel_point_code', '_bw_parcel_point_code', 'parcel_point_code', '_parcel_point_code' ] as $key ) {
                $val = $order->get_meta( $key, true );
                if ( $val ) { $relay_code = $val; $relay_source = $key; break; }
            }
            if ( ! $relay_code ) {
                foreach ( [ 'bw_parcel_point', '_bw_parcel_point' ] as $key ) {
                    $json = $order->get_meta( $key, true );
                    if ( $json ) {
                        $d = is_string( $json ) ? json_decode( $json, true ) : (array) $json;
                        if ( ! empty( $d['code'] ) ) { $relay_code = $d['code']; $relay_source = $key . '→code'; break; }
                        if ( ! empty( $d['parcelPoint']['code'] ) ) { $relay_code = $d['parcelPoint']['code']; $relay_source = $key . '→parcelPoint.code'; break; }
                    }
                }
            }
        }

        $fwd_id    = $order->get_meta( '_bsl_forward_order_id', true );
        $fwd_label = $order->get_meta( '_bsl_forward_label_url', true );
        $ret_id    = $order->get_meta( '_bsl_return_order_id', true );
        $ret_label = $order->get_meta( '_bsl_return_label_url', true );
        $nb_colis  = intval( $order->get_meta( '_bsl_forward_nb_colis', true ) ) ?: 0;

        echo '<div id="bsl-metabox" data-order="' . esc_attr( $order_id ) . '">';

        // ── Carrier info ──
        if ( ! $carrier ) {
            echo '<p style="color:#b32d2e"><strong>Aucun transporteur Boxtal mappé</strong> pour cette commande.<br><a href="' . admin_url( 'admin.php?page=boxtal-shipping-labels' ) . '">Configurer</a></p>';
        } else {
            echo '<p><strong>Transporteur :</strong> <code>' . esc_html( $carrier ) . '</code></p>';
            if ( $is_relay ) {
                if ( $relay_code ) {
                    echo '<p><strong>Point relais :</strong> <code>' . esc_html( $relay_code ) . '</code>';
                    if ( $relay_source ) echo ' <small style="color:#888">(' . esc_html( $relay_source ) . ')</small>';
                    echo '</p>';
                } else {
                    echo '<p style="color:#b32d2e"><strong>⚠ Point relais non trouvé</strong></p>';
                }
            }
        }

        // ── Forward label ──
        echo '<hr><h4 style="margin:8px 0 4px">Étiquette Aller</h4>';

        if ( $fwd_label ) {
            $label_urls = json_decode( $fwd_label, true );
            if ( ! is_array( $label_urls ) ) $label_urls = [ $fwd_label ];

            $colis_txt = $nb_colis > 1 ? ' (' . $nb_colis . ' colis)' : '';
            echo '<p style="color:green">✅ Générée' . esc_html( $colis_txt ) . '</p>';

            if ( count( $label_urls ) === 1 ) {
                echo '<a href="#" class="button button-small bsl-print-label" data-url="' . esc_url( $label_urls[0] ) . '">Imprimer le bordereau</a>';
            } else {
                foreach ( $label_urls as $i => $url ) {
                    echo '<a href="#" class="button button-small bsl-print-label" data-url="' . esc_url( $url ) . '" style="margin-bottom:4px">🖨 Colis ' . ( $i + 1 ) . '/' . count( $label_urls ) . '</a> ';
                }
            }
            if ( $fwd_id ) echo '<br><small>Ref: <code>' . esc_html( $fwd_id ) . '</code></small>';
            if ( $carrier ) {
                echo '<br><button type="button" class="button button-small bsl-generate" data-type="reship" style="margin-top:6px">🔄 Réexpédier un colis</button>';
                echo ' <button type="button" class="button button-small bsl-generate" data-type="reship-multi" style="margin-top:6px">🔄 Expédier en plusieurs colis</button>';
            }

        } elseif ( $fwd_id ) {
            $colis_txt = $nb_colis > 1 ? ' (' . $nb_colis . ' colis)' : '';
            echo '<p style="color:orange">⏳ Commande créée' . esc_html( $colis_txt ) . '</p>';
            echo '<p style="font-size:12px;color:#666">Le bordereau sera disponible automatiquement. Rechargez la page.</p>';
            echo '<small>Ref: <code>' . esc_html( $fwd_id ) . '</code></small>';

        } elseif ( $carrier ) {
            $total_weight = self::calc_order_weight( $order );

            echo '<div id="bsl-packages-config">';
            echo '<p style="margin-bottom:6px"><strong>Poids total :</strong> ' . esc_html( round( $total_weight, 3 ) ) . ' kg</p>';
            echo '<label style="font-size:12px"><strong>Nombre de colis :</strong></label> ';
            echo '<select id="bsl-pkg-count" style="width:60px;margin-bottom:8px">';
            for ( $i = 1; $i <= 10; $i++ ) echo '<option value="' . $i . '">' . $i . '</option>';
            echo '</select>';
            echo '<div id="bsl-pkg-weights">';
            echo '<div class="bsl-pkg-row" style="margin-bottom:4px"><label style="font-size:12px">Colis 1 :</label> ';
            echo '<input type="number" class="bsl-pkg-weight" step="0.001" min="0.001" value="' . esc_attr( round( $total_weight, 3 ) ) . '" style="width:80px" /> kg</div>';
            echo '</div>';
            echo '<p id="bsl-pkg-total-check" style="font-size:11px;color:#666;margin:4px 0 8px"></p>';
            echo '</div>';
            ?>
            <script>
            jQuery(function($){
                var totalWeight = <?php echo round( $total_weight, 3 ); ?>;

                $('#bsl-pkg-count').on('change', function(){
                    var count = parseInt($(this).val()) || 1;
                    var perPkg = Math.round((totalWeight / count) * 1000) / 1000;
                    var $c = $('#bsl-pkg-weights').empty();
                    for (var i = 1; i <= count; i++) {
                        var w = (i < count) ? perPkg : Math.round((totalWeight - perPkg * (count - 1)) * 1000) / 1000;
                        $c.append('<div class="bsl-pkg-row" style="margin-bottom:4px"><label style="font-size:12px">Colis ' + i + ' :</label> <input type="number" class="bsl-pkg-weight" step="0.001" min="0.001" value="' + w + '" style="width:80px" /> kg</div>');
                    }
                    refreshTotal();
                });

                $(document).on('input', '.bsl-pkg-weight', refreshTotal);
                function refreshTotal(){
                    var s = 0;
                    $('.bsl-pkg-weight').each(function(){ s += parseFloat($(this).val()) || 0; });
                    $('#bsl-pkg-total-check').html('Total réparti : <strong>' + (Math.round(s*1000)/1000) + ' kg</strong>');
                }
                refreshTotal();

                // Generate forward label
                $('#bsl-btn-generate-forward').on('click', function(e){
                    e.preventDefault();
                    var $btn = $(this), orderId = $('#bsl-metabox').data('order');
                    if (!orderId) return;

                    var weights = [];
                    $('#bsl-pkg-weights .bsl-pkg-weight').each(function(){
                        var w = parseFloat($(this).val());
                        if (w > 0) weights.push(w);
                    });

                    $btn.prop('disabled', true).html('Génération… <span class="bsl-spinner"></span>');
                    $('#bsl-status').empty();

                    var postData = {
                        action: 'bsl_generate_label',
                        nonce: bsl.nonce,
                        order_id: orderId,
                        type: 'forward',
                        mark_completed: $('#bsl-mark-completed').is(':checked') ? '1' : '0'
                    };
                    for (var i = 0; i < weights.length; i++) {
                        postData['package_weights[' + i + ']'] = weights[i];
                    }

                    $.post(bsl.ajax, postData)
                    .done(function(resp){
                        if (resp.success) {
                            $('#bsl-status').html('<div class="bsl-msg info">' + resp.data.message + '</div>');
                            bslPollLabel(orderId, 'forward');
                        } else {
                            $('#bsl-status').html('<div class="bsl-msg error">' + (resp.data || 'Erreur') + '</div>');
                            $btn.prop('disabled', false).html('Générer l\'étiquette aller');
                        }
                    })
                    .fail(function(){
                        $('#bsl-status').html('<div class="bsl-msg error">Erreur réseau</div>');
                        $btn.prop('disabled', false).html('Générer l\'étiquette aller');
                    });
                });
            });
            </script>
            <?php
            echo '<div style="margin-top:6px"><label style="font-size:12px"><input type="checkbox" id="bsl-mark-completed" checked /> Marquer comme terminée après génération</label></div>';
            echo '<button type="button" id="bsl-btn-generate-forward" class="button button-primary" style="margin-top:4px">Générer l\'étiquette aller</button>';
        }

        // ── Return label ──
        echo '<hr><h4 style="margin:8px 0 4px">Étiquette Retour</h4>';

        if ( $ret_label ) {
            echo '<p style="color:green">✅ Générée</p>';
            echo '<a href="' . esc_url( $ret_label ) . '" target="_blank" class="button button-small">Télécharger le bordereau retour</a>';
            if ( $ret_id ) echo '<br><small>Ref: <code>' . esc_html( $ret_id ) . '</code></small>';

        } elseif ( $ret_id ) {
            echo '<p style="color:orange">⏳ Commande créée</p>';
            echo '<p style="font-size:12px;color:#666">Le bordereau sera disponible automatiquement. Rechargez la page.</p>';
            echo '<small>Ref: <code>' . esc_html( $ret_id ) . '</code></small>';

        } elseif ( $carrier ) {
            $return_weight = self::calc_order_weight( $order );
            echo '<div id="bsl-return-config">';
            echo '<label style="font-size:12px"><strong>Poids :</strong></label> ';
            echo '<input type="number" id="bsl-return-weight" step="0.001" min="0.001" value="' . esc_attr( round( $return_weight, 3 ) ) . '" style="width:80px" /> kg';
            echo '</div>';
            ?>
            <script>
            jQuery(function($){
                $('#bsl-btn-generate-return').on('click', function(e){
                    e.preventDefault();
                    if (!confirm('Confirmer la génération de l\'étiquette retour ?')) return;

                    var $btn = $(this), orderId = $('#bsl-metabox').data('order');
                    if (!orderId) return;

                    $btn.prop('disabled', true).html('Génération… <span class="bsl-spinner"></span>');
                    $('#bsl-status').empty();

                    $.post(bsl.ajax, {
                        action: 'bsl_generate_label',
                        nonce: bsl.nonce,
                        order_id: orderId,
                        type: 'return',
                        return_weight: parseFloat($('#bsl-return-weight').val()) || 0
                    })
                    .done(function(resp){
                        if (resp.success) {
                            $('#bsl-status').html('<div class="bsl-msg info">' + resp.data.message + '</div>');
                            bslPollLabel(orderId, 'return');
                        } else {
                            $('#bsl-status').html('<div class="bsl-msg error">' + (resp.data || 'Erreur') + '</div>');
                            $btn.prop('disabled', false).html('Générer l\'étiquette retour');
                        }
                    })
                    .fail(function(){
                        $('#bsl-status').html('<div class="bsl-msg error">Erreur réseau</div>');
                        $btn.prop('disabled', false).html('Générer l\'étiquette retour');
                    });
                });
            });
            </script>
            <?php
            echo '<button type="button" id="bsl-btn-generate-return" class="button" style="margin-top:4px">Générer l\'étiquette retour</button>';
        }

        // ── Shipment history ──
        $history = $order->get_meta( '_bsl_shipment_history', true );
        if ( is_array( $history ) && ! empty( $history ) ) {
            echo '<hr><h4 style="margin:8px 0 4px">Historique des expéditions</h4>';
            echo '<div style="font-size:12px;color:#666">';
            foreach ( array_reverse( $history ) as $i => $h ) {
                $num = count( $history ) - $i;
                echo '<div style="margin-bottom:8px;padding:6px 8px;background:#f9f9f9;border-left:3px solid #ccc;border-radius:2px">';
                echo '<strong>Expédition #' . $num . '</strong>';
                if ( ! empty( $h['archived_at'] ) ) echo ' <small style="color:#999">(' . esc_html( $h['archived_at'] ) . ')</small>';
                echo '<br>';
                if ( ! empty( $h['boxtal_id'] ) ) echo 'Ref: <code>' . esc_html( $h['boxtal_id'] ) . '</code><br>';
                if ( ! empty( $h['carrier'] ) ) echo 'Transporteur: <code>' . esc_html( $h['carrier'] ) . '</code><br>';
                if ( ! empty( $h['tracking_number'] ) ) {
                    echo 'Suivi: <code>' . esc_html( $h['tracking_number'] ) . '</code>';
                    if ( ! empty( $h['tracking_url'] ) ) echo ' <a href="' . esc_url( $h['tracking_url'] ) . '" target="_blank" style="font-size:11px">Suivre</a>';
                    echo '<br>';
                }
                if ( ! empty( $h['label_url'] ) ) echo '<a href="' . esc_url( $h['label_url'] ) . '" target="_blank" style="font-size:11px">Ancien bordereau</a><br>';
                echo '<small style="color:#b32d2e">Motif: réexpédition</small>';
                echo '</div>';
            }
            echo '</div>';
        }

        // ── Status + shared polling function ──
        echo '<div id="bsl-status" style="margin-top:10px"></div>';
        ?>
        <script>
        function bslPollLabel(orderId, type) {
            var count = 0;
            var interval = setInterval(function(){
                count++;
                jQuery.post(bsl.ajax, { action: 'bsl_check_label', nonce: bsl.nonce, order_id: orderId, type: type })
                .done(function(r){
                    if (r.success && r.data.ready) {
                        clearInterval(interval);
                        jQuery('#bsl-status').html('<div class="bsl-msg success">Bordereau prêt !</div>');
                        setTimeout(function(){ location.reload(); }, 500);
                    } else if (count >= 10) {
                        clearInterval(interval);
                        location.reload();
                    }
                });
            }, 2000);
        }
        </script>
        <?php
        echo '</div>';
    }
}
