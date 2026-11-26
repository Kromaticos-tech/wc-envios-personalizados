<?php
if (!defined('ABSPATH')) exit;

// Corrige la dirección de "pedido recibido" (la pantalla de "Gracias por tu compra").
//
// En Beco, al terminar de pagar, WooCommerce mandaba al cliente a /order-received/123/?key=…, sin
// el /finalizar-compra/ delante, y esa dirección da 404: el cliente pagaba y veía "Página no
// encontrada". La página de checkout está bien configurada; es durante el procesamiento del pago
// que algo (otro plugin, todavía sin identificar) hace que la dirección se arme sobre la portada.
//
// La 1.17.5 rearmaba la dirección con get_permalink() de la página de checkout y no alcanzó: el
// pedido de prueba siguió cayendo en el 404. Por eso ahora:
//
// 1. La base se arma con la ruta guardada de la página (get_page_uri), que no pasa por los filtros
//    de enlaces de WordPress. Si lo que falla es justamente get_permalink(), esto no depende de él.
// 2. Además de los filtros de la dirección, se corrige el resultado final del pago
//    (woocommerce_payment_successful_result), que es lo último que se le manda al navegador.
// 3. Cada corrección se anota en WooCommerce → Estado → Registros (fuente "wcep-pedido-recibido")
//    con lo que devolvía get_permalink(), para poder encontrar al plugin que lo rompe.
//
// Solo actúa si la dirección no apunta ya a la página de checkout: si un día se arregla la causa,
// esto deja de intervenir solo.
class WCEP_Pedido_Recibido {

    const FUENTE_REGISTRO = 'wcep-pedido-recibido';

    public static function init() {
        add_filter('woocommerce_get_checkout_order_received_url', [__CLASS__, 'corregir_url'], 999, 2);
        add_filter('woocommerce_get_return_url', [__CLASS__, 'corregir_url'], 999, 2);
        add_filter('woocommerce_payment_successful_result', [__CLASS__, 'corregir_resultado'], 999, 2);
    }

    // Dirección de la página de checkout configurada, armada a mano desde su ruta guardada, o ''
    // si no hay una publicada.
    private static function url_checkout() {
        $pagina_id = (int) get_option('woocommerce_checkout_page_id');

        if ($pagina_id <= 0 || get_post_status($pagina_id) !== 'publish') {
            return '';
        }

        $ruta = get_page_uri($pagina_id);
        if (!$ruta) {
            return '';
        }

        return trailingslashit(home_url(user_trailingslashit($ruta)));
    }

    public static function corregir_url($url, $pedido = null) {
        if (!$pedido instanceof WC_Order || !is_string($url) || $url === '') {
            return $url;
        }

        $base = self::url_checkout();
        if (!$base) {
            return $url;
        }

        // Ya apunta a la página de checkout: no hay nada que corregir. Se compara la ruta y no la
        // dirección completa, para no depender de http/https ni de www.
        $ruta_base = wp_parse_url($base, PHP_URL_PATH);
        $ruta_url  = (string) wp_parse_url($url, PHP_URL_PATH);
        if ($ruta_base && $ruta_base !== '/' && strpos($ruta_url, $ruta_base) === 0) {
            return $url;
        }

        // Solo se corrige la dirección de "pedido recibido". Una pasarela que mande a su propia
        // página (o a pagar en otro sitio) no se toca.
        $endpoint = get_option('woocommerce_checkout_order_received_endpoint', 'order-received');
        if (!$endpoint || strpos($ruta_url, '/' . $endpoint . '/') === false) {
            return $url;
        }

        $corregida = trailingslashit($base) . user_trailingslashit($endpoint . '/' . $pedido->get_id());

        // Se conservan los parámetros que traía (la clave del pedido, el utm_nooverride de
        // Analytics, etc.). La clave se asegura igual: sin ella WooCommerce no muestra el pedido.
        $parametros = [];
        $consulta   = wp_parse_url($url, PHP_URL_QUERY);
        if ($consulta) {
            parse_str($consulta, $parametros);
        }
        $parametros        = array_filter($parametros, 'is_scalar');
        $parametros['key'] = $pedido->get_order_key();

        $corregida = add_query_arg(array_map('rawurlencode', $parametros), $corregida);

        self::registrar($pedido);

        // Diagnóstico temporal (1.17.7): rehace el camino de WooCommerce para encontrar qué filtro
        // rompe la dirección. Se quita junto con su clase en la versión siguiente.
        if (class_exists('WCEP_Diagnostico_Url')) {
            WCEP_Diagnostico_Url::trazar($pedido);
        }

        return $corregida;
    }

    // Lo último que el checkout le manda al navegador. Si algo cambió la dirección después de los
    // filtros de arriba, se corrige acá.
    public static function corregir_resultado($resultado, $pedido_id = 0) {
        if (!is_array($resultado) || empty($resultado['redirect'])) {
            return $resultado;
        }

        $pedido = wc_get_order($pedido_id);
        if ($pedido) {
            $resultado['redirect'] = self::corregir_url($resultado['redirect'], $pedido);
        }

        return $resultado;
    }

    // Una línea por pedido en el registro de WooCommerce con lo que devolvían get_permalink() y
    // wc_get_page_id() en ese momento: es la pista para dar con el plugin que rompe la dirección.
    // Las direcciones no se anotan porque llevan la clave del pedido, que permite verlo.
    private static function registrar($pedido) {
        static $registrados = [];

        $pedido_id = $pedido->get_id();
        if (isset($registrados[$pedido_id]) || !function_exists('wc_get_logger')) {
            return;
        }
        $registrados[$pedido_id] = true;

        $pagina_id = (int) get_option('woocommerce_checkout_page_id');

        wc_get_logger()->info(
            sprintf(
                'Pedido %d: dirección corregida. Venía sin la página de checkout. get_permalink(%d) = %s | wc_get_page_id(checkout) = %s | filtro = %s',
                $pedido_id,
                $pagina_id,
                (string) get_permalink($pagina_id),
                function_exists('wc_get_page_id') ? (string) wc_get_page_id('checkout') : '?',
                current_filter()
            ),
            ['source' => self::FUENTE_REGISTRO]
        );
    }
}
