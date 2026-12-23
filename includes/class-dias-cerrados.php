<?php
if (!defined('ABSPATH')) exit;

// Días en que la tienda no abre (feriados, inventario, una sede en remodelación…).
//
// Es una lista que el cliente carga y borra desde el admin, no fechas escritas en el código: los
// feriados cambian de un año a otro y cada cierre puede tocar solo algunos métodos o algunas sedes.
//
// Cada cierre dice:
//   - desde / hasta (un solo día o un rango),
//   - a qué métodos de envío aplica (Pick-up, Delivery…),
//   - a qué sedes aplica (todas, o una lista). Las sedes solo cuentan para los métodos que eligen
//     sede; Delivery no tiene sede, así que se corre siempre que su casilla esté marcada,
//   - un mensaje opcional para el cliente.
//
// Qué hace el cierre: si la fecha que se le iba a prometer al cliente cae en un día cerrado, se
// corre al siguiente día abierto. No se oculta nada: un cliente que compra el 24 tiene que poder
// pagar igual y ver cuándo le llega.
class WCEP_Dias_Cerrados {

    const OPCION         = 'wcep_dias_cerrados';
    const OPCION_MENSAJE = 'wcep_dias_cerrados_mensaje';
    const SLUG_PAGINA    = 'wcep-dias-cerrados';
    const NONCE          = 'wcep_dias_cerrados';

    // Tope de vueltas al buscar el siguiente día abierto. Un año entero cerrado sería un error de
    // carga: antes que colgar el checkout, se devuelve la última fecha probada.
    const TOPE_VUELTAS = 400;

    const OPCION_SEMBRADO = 'wcep_dias_cerrados_sembrados';

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'agregar_pagina']);
        add_action('admin_init', [__CLASS__, 'procesar_formulario']);
        add_action('init', [__CLASS__, 'sembrar_predeterminados'], 100);
        add_action('init', [__CLASS__, 'migrar_primero_enero'], 101);
    }

    const OPCION_MIGRADO_1_ENERO = 'wcep_dias_cerrados_1_enero';

    // 1.19.1: la tienda confirmó que el 1 de enero SÍ abre, desde las 2:00 pm. El cierre sembrado
    // en la 1.19.0 (31/12 → 01/01 entero) se parte en dos: el 31 cerrado todo el día y el 1 abierto
    // desde las 14:00. Solo si el cierre sigue exactamente como se sembró: si alguien ya lo tocó a
    // mano, se respeta.
    public static function migrar_primero_enero() {
        if (get_option(self::OPCION_MIGRADO_1_ENERO)) {
            return;
        }

        update_option(self::OPCION_MIGRADO_1_ENERO, '1');

        $cierres = (array) get_option(self::OPCION, []);
        $nuevos  = [];

        foreach ($cierres as $indice => $cierre) {
            if (is_array($cierre)
                && ($cierre['desde'] ?? '') === '2026-12-31'
                && ($cierre['hasta'] ?? '') === '2027-01-01'
                && (string) ($cierre['abre'] ?? '') === '') {
                $cierres[$indice]['hasta'] = '2026-12-31';
                $nuevos[] = array_merge($cierre, [
                    'id'    => wp_generate_uuid4(),
                    'desde' => '2027-01-01',
                    'hasta' => '2027-01-01',
                    'abre'  => '14:00',
                ]);
            }
        }

        if ($nuevos) {
            update_option(self::OPCION, array_merge($cierres, $nuevos), false);
        }
    }

    // Los cierres de fin de año 2026 que pidió la tienda (24–25 de diciembre y 31 de diciembre–1 de
    // enero, Pick-up y Delivery, todas las sedes; el 1 de enero abre desde las 2:00 pm). Se cargan una sola vez: si después se borran
    // desde el admin, no vuelven a aparecer.
    public static function sembrar_predeterminados() {
        if (get_option(self::OPCION_SEMBRADO)) {
            return;
        }

        update_option(self::OPCION_SEMBRADO, '1');
        update_option(self::OPCION_MIGRADO_1_ENERO, '1'); // ya se siembra con el 1 de enero parcial

        $metodos = [];
        foreach (['pickup', 'delivery'] as $slug) {
            if (term_exists($slug, 'metodo_envio')) {
                $metodos[] = $slug;
            }
        }
        if (!$metodos) {
            return; // Sitio sin esos métodos: no hay qué sembrar.
        }

        $cierres = (array) get_option(self::OPCION, []);

        foreach ([['2026-12-24', '2026-12-25', ''], ['2026-12-31', '2026-12-31', ''], ['2027-01-01', '2027-01-01', '14:00']] as $rango) {
            $cierres[] = [
                'id'      => wp_generate_uuid4(),
                'desde'   => $rango[0],
                'hasta'   => $rango[1],
                'abre'    => $rango[2],
                'metodos' => $metodos,
                'sedes'   => 'todas',
                'mensaje' => '',
            ];
        }

        update_option(self::OPCION, $cierres, false);
    }

    // --- Lectura -------------------------------------------------------------------------------

    public static function mensaje_predeterminado() {
        return __('Por feriado la tienda estará cerrada. Tu pedido estará disponible a partir del {fecha}.', 'wc-envios-personalizados');
    }

    // Para los días que abren tarde ("Abre a las…"). {desde} = el día, {abre} = la hora.
    public static function mensaje_parcial_predeterminado() {
        return __('El {desde} la tienda abre a partir de las {abre}.', 'wc-envios-personalizados');
    }

    // Para los días que cierran temprano ("Cierra a las…"). {desde} = el día, {cierra} = la hora.
    public static function mensaje_cierra_predeterminado() {
        return __('El {desde} los envíos son solo hasta las {cierra}.', 'wc-envios-personalizados');
    }

    public static function mensaje_general() {
        $guardado = trim((string) get_option(self::OPCION_MENSAJE, ''));

        return $guardado !== '' ? $guardado : self::mensaje_predeterminado();
    }

    // Lista guardada, ordenada por fecha de inicio. Lo que no tenga fechas válidas se descarta al
    // leer, para que un dato roto no tumbe el checkout.
    public static function cierres() {
        $guardados = get_option(self::OPCION, []);
        $cierres   = [];

        foreach ((array) $guardados as $cierre) {
            $limpio = self::normalizar($cierre);
            if ($limpio) {
                $cierres[] = $limpio;
            }
        }

        usort($cierres, function ($a, $b) {
            return strcmp($a['desde'], $b['desde']);
        });

        return $cierres;
    }

    private static function normalizar($cierre) {
        if (!is_array($cierre)) {
            return null;
        }

        $desde = self::fecha_valida($cierre['desde'] ?? '');
        $hasta = self::fecha_valida($cierre['hasta'] ?? '') ?: $desde;

        if (!$desde) {
            return null;
        }
        if ($hasta < $desde) {
            $hasta = $desde;
        }

        $sedes = $cierre['sedes'] ?? 'todas';

        return [
            'id'      => (string) ($cierre['id'] ?? md5($desde . $hasta)),
            'desde'   => $desde,
            'hasta'   => $hasta,
            'metodos' => array_values(array_filter(array_map('sanitize_key', (array) ($cierre['metodos'] ?? [])))),
            'sedes'   => $sedes === 'todas' ? 'todas' : array_values(array_filter(array_map('absint', (array) $sedes))),
            'mensaje' => (string) ($cierre['mensaje'] ?? ''),
            // Vacío = cerrado todo el día. Con hora = ese día se abre a esa hora: solo se corre lo
            // que empiece antes.
            'abre'    => self::hora_valida($cierre['abre'] ?? ''),
            // Con hora = ese día los horarios de delivery que empiezan a esa hora o después se corren
            // al siguiente día abierto (margen antes de cerrar). No cambia el retiro.
            'cierra'  => self::hora_valida($cierre['cierra'] ?? ''),
        ];
    }

    // ¿Es un día que abre aunque sea un rato ("Abre a las…" o "Cierra a las…")?
    public static function es_parcial(array $cierre) {
        return $cierre['abre'] !== '' || ($cierre['cierra'] ?? '') !== '';
    }

    // "HH:MM" o ''.
    public static function hora_valida($valor) {
        $valor = trim((string) $valor);

        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $valor) ? $valor : '';
    }

    // "AAAA-MM-DD" o ''. Se comprueba que la fecha exista (31 de febrero no).
    public static function fecha_valida($valor) {
        $valor = trim((string) $valor);

        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $valor, $partes)) {
            return '';
        }

        return checkdate((int) $partes[2], (int) $partes[3], (int) $partes[1]) ? $valor : '';
    }

    // ¿Este cierre toca a este día, método y sede?
    public static function aplica(array $cierre, $dia_ymd, $metodo_slug, $sede_id = 0) {
        if ($dia_ymd < $cierre['desde'] || $dia_ymd > $cierre['hasta']) {
            return false;
        }
        if (!in_array((string) $metodo_slug, $cierre['metodos'], true)) {
            return false;
        }
        // Métodos sin sede (Delivery): basta con que el método esté marcado.
        if (!$sede_id || $cierre['sedes'] === 'todas') {
            return true;
        }

        return in_array((int) $sede_id, $cierre['sedes'], true);
    }

    // Primer cierre que toca esa fecha, o null si ese día se abre.
    public static function cierre_en(DateTimeImmutable $fecha, $metodo_slug, $sede_id = 0, ?array $cierres = null) {
        $dia     = $fecha->format('Y-m-d');
        $parcial = null;

        // Si un cierre de todo el día y uno parcial se pisan, gana el de todo el día.
        foreach ($cierres ?? self::cierres() as $cierre) {
            if (self::aplica($cierre, $dia, $metodo_slug, $sede_id)) {
                if (!self::es_parcial($cierre)) {
                    return $cierre;
                }
                $parcial = $parcial ?: $cierre;
            }
        }

        return $parcial;
    }

    // Corre una fecha hasta el siguiente día abierto.
    //
    // $paso es cuánto se avanza cada vez: 1 día para las reglas diarias (Caracas: "a partir de
    // mañana") y 7 para las semanales (Interior: "el viernes"), que así caen en el siguiente viernes
    // abierto en vez de en un sábado que la logística quizá no cubre. Eso lo decide el grupo de
    // horario en "Si la fecha cae en un día cerrado".
    //
    // Días que abren tarde ("Abre a las 14:00"):
    //   - con $minutos (Delivery: hora de inicio de la franja), el día cuenta como abierto solo si
    //     la franja empieza a esa hora o después; si no, se corre como un día cerrado.
    //   - sin $minutos (Pick-up), el día cuenta como abierto y se devuelve en 'abre' la hora de
    //     apertura, para que el retiro no se prometa antes de que abran.
    //
    // Devuelve la fecha final, el primer cierre que la movió (null si no se movió), que es el que
    // aporta el mensaje, y si el día final abre tarde, 'abre' (minutos) y 'parcial' (ese cierre).
    public static function correr(DateTimeImmutable $fecha, $metodo_slug, $sede_id = 0, $paso = 1, $minutos = null) {
        $cierres = self::cierres();
        $paso    = max(1, (int) $paso);
        $primero = null;
        $abre    = null;
        $parcial = null;
        $vueltas = 0;

        while ($vueltas++ < self::TOPE_VUELTAS) {
            $cierre = self::cierre_en($fecha, $metodo_slug, $sede_id, $cierres);
            if (!$cierre) {
                break;
            }

            if (self::es_parcial($cierre)) {
                $abre_minutos = $cierre['abre'] !== '' ? WCEP_Horarios::a_minutos($cierre['abre']) : 0;
                $cierra       = (string) ($cierre['cierra'] ?? '');
                $abierto      = $minutos === null
                    || ((int) $minutos >= $abre_minutos
                        && ($cierra === '' || (int) $minutos < WCEP_Horarios::a_minutos($cierra)));

                if ($abierto) {
                    $abre    = $cierre['abre'] !== '' ? $abre_minutos : null;
                    $parcial = $cierre['abre'] !== '' ? $cierre : null;
                    break;
                }
            }

            $primero = $primero ?: $cierre;
            $fecha   = $fecha->modify('+' . $paso . ' days');
        }

        return ['fecha' => $fecha, 'cierre' => $primero, 'abre' => $abre, 'parcial' => $parcial];
    }

    // Texto para el cliente cuando un cierre le movió la fecha.
    public static function aviso(array $cierre, DateTimeImmutable $fecha, ?DateTimeImmutable $ahora = null) {
        $ahora = $ahora ?: WCEP_Horarios::ahora();

        if (trim($cierre['mensaje']) !== '') {
            $plantilla = $cierre['mensaje'];
        } else {
            if ($cierre['abre'] !== '') {
                $plantilla = self::mensaje_parcial_predeterminado();
            } elseif (($cierre['cierra'] ?? '') !== '') {
                $plantilla = self::mensaje_cierra_predeterminado();
            } else {
                $plantilla = self::mensaje_general();
            }
        }

        return strtr($plantilla, [
            '{abre}'  => WCEP_Horarios::formatear_hora($cierre['abre']),
            '{cierra}' => ($cierre['cierra'] ?? '') !== '' ? WCEP_Horarios::formatear_hora($cierre['cierra']) : '',
            '{fecha}' => WCEP_Horarios::etiqueta_fecha($fecha, $ahora, false),
            '{desde}' => WCEP_Horarios::etiqueta_fecha(new DateTimeImmutable($cierre['desde'], WCEP_Horarios::zona()), $ahora, false),
            '{hasta}' => WCEP_Horarios::etiqueta_fecha(new DateTimeImmutable($cierre['hasta'], WCEP_Horarios::zona()), $ahora, false),
        ]);
    }

    // Lo que necesita el cálculo de franjas de Delivery: una función que recibe la fecha de cada
    // franja y devuelve la fecha corrida y el aviso.
    public static function ajustador_franjas($metodo_slug, ?DateTimeImmutable $ahora = null) {
        return function (DateTimeImmutable $fecha, $minutos_inicio = 0) use ($metodo_slug, $ahora) {
            $corrida = self::correr($fecha, $metodo_slug, 0, 1, (int) $minutos_inicio);

            return [
                'fecha' => $corrida['fecha'],
                'aviso' => $corrida['cierre'] ? self::aviso($corrida['cierre'], $corrida['fecha'], $ahora) : '',
            ];
        };
    }

    // --- Pantalla del admin --------------------------------------------------------------------

    public static function agregar_pagina() {
        add_submenu_page(
            'edit.php?post_type=' . WCEP_Sede_CPT::POST_TYPE,
            __('Días cerrados', 'wc-envios-personalizados'),
            __('Días cerrados', 'wc-envios-personalizados'),
            'manage_woocommerce',
            self::SLUG_PAGINA,
            [__CLASS__, 'render']
        );
    }

    private static function url_pagina($extra = []) {
        return add_query_arg(array_merge([
            'post_type' => WCEP_Sede_CPT::POST_TYPE,
            'page'      => self::SLUG_PAGINA,
        ], $extra), admin_url('edit.php'));
    }

    // Sedes que tienen grupo de horario: son las únicas con fecha de retiro, así que son las únicas
    // que tiene sentido elegir. (Las cientos de oficinas de Zoom no tienen grupo y no aparecen.)
    public static function sedes_con_grupo() {
        $sedes = [];

        foreach (WCEP_Grupo_Horario::grupos() as $grupo) {
            $ids = get_posts([
                'post_type'      => array_keys(WCEP_Sede_CPT::post_types_disponibles()),
                'posts_per_page' => -1,
                'post_status'    => 'any',
                'fields'         => 'ids',
                'orderby'        => 'title',
                'order'          => 'ASC',
                'tax_query'      => [[
                    'taxonomy' => WCEP_Grupo_Horario::TAXONOMIA,
                    'terms'    => [$grupo->term_id],
                ]],
            ]);

            foreach ($ids as $id) {
                $sedes[$id] = ['nombre' => get_the_title($id), 'grupo' => $grupo->name];
            }
        }

        return $sedes;
    }

    // Método con el que se retira en una sede: el primero que pide sede y saca las sedes del
    // mismo post type. Sirve para el simulador.
    private static function metodo_de_sede($sede_id) {
        $post_type = get_post_type($sede_id);

        foreach (WCEP_Checkout::metodos_ordenados() as $termino) {
            if (get_term_meta($termino->term_id, 'requiere_sede', true) === '1'
                && WCEP_Sede_CPT::post_type_de_termino($termino->term_id) === $post_type) {
                return $termino->slug;
            }
        }

        return '';
    }

    public static function procesar_formulario() {
        if (empty($_POST['wcep_dias_cerrados_accion'])) {
            return;
        }
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('No tienes permiso para hacer esto.', 'wc-envios-personalizados'));
        }

        check_admin_referer(self::NONCE);

        $accion  = sanitize_key(wp_unslash($_POST['wcep_dias_cerrados_accion']));
        $cierres = self::cierres();
        $aviso   = 'ok';

        if ($accion === 'agregar') {
            $desde = self::fecha_valida(wp_unslash($_POST['desde'] ?? ''));
            $hasta = self::fecha_valida(wp_unslash($_POST['hasta'] ?? '')) ?: $desde;

            $metodos = array_values(array_filter(array_map('sanitize_key', (array) wp_unslash($_POST['metodos'] ?? []))));

            if (!$desde || !$metodos) {
                $aviso = 'faltan';
            } else {
                $todas = ($_POST['sedes_modo'] ?? 'todas') === 'todas';
                $sedes = $todas ? 'todas' : array_values(array_filter(array_map('absint', (array) ($_POST['sedes'] ?? []))));

                if (!$todas && !$sedes) {
                    $aviso = 'sin_sedes';
                } else {
                    $cierres[] = [
                        'id'      => wp_generate_uuid4(),
                        'desde'   => $desde,
                        'hasta'   => max($desde, $hasta),
                        'metodos' => $metodos,
                        'sedes'   => $sedes,
                        'mensaje' => sanitize_text_field(wp_unslash($_POST['mensaje'] ?? '')),
                        'abre'    => self::hora_valida(wp_unslash($_POST['abre'] ?? '')),
                        'cierra'  => self::hora_valida(wp_unslash($_POST['cierra'] ?? '')),
                    ];
                }
            }
        }

        if ($accion === 'eliminar') {
            $id      = sanitize_text_field(wp_unslash($_POST['id'] ?? ''));
            $cierres = array_values(array_filter($cierres, function ($cierre) use ($id) {
                return $cierre['id'] !== $id;
            }));
        }

        if ($accion === 'mensaje') {
            update_option(self::OPCION_MENSAJE, sanitize_text_field(wp_unslash($_POST['mensaje_general'] ?? '')));
        }

        if ($aviso === 'ok' && $accion !== 'mensaje') {
            update_option(self::OPCION, $cierres, false);
        }

        wp_safe_redirect(self::url_pagina(['wcep_aviso' => $aviso]));
        exit;
    }

    public static function render() {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $cierres = self::cierres();
        $metodos = WCEP_Checkout::metodos_ordenados();
        $sedes   = self::sedes_con_grupo();
        $ahora   = WCEP_Horarios::ahora();
        $hoy     = $ahora->format('Y-m-d');

        $nombres_metodo = [];
        foreach ($metodos as $termino) {
            $nombres_metodo[$termino->slug] = $termino->name;
        }

        $avisos = [
            'ok'        => [__('Cambios guardados.', 'wc-envios-personalizados'), 'success'],
            'faltan'    => [__('Falta la fecha o algún tipo de envío. No se agregó nada.', 'wc-envios-personalizados'), 'error'],
            'sin_sedes' => [__('Elegiste "Solo algunas sedes" pero no marcaste ninguna. No se agregó nada.', 'wc-envios-personalizados'), 'error'],
        ];
        $aviso = sanitize_key($_GET['wcep_aviso'] ?? '');
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Días cerrados', 'wc-envios-personalizados'); ?></h1>

            <?php if (isset($avisos[$aviso])) : ?>
                <div class="notice notice-<?php echo esc_attr($avisos[$aviso][1]); ?> is-dismissible"><p><?php echo esc_html($avisos[$aviso][0]); ?></p></div>
            <?php endif; ?>

            <p><?php esc_html_e('Si la fecha que se le promete al cliente cae en uno de estos días, pasa al siguiente día abierto. El cliente puede comprar igual; solo cambia cuándo retira o recibe.', 'wc-envios-personalizados'); ?></p>

            <h2><?php esc_html_e('Días cargados', 'wc-envios-personalizados'); ?></h2>
            <table class="widefat striped" style="max-width:1100px">
                <thead><tr>
                    <th><?php esc_html_e('Fecha', 'wc-envios-personalizados'); ?></th>
                    <th><?php esc_html_e('Tipo de envío', 'wc-envios-personalizados'); ?></th>
                    <th><?php esc_html_e('Sedes', 'wc-envios-personalizados'); ?></th>
                    <th><?php esc_html_e('Mensaje', 'wc-envios-personalizados'); ?></th>
                    <th></th>
                </tr></thead>
                <tbody>
                <?php if (!$cierres) : ?>
                    <tr><td colspan="5"><?php esc_html_e('No hay días cerrados cargados.', 'wc-envios-personalizados'); ?></td></tr>
                <?php endif; ?>
                <?php foreach ($cierres as $cierre) :
                    $pasado = $cierre['hasta'] < $hoy;
                    $desde  = WCEP_Horarios::etiqueta_fecha(new DateTimeImmutable($cierre['desde'], WCEP_Horarios::zona()), $ahora, false);
                    $hasta  = WCEP_Horarios::etiqueta_fecha(new DateTimeImmutable($cierre['hasta'], WCEP_Horarios::zona()), $ahora, false);
                    $fecha  = $cierre['desde'] === $cierre['hasta'] ? $desde : $desde . ' → ' . $hasta;
                    $partes = [];
                    if ($cierre['abre'] !== '') {
                        // translators: %s es la hora de apertura, ej. "2:00 pm".
                        $partes[] = sprintf(__('Abre a las %s', 'wc-envios-personalizados'), WCEP_Horarios::formatear_hora($cierre['abre']));
                    }
                    if ($cierre['cierra'] !== '') {
                        // translators: %s es la hora tope de los envíos, ej. "3:00 pm".
                        $partes[] = sprintf(__('Envíos hasta las %s', 'wc-envios-personalizados'), WCEP_Horarios::formatear_hora($cierre['cierra']));
                    }
                    $horario = $partes ? implode(' · ', $partes) : __('Cerrado todo el día', 'wc-envios-personalizados');
                    $nombres = array_map(function ($slug) use ($nombres_metodo) {
                        return $nombres_metodo[$slug] ?? $slug;
                    }, $cierre['metodos']);
                    $texto_sedes = $cierre['sedes'] === 'todas'
                        ? __('Todas', 'wc-envios-personalizados')
                        : implode(', ', array_map(function ($id) use ($sedes) {
                            return $sedes[$id]['nombre'] ?? ('#' . $id);
                        }, $cierre['sedes']));
                    ?>
                    <tr<?php echo $pasado ? ' style="opacity:.55"' : ''; ?>>
                        <td><strong><?php echo esc_html($fecha); ?></strong><br><span class="description"><?php echo esc_html($horario); ?></span><?php echo $pasado ? ' <em>(' . esc_html__('ya pasó', 'wc-envios-personalizados') . ')</em>' : ''; ?></td>
                        <td><?php echo esc_html(implode(', ', $nombres)); ?></td>
                        <td><?php echo esc_html($texto_sedes); ?></td>
                        <td><?php echo $cierre['mensaje'] !== '' ? esc_html($cierre['mensaje']) : '<span class="description">' . esc_html__('(mensaje general)', 'wc-envios-personalizados') . '</span>'; ?></td>
                        <td>
                            <form method="post" style="margin:0">
                                <?php wp_nonce_field(self::NONCE); ?>
                                <input type="hidden" name="wcep_dias_cerrados_accion" value="eliminar">
                                <input type="hidden" name="id" value="<?php echo esc_attr($cierre['id']); ?>">
                                <button type="submit" class="button-link" style="color:#b32d2e"><?php esc_html_e('Eliminar', 'wc-envios-personalizados'); ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <h2 style="margin-top:2em"><?php esc_html_e('Agregar día cerrado', 'wc-envios-personalizados'); ?></h2>
            <form method="post">
                <?php wp_nonce_field(self::NONCE); ?>
                <input type="hidden" name="wcep_dias_cerrados_accion" value="agregar">
                <table class="form-table">
                    <tr>
                        <th><?php esc_html_e('Fecha', 'wc-envios-personalizados'); ?></th>
                        <td>
                            <input type="date" name="desde" required> →
                            <input type="date" name="hasta">
                            <p class="description"><?php esc_html_e('Para un solo día deja vacía la segunda fecha.', 'wc-envios-personalizados'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('Abre a las (opcional)', 'wc-envios-personalizados'); ?></th>
                        <td>
                            <input type="time" name="abre">
                            <p class="description"><?php esc_html_e('Vacío = cerrado todo el día. Con hora (ej. 14:00): ese día solo se corren los horarios de delivery que empiezan antes, y el retiro se promete desde esa hora.', 'wc-envios-personalizados'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('Envíos hasta las (opcional)', 'wc-envios-personalizados'); ?></th>
                        <td>
                            <input type="time" name="cierra">
                            <p class="description"><?php esc_html_e('Para días que cierran temprano. Con hora (ej. 15:00): ese día los horarios de delivery que empiezan a esa hora o después pasan al siguiente día abierto. El retiro no cambia. Si se llena esta o la de arriba, el día no cuenta como cerrado todo el día.', 'wc-envios-personalizados'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('Tipo de envío', 'wc-envios-personalizados'); ?></th>
                        <td>
                            <?php foreach ($metodos as $termino) : ?>
                                <label style="margin-right:1.5em"><input type="checkbox" name="metodos[]" value="<?php echo esc_attr($termino->slug); ?>" <?php checked($termino->slug, 'pickup'); ?>> <?php echo esc_html($termino->name); ?></label>
                            <?php endforeach; ?>
                            <p class="description"><?php esc_html_e('Pick-up corre la fecha de retiro; Delivery corre los horarios de entrega. Los métodos sin fecha (Zoom) no cambian.', 'wc-envios-personalizados'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('Sedes', 'wc-envios-personalizados'); ?></th>
                        <td>
                            <label style="margin-right:1.5em"><input type="radio" name="sedes_modo" value="todas" checked> <?php esc_html_e('Todas las sedes', 'wc-envios-personalizados'); ?></label>
                            <label><input type="radio" name="sedes_modo" value="algunas"> <?php esc_html_e('Solo algunas sedes', 'wc-envios-personalizados'); ?></label>
                            <div style="margin-top:.75em;columns:2;max-width:640px">
                                <?php foreach ($sedes as $id => $sede) : ?>
                                    <label style="display:block"><input type="checkbox" name="sedes[]" value="<?php echo esc_attr($id); ?>"> <?php echo esc_html($sede['nombre']); ?> <span class="description">(<?php echo esc_html($sede['grupo']); ?>)</span></label>
                                <?php endforeach; ?>
                            </div>
                            <p class="description"><?php esc_html_e('Solo cuenta si elegiste "Solo algunas sedes". Delivery no tiene sede: si está marcado, se corre siempre.', 'wc-envios-personalizados'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('Mensaje (opcional)', 'wc-envios-personalizados'); ?></th>
                        <td>
                            <input type="text" name="mensaje" class="large-text" placeholder="<?php echo esc_attr(self::mensaje_general()); ?>">
                            <p class="description"><?php esc_html_e('Se muestra en el checkout cuando este cierre corrió la fecha. Vacío = mensaje general. {fecha} = nueva fecha, {desde} y {hasta} = fechas del cierre, {abre} = hora de apertura, {cierra} = hora tope de envíos.', 'wc-envios-personalizados'); ?></p>
                        </td>
                    </tr>
                </table>
                <?php submit_button(__('Agregar', 'wc-envios-personalizados'), 'primary', 'submit', false); ?>
            </form>

            <h2 style="margin-top:2em"><?php esc_html_e('Mensaje general', 'wc-envios-personalizados'); ?></h2>
            <form method="post">
                <?php wp_nonce_field(self::NONCE); ?>
                <input type="hidden" name="wcep_dias_cerrados_accion" value="mensaje">
                <input type="text" name="mensaje_general" class="large-text" style="max-width:900px" value="<?php echo esc_attr(self::mensaje_general()); ?>">
                <p class="description"><?php esc_html_e('Para los cierres sin mensaje propio. {fecha} = nueva fecha.', 'wc-envios-personalizados'); ?></p>
                <?php submit_button(__('Guardar mensaje', 'wc-envios-personalizados'), 'secondary', 'submit', false); ?>
            </form>

            <?php self::render_simulador($sedes); ?>
        </div>
        <?php
    }

    // Probar sin esperar al día: "si alguien comprara el 24 a las 10 am, ¿qué vería?".
    private static function render_simulador(array $sedes) {
        $valor = sanitize_text_field(wp_unslash($_GET['simular'] ?? ''));
        $ahora = null;

        if ($valor !== '') {
            try {
                $ahora = new DateTimeImmutable($valor, WCEP_Horarios::zona());
            } catch (Exception $e) {
                $ahora = null;
            }
        }
        ?>
        <h2 style="margin-top:2em"><?php esc_html_e('Probar', 'wc-envios-personalizados'); ?></h2>
        <form method="get">
            <input type="hidden" name="post_type" value="<?php echo esc_attr(WCEP_Sede_CPT::POST_TYPE); ?>">
            <input type="hidden" name="page" value="<?php echo esc_attr(self::SLUG_PAGINA); ?>">
            <label><?php esc_html_e('Si alguien comprara el', 'wc-envios-personalizados'); ?>
                <input type="datetime-local" name="simular" value="<?php echo esc_attr($ahora ? $ahora->format('Y-m-d\TH:i') : ''); ?>">
            </label>
            <?php submit_button(__('Ver qué vería', 'wc-envios-personalizados'), 'secondary', '', false); ?>
            <p class="description"><?php esc_html_e('Hora de Venezuela. No cambia nada; solo muestra el cálculo.', 'wc-envios-personalizados'); ?></p>
        </form>
        <?php
        if (!$ahora) {
            return;
        }

        echo '<table class="widefat striped" style="max-width:1100px;margin-top:1em"><thead><tr><th>'
            . esc_html__('Dónde', 'wc-envios-personalizados') . '</th><th>'
            . esc_html__('Vería', 'wc-envios-personalizados') . '</th><th>'
            . esc_html__('Aviso', 'wc-envios-personalizados') . '</th></tr></thead><tbody>';

        foreach ($sedes as $id => $sede) {
            $metodo = self::metodo_de_sede($id);
            $dato   = WCEP_Grupo_Horario::disponibilidad_de_sede($id, $metodo, $ahora);

            echo '<tr><td>' . esc_html($sede['nombre'] . ' (' . $sede['grupo'] . ')') . '</td><td>'
                . esc_html($dato ? $dato['texto'] : '—') . '</td><td>'
                . esc_html($dato ? $dato['aviso'] : '') . '</td></tr>';
        }

        foreach (WCEP_Checkout::metodos_ordenados() as $termino) {
            $franjas = WCEP_Checkout::franjas_disponibles($termino->slug, $ahora);
            if (!$franjas && empty(WCEP_Taxonomy::leer_franjas($termino->term_id))) {
                continue;
            }

            $avisos = array_unique(array_filter(wp_list_pluck($franjas, 'aviso')));

            echo '<tr><td>' . esc_html($termino->name) . '</td><td>'
                . ($franjas ? implode('<br>', array_map('esc_html', wp_list_pluck($franjas, 'etiqueta'))) : esc_html__('(sin horarios)', 'wc-envios-personalizados'))
                . '</td><td>' . esc_html(implode(' ', $avisos)) . '</td></tr>';
        }

        echo '</tbody></table>';
    }
}
