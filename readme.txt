=== Boxtal Shipping Labels ===
Contributors: customdev
Tags: woocommerce, shipping, boxtal, label, étiquette, tracking
Requires at least: 6.0
Tested up to: 6.8
Requires PHP: 7.4
WC requires at least: 8.0
WC tested up to: 9.6
Stable tag: 1.0.0
License: GPLv2

Génère des étiquettes de transport aller et retour via l'API Boxtal v3.1 directement depuis les commandes WooCommerce.

== Description ==

Cette extension permet de :

* Générer des étiquettes d'expédition **aller** directement depuis une commande WooCommerce
* Générer des étiquettes de **retour** en un clic
* Mapper chaque méthode d'expédition WooCommerce à un code transporteur Boxtal
* Gérer les **points relais** via le plugin Boxtal Connect (meta `bw_parcel_point_code`)
* Enregistrer le numéro de suivi dans la meta **AST** (`_wc_shipment_tracking_items`)
* Recevoir les étiquettes et mises à jour de suivi via **webhooks** Boxtal
* Basculer entre mode **test** (api.boxtal.build) et **production** (api.boxtal.com)

**API utilisée :** Boxtal Shipping API v3.1

**Compatibilité :**
* WooCommerce HPOS (High-Performance Order Storage)
* Advanced Shipment Tracking (AST) pour le suivi
* Boxtal Connect pour les points relais

== Configuration ==

1. Allez dans WooCommerce > Boxtal Labels
2. Renseignez vos clés API v3 (Access Key / Secret Key)
3. Configurez l'adresse de l'expéditeur
4. Mappez vos méthodes d'expédition aux codes transporteur Boxtal
5. (Optionnel) Configurez le webhook secret et créez les souscriptions DOCUMENT_CREATED / TRACKING_CHANGED dans Boxtal

== Codes transporteur courants ==

* MONR-CpourToi — Mondial Relay
* MONR-CpourToiEurope — Mondial Relay Europe
* POFR-ColissimoAccess — Colissimo à domicile
* POFR-ColissimoPickupStation — Colissimo Point Retrait
* CHRP-Chrono13 — Chronopost 13
* CHRP-Chrono2ShopDirect — Chronopost Shop2Shop
* CHRP-Chrono2ShopDirectPickup — Chronopost Shop2Shop Pickup
* UPSE-ExpressSaver — UPS Express Saver
* DHLE-ExpressWorldwide — DHL Express Worldwide

== Transporteurs point relais ==

Si le code transporteur est l'un des suivants, l'extension récupérera automatiquement le code point relais depuis Boxtal Connect :

* MONR-CpourToi
* MONR-CpourToiEurope
* POFR-ColissimoPickupStation
* POFR-ColissimoPickupStationInternational
* CHRP-Chrono2ShopDirect
* CHRP-Chrono2ShopDirectPickup
* CHRP-Chrono2ShopEuropePickup
