// =========================================================================
// SESIÓN (assets/js/sesion.js)
//
//  1) PULSO: cada SESSION_HEARTBEAT_SEGUNDOS avisa al servidor de que la
//     pestaña sigue viva. Sin pulso, el servidor cierra la sesión tras
//     SESSION_TIMEOUT_MINUTUTES (respaldo cuando el navegador muere sin
//     avisar: crash, cierre forzado, suspensión del equipo).
//
//  2) CIERRE DE VENTANA/PESTAÑA: `pagehide` se dispara TANTO al cerrar la
//     pestaña COMO al navegar o recargar, así que el aviso es de DOS FASES:
//       - Se envía `cerrar_sesion`, que solo deja una propuesta con
//         vencimiento (NO destruye nada).
//       - La página siguiente envía `ping` con el mismo sello para revocarla.
//       - Si nadie la revoca en SESSION_GRACE_SEGUNDOS, la próxima petición
//         destruye la sesión en SessionTrait::validarSesionViva().
//
//  3) SEDE MULTI-PESTAÑA: las pestañas vivas se registran en localStorage.
//     Solo se propone el cierre cuando NO queda ninguna otra registrada, de
//     modo que cerrar una pestaña no deja sin sesión a las demás.
//
//  4) SEDE 401: si el servidor responde 401, la sesión ya no es válida y se
//     redirige al login con el motivo, en vez de dejar tablas rotas.
// =========================================================================

(function () {
    'use strict';

    var cfg = window.SIAP_SESION;
    if (!cfg || !cfg.ping || !cfg.cerrar) {
        return; // Sin sesión configurada (pantalla de login, página de error)
    }

    var CLAVE_PESTANAS = 'siap_pestanas';
    var CLAVE_PROPUESTA = 'siap_propuesta_cierre';
    var VIDA_PESTANA_SEG = 300;   // entradas sin señales más antiguas que esto se podan
    var REGISTRO_MIN_SEG = 10;    // separación mínima entre escrituras del registro

    var ultimaEscritura = 0;
    var redirigiendo = false;

    // ── Id estable de esta pestaña (sobrevive a recargas y navegaciones) ──
    var tabId = null;
    try {
        tabId = window.sessionStorage.getItem('siap_tab_id');
    } catch (e) { /* sin storage */ }

    if (!tabId) {
        tabId = 'p' + Date.now().toString(36) + Math.random().toString(36).slice(2, 10);
        try {
            window.sessionStorage.setItem('siap_tab_id', tabId);
        } catch (e) { /* sin storage */ }
    }

    function ahoraSeg() {
        return Math.floor(Date.now() / 1000);
    }

    function leerPestanas() {
        try {
            var crudo = window.localStorage.getItem(CLAVE_PESTANAS);
            var objeto = crudo ? JSON.parse(crudo) : null;
            return (objeto && typeof objeto === 'object') ? objeto : {};
        } catch (e) {
            return {};
        }
    }

    function escribirPestanas(objeto) {
        try {
            window.localStorage.setItem(CLAVE_PESTANAS, JSON.stringify(objeto));
        } catch (e) { /* sin storage */ }
    }

    // Descarta las entradas que dejaron de dar señales: si el navegador se
    // crashea no queda un registro inflado que impida proponer el cierre.
    function podar(objeto) {
        var t = ahoraSeg();
        for (var clave in objeto) {
            if (!Object.prototype.hasOwnProperty.call(objeto, clave)) continue;
            if (typeof objeto[clave] !== 'number' || (t - objeto[clave]) > VIDA_PESTANA_SEG) {
                delete objeto[clave];
            }
        }
        return objeto;
    }

    function registrarPestana() {
        var t = ahoraSeg();
        if ((t - ultimaEscritura) < REGISTRO_MIN_SEG) return;
        ultimaEscritura = t;

        var objeto = podar(leerPestanas());
        objeto[tabId] = t;
        escribirPestanas(objeto);
    }

    function retirarPestana() {
        var objeto = leerPestanas();
        delete objeto[tabId];
        escribirPestanas(objeto);
    }

    // ¿Queda alguna OTRA pestaña registrada? Aquí NO se poda: si otra pestaña
    // quedó dormida (portátil suspendido) seguirá ahí y no conviene proponer
    // un cierre que la dejaría sin sesión. Ese caso lo resuelve el timeout de
    // inactividad del servidor, que es el resultado correcto.
    function quedanOtrasPestanas() {
        var objeto = leerPestanas();
        for (var clave in objeto) {
            if (!Object.prototype.hasOwnProperty.call(objeto, clave)) continue;
            if (clave !== tabId) return true;
        }
        return false;
    }

    // ── Fase 1: proponer el cierre de la última pestaña ───────────────────
    function proponerCierre() {
        var clientTs = Date.now();
        try {
            window.sessionStorage.setItem(CLAVE_PROPUESTA, String(clientTs));
        } catch (e) { /* sin storage */ }

        var cuerpo = 'clientTs=' + clientTs;

        if (window.fetch) {
            // keepalive: la petición sobrevive al cierre del documento
            window.fetch(cfg.cerrar, {
                method: 'POST',
                keepalive: true,
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: cuerpo
            }).catch(function () { /* el timeout del servidor se encarga */ });
            return;
        }

        if (window.navigator && window.navigator.sendBeacon && window.Blob) {
            // sendBeacon no admite cabeceras: el Blob fija el Content-Type
            // para que PHP sí llene $_POST['clientTs'].
            try {
                window.navigator.sendBeacon(
                    cfg.cerrar,
                    new window.Blob([cuerpo], { type: 'application/x-www-form-urlencoded' })
                );
            } catch (e) { /* sin beacon */ }
        }
    }

    // ── Pulso + fase 2 (revocación de una propuesta pendiente) ────────────
    function pulso() {
        registrarPestana();

        var datos = {};
        var clientTs = null;
        try {
            clientTs = window.sessionStorage.getItem(CLAVE_PROPUESTA);
        } catch (e) { /* sin storage */ }

        // Mientras siga pendiente, se reenvía el sello: así se revoca aunque
        // el aviso de cierre haya llegado después que la confirmación.
        if (clientTs) {
            datos.clientTs = clientTs;
        }

        window.jQuery.ajax({
            url: cfg.ping,
            type: 'POST',
            dataType: 'json',
            data: datos
        }).done(function (respuesta) {
            if (respuesta && respuesta.success && !respuesta.propuestaActiva && clientTs) {
                try {
                    window.sessionStorage.removeItem(CLAVE_PROPUESTA);
                } catch (e) { /* sin storage */ }
            }
        });
        // Los errores (401 incluido) los atiende el manejador global de abajo.
    }

    // ── Sesión ya no válida: avisar y volver al login ─────────────────────
    function manejarNoAutorizado(xhr) {
        if (redirigiendo || !xhr || xhr.status !== 401) return;

        var datos = xhr.responseJSON || {};
        var motivo = datos.error || 'sesion_cerrada';
        var mensaje = datos.message || 'Su sesión ha expirado. Inicie sesión nuevamente.';

        redirigiendo = true;
        window.alert(mensaje);
        window.location.href = '?url=inicio&motivo=' + encodeURIComponent(motivo);
    }

    // ── Eventos ───────────────────────────────────────────────────────────

    // Cierre de la pestaña o del navegador. `persisted` = la página quedó
    // guardada en bfcache, no se cerró: en ese caso no se avisa.
    window.addEventListener('pagehide', function (evento) {
        if (evento && evento.persisted) return;

        var eraLaUltima = !quedanOtrasPestanas();
        retirarPestana();
        if (eraLaUltima) {
            proponerCierre();
        }
    });

    // Al volver a verse la pestaña (tras suspensión o cambio de aplicación)
    // se refresca el registro y el pulso de inmediato.
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') {
            ultimaEscritura = 0;
            pulso();
        }
    });

    window.addEventListener('focus', function () {
        registrarPestana();
    });

    // Todo AJAX que falle con 401 significa sesión inválida.
    if (window.jQuery) {
        window.jQuery(document).ajaxError(function (evento, xhr) {
            manejarNoAutorizado(xhr);
        });
    }

    // Primer pulso: refresca la actividad y confirma una propuesta pendiente.
    pulso();

    var intervalo = (typeof cfg.pulsoSeg === 'number' && cfg.pulsoSeg >= 15)
        ? cfg.pulsoSeg * 1000
        : 60000;
    window.setInterval(pulso, intervalo);
})();
