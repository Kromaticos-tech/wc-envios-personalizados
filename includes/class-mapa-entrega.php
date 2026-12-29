<?php
if (!defined('ABSPATH')) exit;

// Mapa de entrega: en los métodos que piden dirección (Delivery) el cliente confirma el punto
// exacto con un pin, como en las aplicaciones de reparto.
//
//   - El campo "Dirección" pasa a ser un buscador que sugiere direcciones dentro de la zona.
//   - Debajo va el mapa con un pin que se puede arrastrar, "Usar mi ubicación actual" y el botón
//     "Confirmar ubicación". Sin confirmar no se puede pagar.
//   - "Punto de referencia" pasa a ser obligatorio.
//   - Fuera de la zona de reparto solo se avisa: el pedido entra marcado para que la tienda decida.
//
// El pedido guarda latitud y longitud, y el admin ve un enlace a Google Maps y un mapa chico.
//
// Todo depende de visible(): mientras esté en "solo administradores", un cliente no ve el mapa ni
// se le exige nada nuevo. Así se prueba en producción sin tocar las compras reales.
//
// Proveedor: hoy OpenStreetMap (mapa) + Photon (buscador), que no piden cuenta ni clave. La clave
// de Google se guarda en los ajustes para cuando se conecte ese proveedor; el JS ya separa
// "buscar" e "inverso" del resto para que el cambio no toque el flujo.
class WCEP_Mapa_Entrega {

    const OPCION      = 'wcep_mapa_entrega';
    const SLUG_PAGINA = 'wcep-mapa-entrega';
    const NONCE       = 'wcep_mapa_entrega';

    const META_LAT         = '_wcep_entrega_lat';
    const META_LNG         = '_wcep_entrega_lng';
    const META_FUERA_ZONA  = '_wcep_entrega_fuera_zona';

    // Leaflet se carga con integridad (SRI): si el archivo de la CDN cambiara, el navegador lo rechaza.
    const LEAFLET_VERSION = '1.9.4';
    const LEAFLET_JS_SRI  = 'sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=';
    const LEAFLET_CSS_SRI = 'sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=';

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'agregar_pagina']);
        add_action('admin_init', [__CLASS__, 'procesar_formulario']);

        add_action('wp_enqueue_scripts', [__CLASS__, 'assets'], 20);
        add_filter('style_loader_tag', [__CLASS__, 'integridad_css'], 10, 2);
        add_filter('script_loader_tag', [__CLASS__, 'integridad_js'], 10, 2);
        add_filter('woocommerce_checkout_fields', [__CLASS__, 'marcar_referencia'], 30);

        add_action('woocommerce_checkout_process', [__CLASS__, 'validar'], 20);
        add_action('woocommerce_checkout_create_order', [__CLASS__, 'guardar'], 30);
        add_action('woocommerce_admin_order_data_after_shipping_address', [__CLASS__, 'mostrar_en_admin'], 20);
    }

    /* ---------- Ajustes ---------- */

    // La zona de arranque cubre Libertador, Chacao, Baruta, Sucre y El Hatillo con algo de margen.
    public static function predeterminados() {
        return [
            'activo'       => '1',
            'solo_admin'   => '1',
            'proveedor'    => 'osm',
            'google_key'   => '',
            'centro_lat'   => '10.4880',
            'centro_lng'   => '-66.8792',
            'zona_sur'     => '10.3700',
            'zona_norte'   => '10.5600',
            'zona_oeste'   => '-67.0700',
            'zona_este'    => '-66.7000',
            'aviso_fuera'  => __('Esta ubicación parece estar fuera de nuestra zona de Delivery (Caracas). Puedes continuar y te contactaremos para confirmar la entrega, o elegir Zoom o Pick-up.', 'wc-envios-personalizados'),
        ];
    }

    public static function ajustes() {
        $guardados = get_option(self::OPCION, []);

        return wp_parse_args(is_array($guardados) ? $guardados : [], self::predeterminados());
    }

    // ¿Este visitante ve el mapa? Es la única puerta: assets, validación y guardado preguntan acá.
    public static function visible() {
        $ajustes = self::ajustes();

        if ($ajustes['activo'] !== '1') {
            return false;
        }

        if ($ajustes['solo_admin'] === '1' && !current_user_can('manage_options')) {
            return false;
        }

        return true;
    }

    private static function coordenada($valor, $minimo, $maximo) {
        $valor = str_replace(',', '.', trim((string) $valor));

        if ($valor === '' || !is_numeric($valor)) {
            return null;
        }

        $numero = (float) $valor;

        return ($numero < $minimo || $numero > $maximo) ? null : $numero;
    }

    public static function dentro_de_zona($lat, $lng) {
        $ajustes = self::ajustes();

        return $lat >= (float) $ajustes['zona_sur'] && $lat <= (float) $ajustes['zona_norte']
            && $lng >= (float) $ajustes['zona_oeste'] && $lng <= (float) $ajustes['zona_este'];
    }

    /* ---------- Checkout ---------- */

    public static function assets() {
        if (!function_exists('is_checkout') || !is_checkout() || is_order_received_page()) {
            return;
        }

        if (!self::visible() || !WCEP_Checkout::carrito_necesita_envio()) {
            return;
        }

        $ajustes = self::ajustes();
        $base    = 'https://unpkg.com/leaflet@' . self::LEAFLET_VERSION . '/dist/';

        wp_enqueue_style('wcep-leaflet', $base . 'leaflet.css', [], null);
        wp_enqueue_script('wcep-leaflet', $base . 'leaflet.js', [], null, true);

        wp_enqueue_style('wcep-mapa-entrega', WCEP_URL . 'assets/css/mapa-entrega.css', ['wcep-leaflet'], WCEP_VERSION);
        wp_enqueue_script('wcep-mapa-entrega', WCEP_URL . 'assets/js/mapa-entrega.js', ['jquery', 'wcep-leaflet', 'wcep-checkout'], WCEP_VERSION, true);

        wp_localize_script('wcep-mapa-entrega', 'WCEP_MAPA', [
            'proveedor' => $ajustes['proveedor'],
            'centro'    => [(float) $ajustes['centro_lat'], (float) $ajustes['centro_lng']],
            'zona'      => [
                'sur'   => (float) $ajustes['zona_sur'],
                'norte' => (float) $ajustes['zona_norte'],
                'oeste' => (float) $ajustes['zona_oeste'],
                'este'  => (float) $ajustes['zona_este'],
            ],
            'textos'    => [
                'buscar'          => __('Escribe tu dirección y elige una sugerencia', 'wc-envios-personalizados'),
                'ayuda'           => __('Mueve el pin hasta el punto exacto de entrega y confirma.', 'wc-envios-personalizados'),
                'ayudaSinPin'     => __('Busca tu dirección arriba o toca el mapa para colocar el pin en el punto de entrega.', 'wc-envios-personalizados'),
                'miUbicacion'     => __('Usar mi ubicación actual', 'wc-envios-personalizados'),
                'buscando'        => __('Buscando tu ubicación…', 'wc-envios-personalizados'),
                'sinPermiso'      => __('No pudimos obtener tu ubicación. Revisa el permiso del navegador o mueve el pin a mano.', 'wc-envios-personalizados'),
                'confirmar'       => __('Confirmar ubicación', 'wc-envios-personalizados'),
                'confirmada'      => __('Ubicación confirmada', 'wc-envios-personalizados'),
                'cambiar'         => __('Cambiar', 'wc-envios-personalizados'),
                'sinResultados'   => __('No encontramos esa dirección. Mueve el pin en el mapa hasta tu ubicación.', 'wc-envios-personalizados'),
                'fueraZona'       => $ajustes['aviso_fuera'],
                'referencia'      => __('Punto de referencia (obligatorio)', 'wc-envios-personalizados'),
                'faltaConfirmar'  => __('Confirma tu ubicación en el mapa para continuar.', 'wc-envios-personalizados'),
                'faltaReferencia' => __('Escribe un punto de referencia para la entrega.', 'wc-envios-personalizados'),
            ],
        ]);
    }

    public static function integridad_css($etiqueta, $manejador) {
        if ($manejador !== 'wcep-leaflet') {
            return $etiqueta;
        }

        return str_replace(' href=', ' integrity="' . esc_attr(self::LEAFLET_CSS_SRI) . '" crossorigin="" href=', $etiqueta);
    }

    public static function integridad_js($etiqueta, $manejador) {
        if ($manejador !== 'wcep-leaflet') {
            return $etiqueta;
        }

        return str_replace(' src=', ' integrity="' . esc_attr(self::LEAFLET_JS_SRI) . '" crossorigin="" src=', $etiqueta);
    }

    // Solo cambia el texto de ayuda. La obligatoriedad se valida en validar(), con un mensaje
    // propio: el campo no tiene etiqueta y el aviso nativo de WooCommerce saldría sin nombre.
    public static function marcar_referencia($campos) {
        if (isset($campos['shipping']['shipping_address_2']) && self::visible()) {
            $campos['shipping']['shipping_address_2']['placeholder'] = __('Punto de referencia (obligatorio)', 'wc-envios-personalizados');
        }

        return $campos;
    }

    // ¿Este pedido tiene que traer pin? Solo si el visitante ve el mapa, hay algo que entregar y el
    // método elegido pide dirección.
    private static function aplica_al_pedido() {
        if (!self::visible() || !WCEP_Checkout::carrito_necesita_envio()) {
            return false;
        }

        $metodo_slug = isset($_POST['wcep_metodo_envio']) ? sanitize_text_field(wp_unslash($_POST['wcep_metodo_envio'])) : '';

        // Sin método no se exige nada: esa falta ya la reclama la validación del selector.
        return $metodo_slug !== '' && WCEP_Datos_Entrega::metodo_pide_direccion($metodo_slug);
    }

    private static function coordenadas_del_post() {
        $lat = self::coordenada(wp_unslash($_POST['wcep_entrega_lat'] ?? ''), -90, 90);
        $lng = self::coordenada(wp_unslash($_POST['wcep_entrega_lng'] ?? ''), -180, 180);

        return ($lat === null || $lng === null) ? null : [$lat, $lng];
    }

    public static function validar() {
        if (!self::aplica_al_pedido()) {
            return;
        }

        $confirmado = !empty($_POST['wcep_entrega_confirmada']);

        if (!$confirmado || !self::coordenadas_del_post()) {
            wc_add_notice(__('Confirma tu ubicación en el mapa de Delivery para continuar.', 'wc-envios-personalizados'), 'error');
        }

        $referencia = trim(sanitize_text_field(wp_unslash($_POST['shipping_address_2'] ?? '')));

        if ($referencia === '') {
            wc_add_notice(__('Escribe un punto de referencia para la entrega.', 'wc-envios-personalizados'), 'error');
        }
    }

    public static function guardar($pedido) {
        if (!self::aplica_al_pedido()) {
            return;
        }

        $coordenadas = self::coordenadas_del_post();
        if (!$coordenadas) {
            return;
        }

        // La zona se decide en el servidor: lo que mande el navegador no cuenta.
        $pedido->update_meta_data(self::META_LAT, (string) round($coordenadas[0], 6));
        $pedido->update_meta_data(self::META_LNG, (string) round($coordenadas[1], 6));
        $pedido->update_meta_data(self::META_FUERA_ZONA, self::dentro_de_zona($coordenadas[0], $coordenadas[1]) ? '0' : '1');
    }

    /* ---------- Pedido en el admin ---------- */

    public static function enlace_google_maps($lat, $lng) {
        return 'https://www.google.com/maps?q=' . rawurlencode($lat . ',' . $lng);
    }

    public static function mostrar_en_admin($pedido) {
        $lat = self::coordenada($pedido->get_meta(self::META_LAT), -90, 90);
        $lng = self::coordenada($pedido->get_meta(self::META_LNG), -180, 180);

        if ($lat === null || $lng === null) {
            return;
        }

        $enlace = self::enlace_google_maps($lat, $lng);

        echo '<div class="wcep-mapa-pedido" style="clear:both;margin-top:12px">';
        echo '<p><strong>' . esc_html__('Ubicación confirmada en el mapa', 'wc-envios-personalizados') . ':</strong><br>';
        echo '<a href="' . esc_url($enlace) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Ver en Google Maps', 'wc-envios-personalizados') . '</a>';
        echo ' <span style="color:#646970">(' . esc_html($lat . ', ' . $lng) . ')</span></p>';

        $referencia = $pedido->get_shipping_address_2();
        if ($referencia) {
            echo '<p><strong>' . esc_html__('Punto de referencia', 'wc-envios-personalizados') . ':</strong> ' . esc_html($referencia) . '</p>';
        }

        if ($pedido->get_meta(self::META_FUERA_ZONA) === '1') {
            echo '<p style="color:#b32d2e"><strong>' . esc_html__('Fuera de la zona de Delivery: confirmar con el cliente antes de despachar.', 'wc-envios-personalizados') . '</strong></p>';
        }

        // Mapa chico: el visor incrustado de OpenStreetMap, que no necesita clave ni JavaScript propio.
        $margen = 0.004;
        $caja   = implode(',', [$lng - $margen, $lat - $margen, $lng + $margen, $lat + $margen]);
        $visor  = 'https://www.openstreetmap.org/export/embed.html?bbox=' . rawurlencode($caja) . '&layer=mapnik&marker=' . rawurlencode($lat . ',' . $lng);

        echo '<iframe title="' . esc_attr__('Mapa de la entrega', 'wc-envios-personalizados') . '" src="' . esc_url($visor) . '" loading="lazy" style="width:100%;max-width:420px;height:220px;border:1px solid #c3c4c7;border-radius:4px"></iframe>';
        echo '</div>';
    }

    /* ---------- Página de ajustes ---------- */

    public static function agregar_pagina() {
        add_submenu_page(
            'edit.php?post_type=' . WCEP_Sede_CPT::POST_TYPE,
            __('Mapa de entrega', 'wc-envios-personalizados'),
            __('Mapa de entrega', 'wc-envios-personalizados'),
            'manage_woocommerce',
            self::SLUG_PAGINA,
            [__CLASS__, 'render']
        );
    }

    public static function procesar_formulario() {
        if (empty($_POST['wcep_mapa_entrega_guardar'])) {
            return;
        }
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('No tienes permiso para hacer esto.', 'wc-envios-personalizados'));
        }

        check_admin_referer(self::NONCE);

        $actuales = self::ajustes();
        $nuevos   = $actuales;

        $nuevos['activo']     = empty($_POST['activo']) ? '0' : '1';
        $nuevos['solo_admin'] = empty($_POST['solo_admin']) ? '0' : '1';
        $nuevos['google_key'] = sanitize_text_field(wp_unslash($_POST['google_key'] ?? ''));
        $nuevos['aviso_fuera'] = sanitize_textarea_field(wp_unslash($_POST['aviso_fuera'] ?? '')) ?: self::predeterminados()['aviso_fuera'];

        $limites = [
            'centro_lat' => [-90, 90], 'centro_lng' => [-180, 180],
            'zona_sur'   => [-90, 90], 'zona_norte' => [-90, 90],
            'zona_oeste' => [-180, 180], 'zona_este' => [-180, 180],
        ];

        // Un número inválido no se guarda: queda el valor anterior.
        foreach ($limites as $clave => $limite) {
            $numero = self::coordenada(wp_unslash($_POST[$clave] ?? ''), $limite[0], $limite[1]);
            if ($numero !== null) {
                $nuevos[$clave] = (string) $numero;
            }
        }

        // Una zona al revés dejaría a todos "fuera": se vuelve a la anterior.
        if ((float) $nuevos['zona_sur'] >= (float) $nuevos['zona_norte'] || (float) $nuevos['zona_oeste'] >= (float) $nuevos['zona_este']) {
            foreach (['zona_sur', 'zona_norte', 'zona_oeste', 'zona_este'] as $clave) {
                $nuevos[$clave] = $actuales[$clave];
            }
        }

        update_option(self::OPCION, $nuevos, false);

        wp_safe_redirect(add_query_arg([
            'post_type' => WCEP_Sede_CPT::POST_TYPE,
            'page'      => self::SLUG_PAGINA,
            'guardado'  => '1',
        ], admin_url('edit.php')));
        exit;
    }

    public static function render() {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $a = self::ajustes();

        if ($a['activo'] !== '1') {
            $estado = '<span style="color:#646970">' . esc_html__('APAGADO', 'wc-envios-personalizados') . '</span>';
        } elseif ($a['solo_admin'] === '1') {
            $estado = '<span style="color:#b26200">' . esc_html__('EN PRUEBA (solo administradores)', 'wc-envios-personalizados') . '</span>';
        } else {
            $estado = '<span style="color:#00843d">' . esc_html__('ACTIVO PARA TODOS', 'wc-envios-personalizados') . '</span>';
        }
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Mapa de entrega', 'wc-envios-personalizados'); ?></h1>
            <?php if (!empty($_GET['guardado'])) : ?>
                <div class="notice notice-success"><p><?php esc_html_e('Cambios guardados.', 'wc-envios-personalizados'); ?></p></div>
            <?php endif; ?>
            <p><?php esc_html_e('En los métodos que piden dirección (Delivery) el cliente confirma el punto exacto de entrega con un pin en el mapa. El punto queda guardado en el pedido, con un enlace a Google Maps.', 'wc-envios-personalizados'); ?></p>
            <h2><?php esc_html_e('Estado', 'wc-envios-personalizados'); ?>: <?php echo wp_kses_post($estado); ?></h2>

            <form method="post">
                <?php wp_nonce_field(self::NONCE); ?>
                <input type="hidden" name="wcep_mapa_entrega_guardar" value="1">
                <table class="form-table">
                    <tr>
                        <th><?php esc_html_e('Encendido', 'wc-envios-personalizados'); ?></th>
                        <td><label><input type="checkbox" name="activo" value="1" <?php checked($a['activo'], '1'); ?>> <?php esc_html_e('Sí', 'wc-envios-personalizados'); ?></label></td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('Solo administradores (prueba)', 'wc-envios-personalizados'); ?></th>
                        <td>
                            <label><input type="checkbox" name="solo_admin" value="1" <?php checked($a['solo_admin'], '1'); ?>> <?php esc_html_e('Sí, los clientes todavía no lo ven', 'wc-envios-personalizados'); ?></label>
                            <p class="description"><?php esc_html_e('Mientras esté marcado, a los clientes no se les muestra el mapa ni se les exige el pin ni el punto de referencia: compran como siempre.', 'wc-envios-personalizados'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('Centro del mapa', 'wc-envios-personalizados'); ?></th>
                        <td>
                            <?php esc_html_e('Latitud', 'wc-envios-personalizados'); ?> <input type="text" name="centro_lat" value="<?php echo esc_attr($a['centro_lat']); ?>" class="small-text" style="width:110px">
                            <?php esc_html_e('Longitud', 'wc-envios-personalizados'); ?> <input type="text" name="centro_lng" value="<?php echo esc_attr($a['centro_lng']); ?>" class="small-text" style="width:110px">
                            <p class="description"><?php esc_html_e('Dónde arranca el mapa cuando el cliente todavía no tiene dirección.', 'wc-envios-personalizados'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('Zona de Delivery', 'wc-envios-personalizados'); ?></th>
                        <td>
                            <?php esc_html_e('Norte', 'wc-envios-personalizados'); ?> <input type="text" name="zona_norte" value="<?php echo esc_attr($a['zona_norte']); ?>" style="width:110px">
                            <?php esc_html_e('Sur', 'wc-envios-personalizados'); ?> <input type="text" name="zona_sur" value="<?php echo esc_attr($a['zona_sur']); ?>" style="width:110px">
                            <?php esc_html_e('Oeste', 'wc-envios-personalizados'); ?> <input type="text" name="zona_oeste" value="<?php echo esc_attr($a['zona_oeste']); ?>" style="width:110px">
                            <?php esc_html_e('Este', 'wc-envios-personalizados'); ?> <input type="text" name="zona_este" value="<?php echo esc_attr($a['zona_este']); ?>" style="width:110px">
                            <p class="description"><?php esc_html_e('Rectángulo que cubre Caracas. El buscador solo sugiere direcciones dentro de él. Si el pin queda fuera, el cliente ve el aviso de abajo pero puede comprar, y el pedido queda marcado.', 'wc-envios-personalizados'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('Aviso fuera de zona', 'wc-envios-personalizados'); ?></th>
                        <td><textarea name="aviso_fuera" rows="3" style="width:100%;max-width:640px"><?php echo esc_textarea($a['aviso_fuera']); ?></textarea></td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('Proveedor del mapa', 'wc-envios-personalizados'); ?></th>
                        <td>
                            <p><strong>OpenStreetMap</strong> — <?php esc_html_e('gratis, sin cuenta ni clave.', 'wc-envios-personalizados'); ?></p>
                            <p style="margin-top:8px"><?php esc_html_e('Clave de Google Maps (para más adelante)', 'wc-envios-personalizados'); ?><br>
                            <input type="text" name="google_key" value="<?php echo esc_attr($a['google_key']); ?>" style="width:100%;max-width:420px" autocomplete="off"></p>
                            <p class="description"><?php esc_html_e('Todavía no se usa. Queda guardada para cuando se conecte Google Maps, que sugiere mejor las direcciones.', 'wc-envios-personalizados'); ?></p>
                        </td>
                    </tr>
                </table>
                <?php submit_button(__('Guardar cambios', 'wc-envios-personalizados')); ?>
            </form>
        </div>
        <?php
    }
}
