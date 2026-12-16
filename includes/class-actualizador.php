<?php
if (!defined('ABSPATH')) exit;

// Actualizaciones desde los Releases de GitHub, sin subir el ZIP a mano.
//
// La cabecera del plugin declara "Update URI: https://github.com/...". Con eso WordPress (5.8+)
// deja de preguntarle a wordpress.org por este plugin y en su lugar dispara el filtro
// update_plugins_github.com, que es donde se le dice cuál es la última versión y de dónde bajarla.
// WordPress compara esa versión con la instalada y, si es mayor, muestra el aviso de siempre en
// Plugins con el enlace "Actualizar ahora".
//
// La última versión es el último Release publicado del repositorio, y el paquete es el
// wc-envios-personalizados.zip adjunto a ese Release. Lo arma la GitHub Action
// (.github/workflows/publicar-version.yml) con bin/empaquetar.py, el mismo script del empaquetado
// manual: el ZIP del código fuente que GitHub genera solo NO sirve, porque su carpeta raíz lleva
// el sufijo de la versión y trae node_modules/src fuera, y WordPress terminaría instalando una
// copia del plugin en una carpeta nueva.
class WCEP_Actualizador {

    const REPO    = 'Kromaticos-tech/wc-envios-personalizados';
    const PAQUETE = 'wc-envios-personalizados.zip';
    const SLUG    = 'wc-envios-personalizados';

    // Lo que devolvió GitHub se guarda unas horas. La API sin token permite 60 consultas por hora
    // y por IP, y en un hosting compartido esa IP la usan muchos sitios.
    const CACHE          = 'wcep_release_github';
    const DURACION_CACHE = 6 * HOUR_IN_SECONDS;

    public static function init() {
        add_filter('update_plugins_github.com', [__CLASS__, 'informar_actualizacion'], 10, 3);
        add_filter('plugins_api', [__CLASS__, 'detalles'], 20, 3);

        // Tras actualizar, la próxima consulta vuelve a GitHub en vez de usar lo guardado.
        add_action('upgrader_process_complete', [__CLASS__, 'olvidar_cache']);
    }

    public static function olvidar_cache() {
        delete_site_transient(self::CACHE);
    }

    private static function archivo_plugin() {
        return plugin_basename(WCEP_PATH . 'wc-envios-personalizados.php');
    }

    // Último Release de GitHub como ['version', 'paquete', 'url', 'notas', 'fecha'], o null si no
    // se pudo saber (sin red, límite de la API, Release sin el ZIP adjunto).
    private static function ultimo_release() {
        // "Buscar actualizaciones" en Escritorio → Actualizaciones manda force-check=1: ahí el
        // administrador quiere la respuesta de ahora, no la de hace seis horas.
        if (is_admin() && !empty($_GET['force-check'])) {
            self::olvidar_cache();
        }

        $guardado = get_site_transient(self::CACHE);
        if (is_array($guardado)) {
            return $guardado ?: null;
        }

        $respuesta = wp_remote_get('https://api.github.com/repos/' . self::REPO . '/releases/latest', [
            'timeout' => 10,
            'headers' => [
                'Accept'     => 'application/vnd.github+json',
                'User-Agent' => self::SLUG,
            ],
        ]);

        $release = null;

        if (!is_wp_error($respuesta) && wp_remote_retrieve_response_code($respuesta) === 200) {
            $datos = json_decode(wp_remote_retrieve_body($respuesta), true);
            $release = self::leer_release(is_array($datos) ? $datos : []);
        }

        // Un fallo también se guarda (vacío), pero solo una hora: así un GitHub caído no frena
        // cada carga del admin con una petición de 10 segundos.
        set_site_transient(self::CACHE, $release ?: [], $release ? self::DURACION_CACHE : HOUR_IN_SECONDS);

        return $release;
    }

    private static function leer_release(array $datos) {
        $version = ltrim((string) ($datos['tag_name'] ?? ''), 'vV');
        if ($version === '' || !empty($datos['draft']) || !empty($datos['prerelease'])) {
            return null;
        }

        foreach ((array) ($datos['assets'] ?? []) as $adjunto) {
            if (($adjunto['name'] ?? '') === self::PAQUETE && !empty($adjunto['browser_download_url'])) {
                return [
                    'version' => $version,
                    'paquete' => $adjunto['browser_download_url'],
                    'url'     => $datos['html_url'] ?? 'https://github.com/' . self::REPO,
                    'notas'   => (string) ($datos['body'] ?? ''),
                    'fecha'   => (string) ($datos['published_at'] ?? ''),
                ];
            }
        }

        return null;
    }

    // WordPress decide solo si hay actualización: compara 'version' con la instalada.
    public static function informar_actualizacion($actualizacion, $datos_plugin, $archivo) {
        if ($archivo !== self::archivo_plugin()) {
            return $actualizacion;
        }

        $release = self::ultimo_release();
        if (!$release) {
            return $actualizacion;
        }

        return [
            'id'      => 'https://github.com/' . self::REPO,
            'slug'    => self::SLUG,
            'version' => $release['version'],
            'url'     => $release['url'],
            'package' => $release['paquete'],
        ];
    }

    // Ventana de "Ver detalles de la versión X": sin esto WordPress la busca en wordpress.org y
    // muestra "Plugin no encontrado".
    public static function detalles($resultado, $accion, $argumentos) {
        if ($accion !== 'plugin_information' || ($argumentos->slug ?? '') !== self::SLUG) {
            return $resultado;
        }

        $release = self::ultimo_release();
        if (!$release) {
            return $resultado;
        }

        $datos_plugin = get_plugin_data(WCEP_PATH . 'wc-envios-personalizados.php', false, false);
        $notas        = $release['notas'] !== '' ? $release['notas'] : __('Sin notas para esta versión.', 'wc-envios-personalizados');

        return (object) [
            'name'          => $datos_plugin['Name'],
            'slug'          => self::SLUG,
            'version'       => $release['version'],
            'author'        => $datos_plugin['Author'],
            'homepage'      => $release['url'],
            'download_link' => $release['paquete'],
            'last_updated'  => $release['fecha'],
            'sections'      => [
                'changelog' => '<h4>' . esc_html($release['version']) . '</h4>' . wpautop(esc_html($notas)),
            ],
        ];
    }
}
