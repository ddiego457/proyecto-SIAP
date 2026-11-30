<?php


use EquipoSiap\Siap\model\UserModel;
use EquipoSiap\Siap\helpers\MailHelper;
use EquipoSiap\Siap\helpers\IntentosLoginHelper;
use EquipoSiap\Siap\helpers\SesionUnicaHelper;
use EquipoSiap\Siap\helpers\EnvHelper;

// CIERRE DE SESIÓN: ?url=inicio&type=logout
if (isset($_GET['type']) && $_GET['type'] == 'logout') {
    $this->logout();
}

// PULSO DE SESIÓN: ?url=inicio&type=ping (assets/js/sesion.js, cada 60 s)
// Renueva la actividad y revoca una propuesta de cierre cuando en realidad
// fue una navegación dentro del sistema (clic en la sidebar, F5).
if (isset($_GET['type']) && $_GET['type'] == 'ping') {
    header('Content-Type: application/json; charset=utf-8');

    if (!$this->isLoggedIn()) {
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'error'   => 'sesion_cerrada',
            'message' => 'Su sesión ya no es válida. Inicie sesión nuevamente.',
        ]);
        exit;
    }

    $clientTs = isset($_POST['clientTs']) ? (int)$_POST['clientTs'] : 0;

    // SESIÓN ÚNICA: si otro dispositivo reemplazó esta sesión, se avisa ya
    // (devuelve 401 con el motivo y destruye la sesión).
    $this->validarSesionUnica();

    if ($clientTs > 0) {
        // La página siguiente confirmó que la pestaña no se cerró: se revoca el
        // cierre propuesto y se recuerda el sello por si el aviso de cierre
        // llega DESPUÉS de esta confirmación (ambos órdenes quedan cubiertos).
        unset($_SESSION['cierre_propuesto']);
        $_SESSION['cierre_confirmado_ts'] = $clientTs;
    }

    $_SESSION['ultima_actividad'] = time();

    // Mantiene viva la sesión única en storage/ mientras la pestaña use el
    // sistema (si no, el registro vencería por inactividad y otro dispositivo
    // podría entrar).
    SesionUnicaHelper::renovar(
        isset($_SESSION['id_responsable']) ? (int)$_SESSION['id_responsable'] : 0,
        isset($_SESSION['sesion_token']) ? (string)$_SESSION['sesion_token'] : ''
    );

    echo json_encode([
        'success'          => true,
        'propuestaActiva'  => isset($_SESSION['cierre_propuesto']),
        'tiempoRestante'   => $this->limiteInactividadSegundos(),
    ]);
    exit;
}

// CIERRE DE PESTAÑA: ?url=inicio&type=cerrar_sesion (fetch keepalive/beacon)
// NO destruye la sesión: deja una propuesta con vencimiento. Si durante la
// gracia nadie la revoca (porque la ventana realmente se cerró), la próxima
// petición la destruye en SessionTrait::validarSesionViva().
if (isset($_GET['type']) && $_GET['type'] == 'cerrar_sesion') {
    header('Content-Type: application/json; charset=utf-8');

    if ($this->isLoggedIn()) {
        $clientTs = isset($_POST['clientTs']) ? (int)$_POST['clientTs'] : 0;
        $yaConfirmado = $clientTs > 0
            && isset($_SESSION['cierre_confirmado_ts'])
            && (int)$_SESSION['cierre_confirmado_ts'] === $clientTs;

        // Si la navegación ya confirmó este mismo sello, el aviso de cierre
        // llegó tarde y corresponde a una página que sigue viva: se ignora.
        if (!$yaConfirmado) {
            $_SESSION['cierre_propuesto'] = [
                'clientTs' => $clientTs,
                'serverTs' => time(),
            ];
        }
    }

    echo json_encode(['success' => true]);
    exit;
}

$userModel = new UserModel();
$error = false;
$success = false;

// Aviso informativo (no es un error de formulario) cuando la sesión se cerró
// desde fuera del login: cuenta deshabilitada, inactividad o cierre de ventana.
// Los mensajes deben mantenerse en sincronía con SessionTrait::finalizarSesion().
$aviso = false;
$motivoSesion = isset($_GET['motivo']) ? (string)$_GET['motivo'] : '';
if ($motivoSesion !== '') {
    $avisosSesion = [
        'cuenta_inactiva' => 'Su cuenta fue deshabilitada o dejó de tener una dependencia asignada. Contacte al administrador.',
        'inactividad'     => 'Su sesión se cerró por inactividad. Inicie sesión nuevamente.',
        'sesion_cerrada'  => 'Se cerró la ventana del sistema. Inicie sesión nuevamente.',
        'sesion_unica'    => 'Su sesión fue abierta desde otro dispositivo. Inicie sesión nuevamente.',
        'sesion_expirada' => 'Su sesión ya no es válida. Inicie sesión nuevamente.',
    ];
    if (isset($avisosSesion[$motivoSesion])) {
        $aviso = $avisosSesion[$motivoSesion];
    }
}

// RECUPERACIÓN paso 1: solicitar enlace por correo (?url=inicio&type=recuperar)
if (isset($_GET['type']) && $_GET['type'] == 'recuperar') {

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $dato = trim(isset($_POST['dato']) ? $_POST['dato'] : '');

        if ($dato === '') {
            $error = "Ingrese su correo o usuario.";
        } else {
            $user = $userModel->getByEmailOUsuario($dato);

            if ($user === null) {
                $error = "No hay ninguna cuenta activa registrada con ese correo o usuario.";
            } else if (empty($user['email'])) {
                // Usuario sin correo registrado: no hay adónde enviar el enlace
                $error = "Esta opción no está disponible, usuario sin correo.";
            } else {
                $token = $userModel->createResetToken($user['id_responsable']);

                if ($token === null) {
                    $error = "No se pudo generar el enlace de recuperación. Intente de nuevo.";
                } else {
                    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                    $basePath = implode('/', array_map('rawurlencode', explode('/', rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\'))));
                    $resetUrl = $scheme . '://' . $_SERVER['HTTP_HOST'] . $basePath . '/?url=inicio&type=reset&token=' . $token;

                    // Plantilla y asunto desde /.env (EnvHelper)
                    $asunto = EnvHelper::get('MAIL_SUBJECT_RECUPERACION', 'Recuperación de contraseña — SIAP');
                    $plantilla = EnvHelper::get('MAIL_TEMPLATE_RECUPERACION', 'recuperacion');

                    $body = MailHelper::plantilla($plantilla, [
                        'nombre'   => $user['nom_resp'],
                        'resetUrl' => $resetUrl,
                    ]);

                    if ($body === '') {
                        // Sin plantilla no se envía nada: se informa al usuario
                        $error = "No se pudo preparar el correo de recuperación. Contacte al administrador.";
                    } else if (MailHelper::send($user['email'], $asunto, $body)) {
                        $success = "Se envió un correo de recuperación a: " . $user['email'] . ". Siga el enlace para cambiar su contraseña.";
                    } else {
                        // Sin token que borrar: no se guardó nada en la BD
                        $error = "No se pudo enviar el correo. Verifique la configuración de correo del sistema o contacte al administrador.";
                    }
                }
            }
        }
    }

    include 'app/view/recuperarView.php';
    return;
}

// RECUPERACIÓN paso 2: nueva contraseña (?url=inicio&type=reset&token=...)
if (isset($_GET['type']) && $_GET['type'] == 'reset') {

    $token = isset($_GET['token']) ? (string)$_GET['token'] : '';
    $idResponsable = $userModel->validateResetToken($token);

    if ($idResponsable === null) {
        $error = "El enlace de recuperación no es válido o ha expirado. Solicite uno nuevo.";
        include 'app/view/recuperarView.php';
        return;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $pass1 = isset($_POST['nueva_password']) ? (string)$_POST['nueva_password'] : '';
        $pass2 = isset($_POST['confirmar_password']) ? (string)$_POST['confirmar_password'] : '';

        if ($pass1 === '' || $pass2 === '') {
            $error = "Complete ambos campos de contraseña.";
        } else if ($pass1 !== $pass2) {
            $error = "Las contraseñas no coinciden.";
        } else {
            // El formato de la contraseña se valida dentro del modelo
            $resultado = $userModel->resetPassword($idResponsable, $pass1);
            if ($resultado['success']) {
                header('Location: ?url=inicio&reset=1');
                exit();
            }
            $error = $resultado['message'];
        }
    }

    include 'app/view/resetView.php';
    return;
}

// LOGIN
$this->redirectIfLoggedIn();

if (isset($_GET['reset']) && $_GET['reset'] == '1') {
    $success = "Contraseña restablecida exitosamente. Inicie sesión con su nueva contraseña.";
}

if($_SERVER['REQUEST_METHOD'] === 'POST'){

        $nombre =  isset($_POST['usuario']) ? $_POST['usuario'] : '';
        $contra = isset($_POST['contrasena']) ?$_POST['contrasena'] : '';

        // Mensaje único: no revela si el usuario existe ni cuál campo falló.
        $errorLogin = "Usuario o contraseña incorrectos.";

        if (empty($nombre) || empty($contra)) {
            $error = $errorLogin;
            include 'app/view/loginDesign.php';
            die();
        }

        // Bloqueo temporal por intentos fallidos (storage/login_attempts.json)
        $claveIntento = IntentosLoginHelper::clave($nombre);
        $segundosBloqueo = IntentosLoginHelper::bloqueado($claveIntento);
        if ($segundosBloqueo > 0) {
            $error = IntentosLoginHelper::mensajeBloqueo($segundosBloqueo);
            include 'app/view/loginDesign.php';
            die();
        }

        $loginResult =  $userModel->getLoginSistema($nombre,$contra);

        if (isset($loginResult['status']) && $loginResult['status'] == 1) {
            IntentosLoginHelper::limpiar($claveIntento);

            $idResponsableLogin = (int)$loginResult['data'][0]['id_responsable'];

            // SESIÓN ÚNICA: si ya hay una sesión vigente para este usuario
            // (otro dispositivo con las mismas credenciales), NO se autentica.
            // Solo se evalúa tras validar la contraseña, para no revelar si
            // la cuenta existe.
            if (SesionUnicaHelper::haySesionActiva($idResponsableLogin)) {
                $error = "Ya tiene una sesión activa en otro dispositivo. "
                    . "Cierre esa sesión o espere "
                    . (int)ceil($this->limiteInactividadSegundos() / 60)
                    . " minutos de inactividad.";
                include 'app/view/loginDesign.php';
                die();
            }

            // Nueva sesión: ID regenerado (evita fijación de sesión) y token
            // aleatorio que identifica esta sesión como la única vigente.
            session_regenerate_id(true);
            $tokenSesion = SesionUnicaHelper::generarToken();
            SesionUnicaHelper::registrar($idResponsableLogin, $tokenSesion);

            $this->setSession([
                'rol'            => $loginResult['data'][0]['rol'],
                'id_dep'         => $loginResult['data'][0]['id_dep'],
                'usuario'        => $loginResult['data'][0]['dependencia'],
                'nombre'         => $loginResult['data'][0]['responsable'],
                'id_responsable' => $idResponsableLogin,
                'foto'           => $loginResult['data'][0]['foto'],
                'sesion_token'   => $tokenSesion,
                'ultima_actividad' => time(),
            ]);
            $home = $this->homeForRole();
            header('location: ' . $home);
            die();
        }

        // Login fallido (usuario inexistente, inactivo o contraseña inválida):
        // se cuenta el intento y se responde SIEMPRE el mismo mensaje.
        $restantes = IntentosLoginHelper::registrarFallo($claveIntento);
        $intentosRestantes = IntentosLoginHelper::MAX_INTENTOS - $restantes;
        $error = $errorLogin;
        if ($restantes >= IntentosLoginHelper::MAX_INTENTOS) {
            $error = IntentosLoginHelper::mensajeBloqueo(IntentosLoginHelper::BLOQUEO_SEGUNDOS);
        } else if ($intentosRestantes === 1) {
            $error .= " Le queda 1 intento antes de bloquear el acceso temporalmente.";
        } else if ($intentosRestantes > 1) {
            $error .= " Le quedan " . $intentosRestantes . " intentos antes de bloquear el acceso temporalmente.";
        }
}
include 'app/view/loginDesign.php';


?>
