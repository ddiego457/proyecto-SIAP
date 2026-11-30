<?php
namespace EquipoSiap\Siap\helpers;

/**
 * Sesión única por usuario (archivo JSON, sin tabla en la BD).
 *
 * Se almacena en storage/sesiones_activas.json, indexado por id_responsable.
 * Reglas:
 *  - Solo puede existir UNA sesión vigente por usuario: si alguien inicia
 *    sesión con las mismas credenciales desde otro dispositivo, el segundo
 *    login queda bloqueado mientras la primera siga activa.
 *  - Cada registro guarda un token aleatorio generado al iniciar sesión; la
 *    sesión PHP solo es válida si su token coincide con el del archivo.
 *  - Un registro se considera vigente mientras su ultima_actividad no
 *    supere SESSION_TIMEOUT_MINUTUTES. Así, si el navegador anterior murió
 *    sin avisar (crash, cierre forzado), el usuario no queda bloqueado
 *    para siempre y puede volver a entrar pasados esos minutos.
 *
 * El archivo no se versiona (ver .gitignore) y si no se puede leer o
 * escribir, el control se omite en silencio (fail-open): nunca debe
 * impedir el login ni expulsar a todos por un fallo de disco.
 */
class SesionUnicaHelper {

    /**
     * Genera un token aleatorio para identificar la sesión única.
     * Se usa hash para no guardar nada sensible en claro en el archivo.
     */
    public static function generarToken(): string {
        return bin2hex(random_bytes(16));
    }

    /**
     * ¿Existe una sesión vigente para ese usuario (distinta a la indicada)?
     * $tokenPropio se omite para el bloqueo de login (queremos CUALQUIERA).
     */
    public static function haySesionActiva(int $idResponsable, string $tokenPropio = ''): bool {
        if ($idResponsable <= 0) {
            return false;
        }

        $datos = self::leer();
        if (!isset($datos[$idResponsable]) || !is_array($datos[$idResponsable])) {
            return false;
        }

        $registro = $datos[$idResponsable];
        $token = isset($registro['token']) ? (string)$registro['token'] : '';

        // El registro de la propia sesión no cuenta como "otro dispositivo"
        if ($tokenPropio !== '' && $token === $tokenPropio) {
            return false;
        }

        return self::registroVigente($registro);
    }

    /**
     * ¿El token de la sesión PHP sigue siendo el vigente en el archivo?
     * false = otro dispositivo inició sesión (o el registro ya no existe).
     */
    public static function tokenVigente(int $idResponsable, string $token): bool {
        if ($idResponsable <= 0 || $token === '') {
            return false;
        }

        $datos = self::leer();
        if (!isset($datos[$idResponsable]) || !is_array($datos[$idResponsable])) {
            return false;
        }

        $registro = $datos[$idResponsable];
        $tokenArchivo = isset($registro['token']) ? (string)$registro['token'] : '';

        // hash_equals: comparación segura contra ataques de temporización
        if (!hash_equals($tokenArchivo, $token)) {
            return false;
        }

        return self::registroVigente($registro);
    }

    /**
     * Estado de la sesión única de un usuario frente a un token concreto:
     *  - 'ok'      : el token sigue siendo el vigente y dentro del plazo.
     *  - 'ajeno'   : hay un registro vigente con OTRO token (otro dispositivo).
     *  - 'vencido' : el registro del propio token ya superó el tiempo de inactividad.
     *  - 'ausente' : no hay registro para ese usuario.
     */
    public static function estado(int $idResponsable, string $token): string {
        if ($idResponsable <= 0 || $token === '') {
            return 'ausente';
        }

        $datos = self::leerBruto();
        if (!isset($datos[$idResponsable]) || !is_array($datos[$idResponsable])) {
            return 'ausente';
        }

        $registro = $datos[$idResponsable];
        $tokenArchivo = isset($registro['token']) ? (string)$registro['token'] : '';

        // hash_equals: comparación segura contra ataques de temporización
        if (!hash_equals($tokenArchivo, $token)) {
            return 'ajeno';
        }

        return self::registroVigente($registro) ? 'ok' : 'vencido';
    }

    /** Registra la sesión única al iniciar sesión. */
    public static function registrar(int $idResponsable, string $token): void {
        if ($idResponsable <= 0 || $token === '') {
            return;
        }

        $datos = self::leer();
        $datos[$idResponsable] = [
            'token'             => $token,
            'ultima_actividad'  => time(),
        ];
        self::escribir($datos);
    }

    /** Renueva la actividad del registro (se llama desde el ping de sesión). */
    public static function renovar(int $idResponsable, string $token): void {
        if ($idResponsable <= 0 || $token === '') {
            return;
        }

        $datos = self::leer();
        if (!isset($datos[$idResponsable]) || !is_array($datos[$idResponsable])) {
            return;
        }
        if (!hash_equals((string)($datos[$idResponsable]['token'] ?? ''), $token)) {
            return;
        }

        $datos[$idResponsable]['ultima_actividad'] = time();
        self::escribir($datos);
    }

    /**
     * Libera el registro al hacer logout, SOLO si el token coincide.
     * Así no se borra la sesión de otro dispositivo que ya reemplazó a la nuestra.
     */
    public static function liberar(int $idResponsable, string $token): void {
        if ($idResponsable <= 0 || $token === '') {
            return;
        }

        $datos = self::leer();
        if (!isset($datos[$idResponsable]) || !is_array($datos[$idResponsable])) {
            return;
        }
        if (!hash_equals((string)($datos[$idResponsable]['token'] ?? ''), $token)) {
            return;
        }

        unset($datos[$idResponsable]);
        self::escribir($datos);
    }

    // ─── Internos ──────────────────────────────────────────────

    /** Segundos de inactividad antes de que un registro deje de estar vigente. */
    private static function limiteInactividadSegundos(): int {
        $minutos = (int) EnvHelper::get('SESSION_TIMEOUT_MINUTUTES', '15');
        if ($minutos < 1) {
            $minutos = 15;
        }
        return $minutos * 60;
    }

    /** ¿El registro todavía está dentro del tiempo de inactividad permitido? */
    private static function registroVigente(array $registro): bool {
        $ultima = isset($registro['ultima_actividad']) ? (int)$registro['ultima_actividad'] : 0;
        if ($ultima <= 0) {
            return false;
        }
        return (time() - $ultima) <= self::limiteInactividadSegundos();
    }

    private static function rutaArchivo(): string {
        return dirname(__DIR__, 2) . '/storage/sesiones_activas.json';
    }

    /** @return array<int, array> */
    private static function leer(): array {
        // Descarta registros vencidos (limpieza automática al leer)
        $limpio = [];
        foreach (self::leerBruto() as $id => $registro) {
            if (self::registroVigente($registro)) {
                $limpio[$id] = $registro;
            }
        }

        return $limpio;
    }

    /** Lectura sin descartar lo vencido: permite distinguir 'vencido' de 'ausente'. */
    private static function leerBruto(): array {
        $ruta = self::rutaArchivo();
        if (!is_file($ruta)) {
            return [];
        }

        $crudo = @file_get_contents($ruta);
        if ($crudo === false || trim($crudo) === '') {
            return [];
        }

        $datos = json_decode($crudo, true);
        if (!is_array($datos)) {
            return [];
        }

        $limpio = [];
        foreach ($datos as $id => $registro) {
            if (is_array($registro)) {
                $limpio[(int)$id] = $registro;
            }
        }

        return $limpio;
    }

    private static function escribir(array $datos): void {
        $ruta = self::rutaArchivo();
        $dir = dirname($ruta);

        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            error_log('[SesionUnica] No se pudo crear el directorio storage/');
            return;
        }

        // storage/ no se versiona: se protege aquí mismo contra acceso web
        $htaccess = $dir . '/.htaccess';
        if (!is_file($htaccess)) {
            @file_put_contents($htaccess, "Require all denied\n", LOCK_EX);
        }

        $json = json_encode($datos, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return;
        }

        // LOCK_EX evita que dos peticiones simultáneas se sobrescriban
        if (@file_put_contents($ruta, $json, LOCK_EX) === false) {
            error_log('[SesionUnica] No se pudo escribir storage/sesiones_activas.json');
        }
    }
}

?>