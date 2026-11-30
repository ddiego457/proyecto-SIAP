<?php
namespace EquipoSiap\Siap\helpers;

trait SessionTrait {

    private $loginUrl = '?url=inicio';

    // Catálogo de módulos del sistema (clave de la URL => etiqueta visible).
    // Debe mantenerse en sincronía con las llamadas a requireModule(...) de los controladores.
    private $catalogoModulos = [
        'dependencia'        => 'Dependencias',
        'responsable'        => 'Responsables',
        'proveedor'          => 'Proveedores',
        'tasaBCV'            => 'Tasa BCV',
        'requerimiento'      => 'Requerimientos',
        'productosServicios' => 'Productos y Servicios',
        'periodo'            => 'Periodo',
        'reporte'            => 'Informes',
    ];

    // Módulos permitidos por rol POR DEFECTO. Se usan como respaldo cuando el rol
    // no está definido en app/config/roles_modulos.json. '*' = todos los módulos.
    // ('perfil' = cambio de foto de perfil desde la sidebar; se permite siempre, ver rolAccedeA)
    private $modulosPorRol = [
        'Administrador' => '*',
        'Coordinador'   => '*',
        'Usuario'       => ['requerimiento', 'reporte', 'perfil'],
    ];
    // Roles protegidos: acceso total fijo, no se pueden personalizar desde el registro de roles.
    private $rolesAccesoTotal = ['Administrador', 'Coordinador'];
    // Roles con acceso a todos los módulos administrativos.
    private $rolesAdmin = ['Administrador', 'Coordinador'];
    // Destino tras login / redirecciones, según rol
    private $homeUrlPorRol = [
        'Coordinador' => '?url=requerimiento&type=main',
    ];
    private $homeUrl = '?url=requerimiento&type=main';

    // Configuración personalizada de acceso a módulos por rol (JSON) y su cache por petición.
    private static $cacheModulosRol = null;

    public function startSession(): void {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
    }

    public function isLoggedIn(): bool {
        $this->startSession();
        return isset($_SESSION['sesion']) && $_SESSION['sesion'] === true;
    }

    public function setSession(array $data): void {
        $this->startSession();
        $_SESSION['sesion'] = true;
        foreach ($data as $key => $value) {
            $_SESSION[$key] = $value;
        }
    }

    public function requireLogin(): void {
        if (!$this->isLoggedIn()) {
            // En AJAX no tiene sentido redirigir: se responde 401 para que
            // assets/js/sesion.js pueda mostrar el aviso y volver al login.
            if ($this->esPeticionAjax()) {
                header('Content-Type: application/json; charset=utf-8');
                http_response_code(401);
                echo json_encode([
                    'success' => false,
                    'error'   => 'sesion_cerrada',
                    'message' => 'Su sesión ya no es válida. Inicie sesión nuevamente.',
                ]);
                exit;
            }
            header("Location: " . $this->loginUrl);
            exit();
        }
        // Tarea 1.5 + cierre de sesión: se revalida en CADA petición.
        $this->validarSesionViva();
    }

    // ─── Sesión viva: inactividad, cierre de pestaña y cuenta vigente ──────

    // Minutos sin ninguna petición antes de cerrar la sesión. Es el respaldo
    // cuando el navegador muere sin avisar (crash, cierre forzado, sleep).
    private function limiteInactividadSegundos(): int {
        $minutos = (int) EnvHelper::get('SESSION_TIMEOUT_MINUTUTES', '30');
        if ($minutos < 1) {
            $minutos = 30;
        }
        return $minutos * 60;
    }

    // Segundos de gracia entre el aviso de cierre de pestaña y el cierre real.
    // Da tiempo a que la página siguiente confirme que fue una navegación
    // (clic en la sidebar, F5) y no un cierre verdadero de la ventana.
    private function graciaCierreSegundos(): int {
        $segundos = (int) EnvHelper::get('SESSION_GRACE_SEGUNDOS', '10');
        if ($segundos < 1) {
            $segundos = 10;
        }
        return $segundos;
    }

    // ¿La petición espera JSON? (jQuery envía X-Requested-With solo.)
    private function esPeticionAjax(): bool {
        if (strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest') {
            return true;
        }
        return strpos(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json') !== false;
    }

    // Destruye la sesión y sus cookies, sin redirigir (compartido por logout,
    // por los cierres automáticos y por la validación de cada petición).
    private function destruirSesion(): void {
        $this->startSession();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', $params['secure'] ?? false, $params['httponly'] ?? true);
        }
        session_destroy();
    }

    // Termina la sesión avisando al cliente: JSON 401 para AJAX (el JS de
    // sesión.js redirige al login) o redirect con ?motivo= para navegación.
    private function finalizarSesion(string $motivo, string $mensaje): void {
        // Libera la sesión única si sigue siendo nuestra (coincide el token).
        // Con motivo 'sesion_unica' el token ya no coincide, así que se
        // respeta la sesión del otro dispositivo.
        SesionUnicaHelper::liberar(
            isset($_SESSION['id_responsable']) ? (int)$_SESSION['id_responsable'] : 0,
            isset($_SESSION['sesion_token']) ? (string)$_SESSION['sesion_token'] : ''
        );

        $this->destruirSesion();

        if ($this->esPeticionAjax()) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(401);
            echo json_encode([
                'success' => false,
                'error'   => $motivo,
                'message' => $mensaje,
            ]);
            exit;
        }

        header('Location: ' . $this->loginUrl . '&motivo=' . rawurlencode($motivo));
        exit;
    }

    // Comprueba que la sesión siga siendo válida antes de dejar operar:
    //  1) no expirada por inactividad (cierre no avisado);
    //  2) sin una propuesta de cierre de pestaña ya vencida;
    //  3) la sesión siga siendo la única vigente para ese usuario;
    //  4) la cuenta siga activa en BD (TAREA 1.5).
    // Al fallar, destruye la sesión y responde según el tipo de petición.
    private function validarSesionViva(): void {
        $this->startSession();

        // 1) Inactividad: nadie ha hecho peticiones durante el tiempo límite.
        $ultima = isset($_SESSION['ultima_actividad']) ? (int)$_SESSION['ultima_actividad'] : 0;
        if ($ultima > 0 && (time() - $ultima) > $this->limiteInactividadSegundos()) {
            $this->finalizarSesion('inactividad',
                'Su sesión se cerró por inactividad. Inicie sesión nuevamente.');
        }

        // 2) Una pestaña avisó de su cierre y nadie confirmó que fue una
        //    navegación: se trata como cierre real de la ventana.
        if (isset($_SESSION['cierre_propuesto']) && is_array($_SESSION['cierre_propuesto'])) {
            $serverTs = isset($_SESSION['cierre_propuesto']['serverTs']) ? (int)$_SESSION['cierre_propuesto']['serverTs'] : 0;
            if ((time() - $serverTs) > $this->graciaCierreSegundos()) {
                $this->finalizarSesion('sesion_cerrada',
                    'Se cerró la ventana del sistema. Inicie sesión nuevamente.');
            }
        }

        // 3) SESIÓN ÚNICA: el token de esta sesión debe seguir siendo el
        //    vigente en storage/sesiones_activas.json. Si no coincide, otro
        //    dispositivo ya inició sesión con las mismas credenciales.
        $this->validarSesionUnica();

        // 4) TAREA 1.5: la cuenta debe seguir vigente en la base de datos.
        //    Si la BD falla se omite la comprobación (fail-open): mejor seguir
        //    sirviendo la petición que expulsar a todos por un fallo puntual.
        $idResponsable = isset($_SESSION['id_responsable']) ? (int)$_SESSION['id_responsable'] : 0;
        if ($idResponsable <= 0) {
            $this->finalizarSesion('cuenta_inactiva',
                'Su sesión ya no es válida. Inicie sesión nuevamente.');
        }

        $cuenta = null;
        try {
            $usuario = new \EquipoSiap\Siap\model\UserModel();
            $cuenta = $usuario->getEstadoSesion($idResponsable);
        } catch (\Throwable $e) {
            $cuenta = false; // false = no se pudo consultar -> no se expulsa
        }

        if ($cuenta === null) {
            $this->finalizarSesion('cuenta_inactiva',
                'Su cuenta fue deshabilitada o dejó de tener una dependencia asignada. Contacte al administrador.');
        }

        // Sincroniza con la BD lo que pudo cambiar estando la sesión abierta
        // (rol, dependencia, nombre o foto) para no operar con datos viejos.
        if ($cuenta !== false) {
            if (isset($cuenta['rol']) && $_SESSION['rol'] !== $cuenta['rol']) {
                $_SESSION['rol'] = $cuenta['rol'];
            }
            if (isset($cuenta['id_dep']) && (int)$_SESSION['id_dep'] !== (int)$cuenta['id_dep']) {
                $_SESSION['id_dep'] = (int)$cuenta['id_dep'];
            }
            if (isset($cuenta['nombre']) && $_SESSION['nombre'] !== $cuenta['nombre']) {
                $_SESSION['nombre'] = $cuenta['nombre'];
            }
            if (array_key_exists('foto', $cuenta) && ($_SESSION['foto'] ?? null) !== $cuenta['foto']) {
                $_SESSION['foto'] = $cuenta['foto'];
            }
            if (isset($cuenta['nom_dep']) && $_SESSION['usuario'] !== $cuenta['nom_dep']) {
                $_SESSION['usuario'] = $cuenta['nom_dep'];
            }
        }

        // Cada petición mantiene viva la sesión (el pulso de sesión.js lo hace
        // también cuando la pestaña está abierta pero sin usar).
        $_SESSION['ultima_actividad'] = time();
    }

    // ─── Sesión única: un solo dispositivo por usuario ────────────────────

    // Compara el token de esta sesión con el registrado en
    // storage/sesiones_activas.json. Si cambió (o la sesión no tiene token,
    // por haberse creado antes de este cambio), se cierra la sesión.
    private function validarSesionUnica(): void {
        $idResponsable = isset($_SESSION['id_responsable']) ? (int)$_SESSION['id_responsable'] : 0;
        if ($idResponsable <= 0) {
            return; // sin usuario no hay nada que comparar (lo resuelve la cuenta)
        }

        $token = isset($_SESSION['sesion_token']) ? (string)$_SESSION['sesion_token'] : '';

        // Sesión anterior a la implementación: sin token no es la única
        // vigente, se pide un nuevo inicio de sesión (una sola vez).
        if ($token === '') {
            $this->finalizarSesion('sesion_expirada',
                'Su sesión ya no es válida. Inicie sesión nuevamente.');
        }

        $estado = SesionUnicaHelper::estado($idResponsable, $token);

        // 'vencido' se reporta como inactividad: es el mismo caso del
        // chequeo 1 (normalmente ya habría cortado antes por ese motivo).
        if ($estado === 'vencido') {
            $this->finalizarSesion('inactividad',
                'Su sesión se cerró por inactividad. Inicie sesión nuevamente.');
        }

        // 'ausente' (registro borrado) o 'ajeno' (otro dispositivo inició
        // sesión y reemplazó este token).
        if ($estado !== 'ok') {
            $this->finalizarSesion('sesion_unica',
                'Su sesión fue abierta desde otro dispositivo. Inicie sesión nuevamente.');
        }
    }

    public function redirectIfLoggedIn(): void {
        if ($this->isLoggedIn()) {
            header("Location: " . $this->homeForRole());
            exit();
        }
    }

    public function requireModule($modulo): void {
        $this->startSession();
        $rol = isset($_SESSION['rol']) ? $_SESSION['rol'] : '';

        if ($this->rolAccedeA($rol, $modulo)) {
            return;
        }

        if (!$this->rolConocido($rol)) {
            http_response_code(403);
            exit('Acceso denegado.');
        }
        header("Location: " . $this->homeForRole());
        exit();
    }

    // Destino tras login / redirecciones. Se valida contra los módulos permitidos
    // para evitar bucles de redirección cuando el rol no tiene 'requerimiento'.
    private function homeForRole(): string {
        $rol = isset($_SESSION['rol']) ? $_SESSION['rol'] : '';
        $home = isset($this->homeUrlPorRol[$rol]) ? $this->homeUrlPorRol[$rol] : $this->homeUrl;

        if ($this->rolAccedeA($rol, 'requerimiento')) {
            return $home;
        }

        foreach (array_keys($this->catalogoModulos) as $modulo) {
            if ($this->rolAccedeA($rol, $modulo)) {
                return '?url=' . $modulo . '&type=main';
            }
        }

        // Rol sin ningún módulo permitido: cerrar sesión en vez de entrar en bucle.
        return '?url=inicio&type=logout';
    }

    public function esAdmin(): bool {
        $this->startSession();
        $rol = isset($_SESSION['rol']) ? $_SESSION['rol'] : '';
        return in_array($rol, $this->rolesAdmin, true);
    }

    public function esSuperAdmin(): bool {
        $this->startSession();
        return isset($_SESSION['rol']) && $_SESSION['rol'] === 'Coordinador';
    }

    public function puedeGestionarRoles(): bool {
        return $this->esSuperAdmin();
    }

    public function puedeGestionarPartidas(): bool {
        return $this->esSuperAdmin();
    }

    public function puedeGestionarUnidades(): bool {
        return $this->esSuperAdmin();
    }

    // ─── Acceso a módulos por rol ─────────────────────────────────────
    // Catálogo disponible (clave => etiqueta) para la UI (sidebar, modal de roles).
    public function getCatalogoModulos(): array {
        return $this->catalogoModulos;
    }

    // Ruta del archivo JSON con la personalización de acceso por rol.
    private function archivoModulosRol(): string {
        return dirname(__DIR__) . '/config/roles_modulos.json';
    }

    // Lectura del JSON. Devuelve [] si el archivo no existe o está corrupto.
    private function leerModulosRol(): array {
        if (self::$cacheModulosRol !== null) {
            return self::$cacheModulosRol;
        }

        $config = [];
        $ruta = $this->archivoModulosRol();
        if (is_file($ruta)) {
            $contenido = @file_get_contents($ruta);
            if ($contenido !== false) {
                $decodificado = json_decode($contenido, true);
                if (is_array($decodificado)) {
                    $config = $decodificado;
                }
            }
        }

        self::$cacheModulosRol = $config;
        return $config;
    }

    // ¿El rol existe para el sistema (protegido, con respaldo por defecto o configurado en JSON)?
    private function rolConocido($rol): bool {
        if (!is_string($rol) || $rol === '') {
            return false;
        }
        return in_array($rol, $this->rolesAccesoTotal, true)
            || isset($this->modulosPorRol[$rol])
            || array_key_exists($rol, $this->leerModulosRol());
    }

    // Módulos efectivos de un rol: siempre un array de claves del catálogo ([] = sin acceso).
    public function modulosPermitidos($rol): array {
        $rol = is_string($rol) ? trim($rol) : '';
        if ($rol === '') {
            return [];
        }

        // Roles protegidos: acceso total fijo, ignoran el JSON.
        if (in_array($rol, $this->rolesAccesoTotal, true)) {
            return array_keys($this->catalogoModulos);
        }

        $config = $this->leerModulosRol();
        $modulos = array_key_exists($rol, $config)
            ? $config[$rol]
            : (isset($this->modulosPorRol[$rol]) ? $this->modulosPorRol[$rol] : null);

        if ($modulos === '*') {
            return array_keys($this->catalogoModulos);
        }
        if (!is_array($modulos)) {
            return [];
        }

        // Solo se consideran claves vigentes del catálogo (mantiene el orden del catálogo).
        return array_values(array_intersect(array_keys($this->catalogoModulos), $modulos));
    }

    // ¿El rol tiene acceso a la totalidad de los módulos?
    public function esAccesoTotalRol($rol): bool {
        $rol = is_string($rol) ? trim($rol) : '';
        if ($rol === '') {
            return false;
        }
        if (in_array($rol, $this->rolesAccesoTotal, true)) {
            return true;
        }

        $config = $this->leerModulosRol();
        $modulos = array_key_exists($rol, $config)
            ? $config[$rol]
            : (isset($this->modulosPorRol[$rol]) ? $this->modulosPorRol[$rol] : null);

        return $modulos === '*';
    }

    // Acceso público para vistas (sidebar): ¿puede el rol actual ver/entrar a este módulo?
    public function puedeAccederModulo($modulo): bool {
        $this->startSession();
        $rol = isset($_SESSION['rol']) ? $_SESSION['rol'] : '';
        return $this->rolAccedeA($rol, $modulo);
    }

    // Guarda la personalización de un rol en el JSON. '*' = acceso total.
    public function guardarModulosRol(string $rol, $modulos): bool {
        $rol = trim($rol);
        if ($rol === '' || in_array($rol, $this->rolesAccesoTotal, true)) {
            return false;
        }

        if (is_array($modulos)) {
            // Solo claves vigentes del catálogo, en el orden del catálogo.
            $modulos = array_values(array_intersect(array_keys($this->catalogoModulos), $modulos));
        } elseif ($modulos !== '*') {
            return false;
        }

        $config = $this->leerModulosRol();
        $config[$rol] = $modulos;
        ksort($config);

        $json = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return false;
        }

        if (@file_put_contents($this->archivoModulosRol(), $json . PHP_EOL, LOCK_EX) === false) {
            return false;
        }

        self::$cacheModulosRol = $config;
        return true;
    }

    private function rolAccedeA($rol, $modulo): bool {
        // 'perfil' (foto desde la sidebar) es accesible para todos los roles.
        if ($modulo === 'perfil') {
            return true;
        }
        if (!$this->rolConocido($rol)) {
            return false;
        }
        return in_array($modulo, $this->modulosPermitidos($rol), true);
    }

    public function logout(): void {
        // Libera la sesión única ANTES de destruirla, y solo si el token
        // coincide: así no se borra la sesión de otro dispositivo que ya
        // haya reemplazado a la nuestra.
        $this->startSession();
        SesionUnicaHelper::liberar(
            isset($_SESSION['id_responsable']) ? (int)$_SESSION['id_responsable'] : 0,
            isset($_SESSION['sesion_token']) ? (string)$_SESSION['sesion_token'] : ''
        );

        $this->destruirSesion();

        // Cierre pedido por JS (beacon de pestaña / fetch keepalive): se responde
        // JSON en vez de redirigir, ya que la respuesta no se navega.
        if ($this->esPeticionAjax()) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => true, 'message' => 'Sesión cerrada.']);
            exit;
        }

        header("Location: " . $this->loginUrl);
        exit();
    }
}

?>
