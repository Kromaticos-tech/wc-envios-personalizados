/* Mapa de entrega: buscador de direcciones + pin para confirmar el punto exacto (Delivery).
 *
 * Vive dentro del bloque "Datos de entrega" que arma checkout.js, justo debajo del campo
 * "Dirección". No toca ese archivo: solo se cuelga de los campos shipping_* ya trasladados.
 *
 * El proveedor (hoy OpenStreetMap + Photon) queda aislado en `geocoder`: para pasar a Google
 * solo hay que dar otra implementación de buscar() e inverso() y otra capa de mapa.
 */
jQuery(function ($) {
    if (!window.WCEP_MAPA || !window.L) {
        return;
    }

    const cfg = window.WCEP_MAPA;
    const t = cfg.textos || {};
    const zona = cfg.zona;
    const $form = $('form.checkout');
    const $direccion = $('#shipping_address_1');
    const $filaDireccion = $('#shipping_address_1_field');
    const $referencia = $('#shipping_address_2');

    if (!$form.length || !$direccion.length || !$filaDireccion.length) {
        return;
    }

    const CLAVE_MEMORIA = 'wcepMapaEntrega';
    const ZOOM_CIUDAD = 12;
    const ZOOM_BARRIO = 15;
    const ZOOM_CALLE = 17;

    /* ---------- Proveedor ---------- */

    function etiquetaDe(propiedades) {
        const calle = [propiedades.street, propiedades.housenumber].filter(Boolean).join(' ');
        const partes = [propiedades.name, calle, propiedades.district || propiedades.locality, propiedades.city || propiedades.county];
        const vistas = [];

        partes.forEach(function (parte) {
            if (parte && vistas.indexOf(parte) === -1) {
                vistas.push(parte);
            }
        });

        return vistas.join(', ');
    }

    function aResultados(geojson) {
        return ((geojson && geojson.features) || []).map(function (f) {
            return {
                etiqueta: etiquetaDe(f.properties || {}),
                lat: f.geometry.coordinates[1],
                lng: f.geometry.coordinates[0],
            };
        }).filter(function (r) { return r.etiqueta; });
    }

    const geocoder = {
        // Sugerencias solo dentro de la zona de reparto.
        buscar: function (texto) {
            const url = 'https://photon.komoot.io/api/?limit=6' +
                '&q=' + encodeURIComponent(texto) +
                '&lat=' + cfg.centro[0] + '&lon=' + cfg.centro[1] +
                '&bbox=' + [zona.oeste, zona.sur, zona.este, zona.norte].join(',');

            return fetch(url).then(function (r) { return r.ok ? r.json() : null; }).then(aResultados);
        },
        inverso: function (lat, lng) {
            const url = 'https://photon.komoot.io/reverse?lat=' + lat + '&lon=' + lng;

            return fetch(url).then(function (r) { return r.ok ? r.json() : null; }).then(function (geojson) {
                const resultados = aResultados(geojson);
                return resultados.length ? resultados[0].etiqueta : '';
            });
        },
    };

    /* ---------- Interfaz ---------- */

    const $sugerencias = $('<ul class="wcep-mapa-sugerencias" role="listbox" hidden></ul>');
    const $bloque = $(
        '<div class="wcep-mapa">' +
            '<button type="button" class="wcep-mapa-gps">' +
                '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="3"/><circle cx="12" cy="12" r="8"/><path d="M12 1v3M12 20v3M1 12h3M20 12h3"/></svg>' +
                '<span></span>' +
            '</button>' +
            '<p class="wcep-mapa-ayuda"></p>' +
            '<div class="wcep-mapa-lienzo" aria-label="Mapa"></div>' +
            '<p class="wcep-mapa-aviso" role="status" hidden></p>' +
            '<div class="wcep-mapa-acciones">' +
                '<button type="button" class="wcep-mapa-confirmar"></button>' +
                '<span class="wcep-mapa-ok" hidden><span class="wcep-mapa-ok-texto"></span> <button type="button" class="wcep-mapa-cambiar"></button></span>' +
            '</div>' +
            '<p class="wcep-mapa-error" role="alert" hidden></p>' +
        '</div>'
    );

    $bloque.find('.wcep-mapa-gps span').text(t.miUbicacion);
    $bloque.find('.wcep-mapa-ayuda').text(t.ayuda);
    $bloque.find('.wcep-mapa-confirmar').text(t.confirmar);
    $bloque.find('.wcep-mapa-ok-texto').text('✓ ' + t.confirmada);
    $bloque.find('.wcep-mapa-cambiar').text(t.cambiar);

    $filaDireccion.addClass('wcep-mapa-fila-direccion').append($sugerencias).after($bloque);
    $direccion.attr({ autocomplete: 'off', placeholder: t.buscar, 'aria-autocomplete': 'list' });
    $referencia.attr('placeholder', t.referencia);

    const $aviso = $bloque.find('.wcep-mapa-aviso');
    const $error = $bloque.find('.wcep-mapa-error');
    const $gps = $bloque.find('.wcep-mapa-gps');
    const $confirmar = $bloque.find('.wcep-mapa-confirmar');
    const $ok = $bloque.find('.wcep-mapa-ok');
    const lienzo = $bloque.find('.wcep-mapa-lienzo')[0];

    function campoOculto(nombre) {
        return $('<input>', { type: 'hidden', name: nombre, id: nombre }).appendTo($form);
    }

    const $lat = campoOculto('wcep_entrega_lat');
    const $lng = campoOculto('wcep_entrega_lng');
    const $confirmada = campoOculto('wcep_entrega_confirmada');

    /* ---------- Estado ---------- */

    let mapa = null;
    let pin = null;
    let posicion = null; // [lat, lng] o null mientras el cliente no haya ubicado nada
    let confirmada = false;

    function dentroDeZona(lat, lng) {
        return lat >= zona.sur && lat <= zona.norte && lng >= zona.oeste && lng <= zona.este;
    }

    function recordar() {
        try {
            window.sessionStorage.setItem(CLAVE_MEMORIA, JSON.stringify({ posicion: posicion }));
        } catch (e) { /* modo privado: no pasa nada */ }
    }

    function recordada() {
        try {
            const guardado = JSON.parse(window.sessionStorage.getItem(CLAVE_MEMORIA) || 'null');
            const p = guardado && guardado.posicion;
            return (p && isFinite(p[0]) && isFinite(p[1])) ? [Number(p[0]), Number(p[1])] : null;
        } catch (e) {
            return null;
        }
    }

    function pintarEstado() {
        $lat.val(posicion ? posicion[0].toFixed(6) : '');
        $lng.val(posicion ? posicion[1].toFixed(6) : '');
        $confirmada.val(confirmada && posicion ? '1' : '');

        $confirmar.prop('hidden', confirmada).prop('disabled', !posicion);
        $ok.prop('hidden', !confirmada);
        $bloque.toggleClass('wcep-mapa--confirmada', confirmada);
        $bloque.find('.wcep-mapa-ayuda').text(posicion ? t.ayuda : (t.ayudaSinPin || t.ayuda));

        const fuera = !!posicion && !dentroDeZona(posicion[0], posicion[1]);
        $aviso.text(fuera ? t.fueraZona : '').prop('hidden', !fuera);

        if (confirmada) {
            $error.prop('hidden', true);
        }
    }

    // Cualquier cambio de punto anula la confirmación: lo confirmado es siempre lo que se ve.
    function ubicar(lat, lng, opciones) {
        opciones = opciones || {};
        posicion = [lat, lng];
        confirmada = false;

        if (mapa) {
            pin.setLatLng(posicion);
            if (!mapa.hasLayer(pin)) {
                pin.addTo(mapa);
            }
            if (opciones.centrar !== false) {
                mapa.setView(posicion, Math.max(mapa.getZoom(), opciones.zoom || ZOOM_CALLE));
            }
        }

        recordar();
        pintarEstado();
    }

    // Al mover el pin a mano, la dirección escrita por el cliente manda: solo se rellena sola si
    // el campo está vacío. Con «Usar mi ubicación actual» (reemplazar = true) el cliente pidió
    // otro punto, así que la dirección vieja se cambia por la de ese punto.
    function completarDireccion(lat, lng, reemplazar) {
        const alPedir = $direccion.val();

        if (!reemplazar && $.trim(alPedir) !== '') {
            return;
        }

        geocoder.inverso(lat, lng).then(function (etiqueta) {
            // Si el cliente escribió mientras llegaba la respuesta, no se le pisa.
            if (etiqueta && $direccion.val() === alPedir) {
                $direccion.val(etiqueta).trigger('change');
            }
        }).catch(function () { /* sin red: el cliente la escribe */ });
    }

    /* ---------- Mapa ---------- */

    function crearMapa() {
        mapa = L.map(lienzo, { scrollWheelZoom: false }).setView(posicion || cfg.centro, posicion ? ZOOM_CALLE : ZOOM_CIUDAD);

        L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>',
        }).addTo(mapa);

        pin = L.marker(posicion || cfg.centro, { draggable: true, autoPan: true });

        if (posicion) {
            pin.addTo(mapa);
        }

        pin.on('dragend', function () {
            const p = pin.getLatLng();
            ubicar(p.lat, p.lng, { centrar: false });
            completarDireccion(p.lat, p.lng);
        });

        mapa.on('click', function (evento) {
            ubicar(evento.latlng.lat, evento.latlng.lng, { centrar: false });
            completarDireccion(evento.latlng.lat, evento.latlng.lng);
        });
    }

    // El bloque arranca oculto si la tarjeta activa no es Delivery, y Leaflet no puede medir un
    // contenedor invisible. Se crea (o se remide) recién cuando el lienzo entra en pantalla.
    function alMostrarse() {
        if (!lienzo.offsetWidth) {
            return;
        }
        if (!mapa) {
            crearMapa();
            ubicarDireccionGuardada();
        } else {
            mapa.invalidateSize();
        }
    }

    // Si la página se recargó (un error al pagar, por ejemplo), el pin vuelve a donde estaba,
    // pero sin confirmar: se confirma siempre lo que se está viendo.
    posicion = recordada();

    if ('ResizeObserver' in window) {
        new ResizeObserver(alMostrarse).observe(lienzo);
    } else {
        $(document.body).on('updated_checkout click', function () { window.setTimeout(alMostrarse, 60); });
    }
    alMostrarse();

    // Muchos clientes ya traen la dirección cargada de una compra anterior: se intenta ubicarla
    // para que el pin arranque cerca. Queda sin confirmar: el cliente la revisa y confirma.
    function ubicarDireccionGuardada() {
        const texto = $.trim($direccion.val());

        if (posicion || texto.length < 5) {
            return;
        }

        // Una dirección escrita a mano ("Los Palos Grandes, novena transversal, entre…") rara vez
        // se encuentra entera. Si falla, se prueba solo con el primer tramo, que suele ser la
        // urbanización: el pin queda en la zona y el cliente lo afina.
        const intentos = [texto];
        const primerTramo = $.trim(texto.split(',')[0]);
        if (primerTramo.length >= 5 && primerTramo !== texto) {
            intentos.push(primerTramo);
        }

        (function probar(indice) {
            if (indice >= intentos.length || posicion) {
                return;
            }

            geocoder.buscar(intentos[indice]).then(function (resultados) {
                if (posicion) {
                    return;
                }
                if (resultados.length) {
                    ubicar(resultados[0].lat, resultados[0].lng, { zoom: indice === 0 ? ZOOM_CALLE : ZOOM_BARRIO });
                } else {
                    probar(indice + 1);
                }
            }).catch(function () { /* sin red: arranca en el centro */ });
        })(0);
    }

    /* ---------- Buscador ---------- */

    let temporizador = null;
    let consulta = 0;
    let resultadosVisibles = [];
    let resaltado = -1;

    function cerrarSugerencias() {
        $sugerencias.prop('hidden', true).empty();
        resultadosVisibles = [];
        resaltado = -1;
    }

    function pintarSugerencias(resultados, sinResultados) {
        $sugerencias.empty();
        resultadosVisibles = resultados;
        resaltado = -1;

        resultados.forEach(function (resultado, indice) {
            $('<li role="option" class="wcep-mapa-sugerencia"></li>').text(resultado.etiqueta).attr('data-indice', indice).appendTo($sugerencias);
        });

        if (!resultados.length && sinResultados) {
            $('<li class="wcep-mapa-sugerencia wcep-mapa-sugerencia--vacia"></li>').text(t.sinResultados).appendTo($sugerencias);
        }

        $sugerencias.prop('hidden', !$sugerencias.children().length);
    }

    function elegir(indice) {
        const resultado = resultadosVisibles[indice];
        if (!resultado) {
            return;
        }

        $direccion.val(resultado.etiqueta).trigger('change');
        cerrarSugerencias();
        ubicar(resultado.lat, resultado.lng);
    }

    $direccion.on('input', function () {
        const texto = $.trim($direccion.val());
        window.clearTimeout(temporizador);

        if (texto.length < 3) {
            cerrarSugerencias();
            return;
        }

        temporizador = window.setTimeout(function () {
            const esta = ++consulta;

            geocoder.buscar(texto).then(function (resultados) {
                // Si llegó una respuesta vieja después de una nueva, se descarta.
                if (esta === consulta && document.activeElement === $direccion[0]) {
                    pintarSugerencias(resultados, true);
                }
            }).catch(cerrarSugerencias);
        }, 350);
    });

    $direccion.on('keydown', function (evento) {
        if ($sugerencias.prop('hidden') || !resultadosVisibles.length) {
            return;
        }

        if (evento.key === 'ArrowDown' || evento.key === 'ArrowUp') {
            evento.preventDefault();
            const paso = evento.key === 'ArrowDown' ? 1 : -1;
            resaltado = (resaltado + paso + resultadosVisibles.length) % resultadosVisibles.length;
            $sugerencias.children().removeClass('wcep-mapa-sugerencia--activa').eq(resaltado).addClass('wcep-mapa-sugerencia--activa');
        } else if (evento.key === 'Enter' && resaltado >= 0) {
            evento.preventDefault();
            elegir(resaltado);
        } else if (evento.key === 'Escape') {
            cerrarSugerencias();
        }
    });

    // mousedown y no click: el click llega después del blur, cuando la lista ya se cerró.
    $sugerencias.on('mousedown touchstart', '.wcep-mapa-sugerencia', function (evento) {
        evento.preventDefault();
        elegir(Number($(this).attr('data-indice')));
    });

    $direccion.on('blur', function () {
        window.setTimeout(cerrarSugerencias, 150);
    });

    /* ---------- Botones ---------- */

    $gps.on('click', function () {
        if (!navigator.geolocation) {
            $error.text(t.sinPermiso).prop('hidden', false);
            return;
        }

        const $texto = $gps.find('span');
        $gps.prop('disabled', true);
        $texto.text(t.buscando);

        navigator.geolocation.getCurrentPosition(function (respuesta) {
            $gps.prop('disabled', false);
            $texto.text(t.miUbicacion);
            $error.prop('hidden', true);
            ubicar(respuesta.coords.latitude, respuesta.coords.longitude);
            completarDireccion(respuesta.coords.latitude, respuesta.coords.longitude, true);
        }, function () {
            $gps.prop('disabled', false);
            $texto.text(t.miUbicacion);
            $error.text(t.sinPermiso).prop('hidden', false);
        }, { enableHighAccuracy: true, timeout: 10000, maximumAge: 0 });
    });

    $confirmar.on('click', function () {
        if (!posicion) {
            return;
        }
        confirmada = true;
        pintarEstado();
    });

    $bloque.on('click', '.wcep-mapa-cambiar', function () {
        confirmada = false;
        pintarEstado();
    });

    /* ---------- Antes de pagar ---------- */

    // El servidor valida lo mismo; esto solo evita el viaje y lleva al cliente al lugar del error.
    $referencia.on('input', function () {
        if (confirmada) {
            $error.prop('hidden', true);
        }
    });

    $form.on('checkout_place_order', function () {
        if (!$bloque.is(':visible')) {
            return true;
        }

        if (!confirmada || !posicion) {
            $error.text(t.faltaConfirmar).prop('hidden', false);
            $('html, body').animate({ scrollTop: Math.max(0, $filaDireccion.offset().top - 120) }, 300);
            return false;
        }

        if ($referencia.length && $.trim($referencia.val()) === '') {
            $error.text(t.faltaReferencia).prop('hidden', false);
            $referencia.trigger('focus');
            $('html, body').animate({ scrollTop: Math.max(0, $referencia.offset().top - 160) }, 300);
            return false;
        }

        return true;
    });

    pintarEstado();
    alMostrarse();
});
