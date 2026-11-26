<?php
if (!defined('ABSPATH')) exit;

// DIAGNÓSTICO TEMPORAL (1.17.7). Se quita en la versión siguiente, una vez encontrado el culpable.
//
// WCEP_Pedido_Recibido corrige la dirección de "pedido recibido", que llega sin /finalizar-compra/.
// El registro de la 1.17.6 mostró que get_permalink() de la página de checkout es correcto en ese
// momento, así que la dirección se rompe en alguno de los filtros que WooCommerce aplica al armarla.
//
// Cuando hay que corregir un pedido, esto rehace el camino de WooCommerce paso a paso y, en cada
// filtro, corre una por una las funciones enganchadas, anotando de qué archivo y línea es cada una
// y cómo queda la dirección después. La que le quita /finalizar-compra/ es la culpable.
//
// Todo va a WooCommerce → Estado → Registros, fuente "wcep-diagnostico-url". Las direcciones se
// anotan sin parámetros: la clave del pedido permite verlo y no tiene que quedar en un registro.
class WCEP_Diagnostico_Url {

    const FUENTE_REGISTRO = 'wcep-diagnostico-url';

    private static $en_curso = false;
    private static $lineas   = [];

    public static function trazar($pedido) {
        static $trazados = [];

        if (self::$en_curso || !$pedido instanceof WC_Order || isset($trazados[$pedido->get_id()])) {
            return;
        }
        $trazados[$pedido->get_id()] = true;
        self::$en_curso = true;
        self::$lineas   = [];

        try {
            self::rehacer_camino($pedido);
        } catch (\Throwable $error) {
            self::anotar('Error durante el diagnóstico: ' . $error->getMessage());
        }

        self::$en_curso = false;

        if (function_exists('wc_get_logger')) {
            wc_get_logger()->info(
                "Pedido {$pedido->get_id()}\n" . implode("\n", self::$lineas),
                ['source' => self::FUENTE_REGISTRO]
            );
        }
    }

    // Los mismos pasos que WooCommerce da en WC_Order::get_checkout_order_received_url().
    private static function rehacer_camino($pedido) {
        $pedido_id = $pedido->get_id();

        self::anotar('Contexto: ' . (wp_doing_ajax() ? 'AJAX' : 'normal')
            . ' | wc-ajax=' . (isset($_GET['wc-ajax']) ? sanitize_key(wp_unslash($_GET['wc-ajax'])) : '-')
            . ' | permalink_structure=' . get_option('permalink_structure')
            . ' | WC ' . (defined('WC_VERSION') ? WC_VERSION : '?'));

        // 1. ID de la página de checkout.
        $id_opcion = (int) get_option('woocommerce_checkout_page_id');
        self::anotar("1. Opción woocommerce_checkout_page_id = $id_opcion");
        $pagina_id = self::correr_filtro('woocommerce_get_checkout_page_id', $id_opcion, []);

        // 2. Enlace de esa página.
        $enlace = $pagina_id > 0 ? (string) get_permalink($pagina_id) : '';
        self::anotar('2. get_permalink(' . $pagina_id . ') = ' . self::limpiar($enlace));
        $enlace = self::correr_filtro('woocommerce_get_checkout_page_permalink', $enlace, []);

        // 3. Dirección del checkout.
        $checkout = self::correr_filtro('woocommerce_get_checkout_url', $enlace, []);

        // 4. Endpoint "order-received", tal como lo resuelve WooCommerce.
        $variables = (WC()->query && method_exists(WC()->query, 'get_query_vars')) ? WC()->query->get_query_vars() : [];
        $endpoint  = !empty($variables['order-received']) ? $variables['order-received'] : 'order-received';
        self::anotar('4. Endpoint order-received resuelto como "' . $endpoint . '"');

        $sin_filtro = trailingslashit($checkout) . trailingslashit($endpoint) . user_trailingslashit($pedido_id);
        self::anotar('   Dirección armada antes del filtro = ' . self::limpiar($sin_filtro));
        $url = self::correr_filtro('woocommerce_get_endpoint_url', $sin_filtro, [$endpoint, $pedido_id, $checkout]);

        // 5. El filtro final de la dirección de pedido recibido (sin nuestras propias funciones).
        $url = add_query_arg('key', 'OCULTA', $url);
        self::correr_filtro('woocommerce_get_checkout_order_received_url', $url, [$pedido]);

        // Control: lo que devuelven de verdad las funciones de WooCommerce en este mismo momento.
        self::anotar('Control: wc_get_checkout_url() = ' . self::limpiar(wc_get_checkout_url()));
        self::anotar('Control: wc_get_endpoint_url(order-received) = '
            . self::limpiar(wc_get_endpoint_url('order-received', $pedido_id, wc_get_checkout_url())));
    }

    // Corre las funciones enganchadas a un filtro una por una, en el orden de WordPress, y anota
    // cuáles cambian el valor. Las de este plugin se saltan para no entrar en bucle.
    private static function correr_filtro($filtro, $valor, array $argumentos) {
        global $wp_filter;

        if (empty($wp_filter[$filtro]) || empty($wp_filter[$filtro]->callbacks)) {
            self::anotar("   [$filtro] sin funciones enganchadas");
            return $valor;
        }

        $prioridades = $wp_filter[$filtro]->callbacks;
        ksort($prioridades);

        foreach ($prioridades as $prioridad => $funciones) {
            foreach ($funciones as $funcion) {
                $nombre = self::nombre_de($funcion['function']);

                if (strpos($nombre, 'WCEP_') === 0) {
                    self::anotar("   [$filtro] p$prioridad $nombre (de este plugin, se salta)");
                    continue;
                }

                $antes      = $valor;
                $parametros = array_slice(array_merge([$valor], $argumentos), 0, max(1, (int) $funcion['accepted_args']));
                $valor      = call_user_func_array($funcion['function'], $parametros);

                $cambio = ($antes === $valor)
                    ? 'sin cambios'
                    : 'CAMBIÓ: ' . self::limpiar($antes) . '  ->  ' . self::limpiar($valor);

                self::anotar("   [$filtro] p$prioridad $nombre @ " . self::origen_de($funcion['function']) . " | $cambio");
            }
        }

        return $valor;
    }

    private static function nombre_de($funcion) {
        if (is_string($funcion)) {
            return $funcion;
        }
        if (is_array($funcion)) {
            $clase = is_object($funcion[0]) ? get_class($funcion[0]) : (string) $funcion[0];
            return $clase . '::' . $funcion[1];
        }
        if ($funcion instanceof \Closure) {
            return 'closure';
        }
        return is_object($funcion) ? get_class($funcion) . '::__invoke' : '?';
    }

    // Archivo y línea donde está definida la función, relativos a wp-content.
    private static function origen_de($funcion) {
        try {
            if (is_array($funcion)) {
                $reflexion = new \ReflectionMethod($funcion[0], $funcion[1]);
            } elseif (is_string($funcion) && strpos($funcion, '::') !== false) {
                $reflexion = new \ReflectionMethod($funcion);
            } elseif (is_object($funcion) && !($funcion instanceof \Closure)) {
                $reflexion = new \ReflectionMethod($funcion, '__invoke');
            } else {
                $reflexion = new \ReflectionFunction($funcion);
            }

            $archivo = (string) $reflexion->getFileName();
            $archivo = str_replace(wp_normalize_path(WP_CONTENT_DIR), 'wp-content', wp_normalize_path($archivo));

            return $archivo . ':' . $reflexion->getStartLine();
        } catch (\Throwable $error) {
            return '(origen desconocido)';
        }
    }

    // Sin parámetros: la clave del pedido no debe quedar en el registro.
    private static function limpiar($valor) {
        if (!is_string($valor)) {
            return is_scalar($valor) ? (string) $valor : gettype($valor);
        }
        return strtok($valor, '?') ?: $valor;
    }

    private static function anotar($linea) {
        self::$lineas[] = $linea;
    }
}
