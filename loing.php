<?php
session_start();
require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/correo_config.php';

// Actualizar actividad si el usuario ya está logueado.
if (isset($_SESSION['usuario_id'])) {
    $_SESSION['ultima_actividad'] = time();
}

// Verificación de sesión expirada (20 minutos = 1200 segundos).
if (isset($_SESSION['ultima_actividad']) && (time() - $_SESSION['ultima_actividad'] > 1200)) {
    session_destroy();
    header('Location: loing.php?expirada=1');
    exit;
}
$_SESSION['ultima_actividad'] = time();

$mensaje = '';

// Aviso mostrado cuando la sesión se cerró por inactividad.
if (isset($_GET['expirada']) && $_GET['expirada'] === '1') {
    $mensaje = 'Tu sesión expiró por inactividad. Inicia sesión de nuevo.';
}

function enviar_codigo_recuperacion(string $correo, string $codigo): bool
{
    $asunto = 'Codigo de recuperacion - Banco Nacional';
    $mensaje = "Tu codigo de recuperacion es: {$codigo}\n\nEste codigo vence en 15 minutos. Si no solicitaste este cambio, ignora este mensaje.";
    $conexion_smtp = @fsockopen(SMTP_HOST, SMTP_PORT, $error_numero, $error_texto, 15);
    if (!$conexion_smtp) {
        return false;
    }

    $leer_respuesta = static function ($conexion_smtp): string {
        $respuesta = '';
        while (($linea = fgets($conexion_smtp, 515)) !== false) {
            $respuesta .= $linea;
            if (isset($linea[3]) && $linea[3] === ' ') {
                break;
            }
        }
        return $respuesta;
    };
    $enviar_comando = static function ($conexion_smtp, string $comando) use ($leer_respuesta): string {
        fwrite($conexion_smtp, $comando . "\r\n");
        return $leer_respuesta($conexion_smtp);
    };

    $respuesta = $leer_respuesta($conexion_smtp);
    if (substr($respuesta, 0, 3) !== '220') {
        fclose($conexion_smtp);
        return false;
    }
    $respuesta = $enviar_comando($conexion_smtp, 'EHLO localhost');
    if (substr($respuesta, 0, 3) !== '250') {
        fclose($conexion_smtp);
        return false;
    }
    $respuesta = $enviar_comando($conexion_smtp, 'STARTTLS');
    if (substr($respuesta, 0, 3) !== '220' || !stream_socket_enable_crypto($conexion_smtp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
        fclose($conexion_smtp);
        return false;
    }
    $respuesta = $enviar_comando($conexion_smtp, 'EHLO localhost');
    $respuesta = $enviar_comando($conexion_smtp, 'AUTH LOGIN');
    $respuesta = $enviar_comando($conexion_smtp, base64_encode(SMTP_USUARIO));
    $respuesta = $enviar_comando($conexion_smtp, base64_encode(SMTP_CLAVE));
    if (substr($respuesta, 0, 3) !== '235') {
        fclose($conexion_smtp);
        return false;
    }
    if (substr($enviar_comando($conexion_smtp, 'MAIL FROM:<' . SMTP_USUARIO . '>'), 0, 3) !== '250'
        || substr($enviar_comando($conexion_smtp, 'RCPT TO:<' . $correo . '>'), 0, 3) !== '250') {
        fclose($conexion_smtp);
        return false;
    }

    fwrite($conexion_smtp, "DATA\r\n");
    if (substr($leer_respuesta($conexion_smtp), 0, 3) !== '354') {
        fclose($conexion_smtp);
        return false;
    }
    $contenido = "From: " . SMTP_USUARIO . "\r\n"
        . "To: {$correo}\r\n"
        . "Subject: {$asunto}\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n\r\n"
        . str_replace("\n.", "\n..", $mensaje) . "\r\n.";
    fwrite($conexion_smtp, $contenido . "\r\n");
    $enviado = substr($leer_respuesta($conexion_smtp), 0, 3) === '250';
    $enviar_comando($conexion_smtp, 'QUIT');
    fclose($conexion_smtp);
    return $enviado;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = $_POST['accion'] ?? '';

    if ($accion === 'enviar_codigo') {
        $correo_recuperacion = trim($_POST['correo_recuperacion'] ?? '');
        $mensaje = 'Si el correo existe, enviaremos un codigo a esa direccion.';

        if (filter_var($correo_recuperacion, FILTER_VALIDATE_EMAIL)) {
            $consulta = $conexion->prepare('SELECT id, correo FROM usuarios WHERE correo = ? LIMIT 1');
            $consulta->bind_param('s', $correo_recuperacion);
            $consulta->execute();
            $datos_recuperacion = $consulta->get_result()->fetch_assoc();
            $consulta->close();

            if ($datos_recuperacion) {
                $limite_reenvio = $conexion->prepare(
                    'SELECT id FROM recuperacion_contrasena WHERE usuario_id = ? AND creado_at > DATE_SUB(NOW(), INTERVAL 1 MINUTE) ORDER BY id DESC LIMIT 1'
                );
                $usuario_id_recuperacion = (int) $datos_recuperacion['id'];
                $limite_reenvio->bind_param('i', $usuario_id_recuperacion);
                $limite_reenvio->execute();
                $codigo_reciente = $limite_reenvio->get_result()->fetch_assoc();
                $limite_reenvio->close();

                if ($codigo_reciente) {
                    $mensaje = 'Debes esperar 1 minuto antes de pedir otro codigo.';
                } else {
                $codigo = (string) random_int(100000, 999999);
                $codigo_hash = password_hash($codigo, PASSWORD_DEFAULT);
                $guardar_codigo = $conexion->prepare(
                    'INSERT INTO recuperacion_contrasena (usuario_id, codigo_hash, creado_at, expira_at) VALUES (?, ?, NOW(), DATE_ADD(NOW(), INTERVAL 15 MINUTE))'
                );
                $guardar_codigo->bind_param('is', $usuario_id_recuperacion, $codigo_hash);
                $guardar_codigo->execute();
                $guardar_codigo->close();
                if (!enviar_codigo_recuperacion($datos_recuperacion['correo'], $codigo)) {
                    $mensaje = 'No se pudo enviar el correo. Configura un servidor SMTP en XAMPP.';
                }
                }
            }
        }
    }

    if ($accion === 'verificar_codigo') {
        $correo_recuperacion = trim($_POST['correo_recuperacion'] ?? '');
        $codigo = trim($_POST['codigo_recuperacion'] ?? '');
        $consulta = $conexion->prepare('SELECT id FROM usuarios WHERE correo = ? LIMIT 1');
        $consulta->bind_param('s', $correo_recuperacion);
        $consulta->execute();
        $datos_usuario_recuperacion = $consulta->get_result()->fetch_assoc();
        $consulta->close();

        $codigo_valido = null;
        if ($datos_usuario_recuperacion && preg_match('/^\d{6}$/', $codigo)) {
            $buscar_codigo = $conexion->prepare(
                'SELECT id, codigo_hash FROM recuperacion_contrasena WHERE usuario_id = ? AND usado = 0 AND expira_at > NOW() ORDER BY id DESC LIMIT 1'
            );
            $usuario_id_recuperacion = (int) $datos_usuario_recuperacion['id'];
            $buscar_codigo->bind_param('i', $usuario_id_recuperacion);
            $buscar_codigo->execute();
            $codigo_valido = $buscar_codigo->get_result()->fetch_assoc();
            $buscar_codigo->close();
        }

        if ($codigo_valido && password_verify($codigo, $codigo_valido['codigo_hash'])) {
            $_SESSION['recuperacion_usuario_id'] = (int) $datos_usuario_recuperacion['id'];
            $_SESSION['recuperacion_codigo_id'] = (int) $codigo_valido['id'];
            $mensaje = 'Codigo validado. Ya puedes escribir tu nueva contraseña.';
        } else {
            $mensaje = 'El codigo no es valido o ya vencio.';
        }
    }

    if ($accion === 'cambiar_contrasena') {
        $nueva_contrasena = $_POST['nueva_contrasena'] ?? '';

        if (!isset($_SESSION['recuperacion_usuario_id'], $_SESSION['recuperacion_codigo_id']) || !preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d).{8,}$/', $nueva_contrasena)) {
            $mensaje = 'Primero valida el codigo. La contraseña debe tener mínimo 8 caracteres, una mayúscula, una minúscula y un número.';
        } else {
            $usuario_id_recuperacion = (int) $_SESSION['recuperacion_usuario_id'];
            $codigo_id_recuperacion = (int) $_SESSION['recuperacion_codigo_id'];
            $verificar_sesion = $conexion->prepare(
                'SELECT id FROM recuperacion_contrasena WHERE id = ? AND usuario_id = ? AND usado = 0 AND expira_at > NOW() LIMIT 1'
            );
            $verificar_sesion->bind_param('ii', $codigo_id_recuperacion, $usuario_id_recuperacion);
            $verificar_sesion->execute();
            $codigo_verificado = $verificar_sesion->get_result()->fetch_assoc();
            $verificar_sesion->close();

            if ($codigo_verificado) {
                $hash_nueva_contrasena = password_hash($nueva_contrasena, PASSWORD_DEFAULT);
                $actualizar = $conexion->prepare('UPDATE usuarios SET contrasena = ?, debe_cambiar_contrasena = 0 WHERE id = ?');
                $actualizar->bind_param('si', $hash_nueva_contrasena, $usuario_id_recuperacion);
                $actualizar->execute();
                $actualizar->close();

                $marcar_codigo = $conexion->prepare('UPDATE recuperacion_contrasena SET usado = 1 WHERE id = ?');
                $marcar_codigo->bind_param('i', $codigo_id_recuperacion);
                $marcar_codigo->execute();
                $marcar_codigo->close();
                unset($_SESSION['recuperacion_usuario_id'], $_SESSION['recuperacion_codigo_id']);
                $mensaje = 'Contraseña actualizada. Ya puedes iniciar sesión.';
            } else {
                $mensaje = 'El codigo no es valido o ya vencio.';
            }
        }
    }

    if (!in_array($accion, ['enviar_codigo', 'verificar_codigo', 'cambiar_contrasena'], true)) {
    $usuario = trim($_POST['usuario'] ?? '');
    $contrasena = $_POST['contrasena'] ?? '';

    if ($usuario === '' || $contrasena === '') {
        $mensaje = 'Escribe tu usuario y tu contraseña.';
    } else {
        $consulta = $conexion->prepare(
            'SELECT id, contrasena, debe_cambiar_contrasena, es_admin, rol FROM usuarios WHERE usuario = ? LIMIT 1'
        );
        $consulta->bind_param('s', $usuario);
        $consulta->execute();
        $datos_usuario = $consulta->get_result()->fetch_assoc();
        $consulta->close();

        if ($datos_usuario && password_verify($contrasena, $datos_usuario['contrasena'])) {
            session_regenerate_id(true);
            $_SESSION['usuario_id'] = (int) $datos_usuario['id'];
            $_SESSION['ultima_actividad'] = time();
            $rol_usuario = (string) ($datos_usuario['rol'] ?? 'cliente');
            if ((int) $datos_usuario['es_admin'] === 1 || $rol_usuario === 'admin') {
                $destino = 'admistrador.php';
            } elseif ($rol_usuario === 'cajero') {
                $destino = 'cajero.php';
            } elseif ($rol_usuario === 'gerente') {
                $destino = 'gerente.php';
            } else {
                $destino = 'principal.php';
            }
            header('Location: ' . $destino);
            exit;
        }

        $mensaje = 'El usuario o la contraseña no son correctos.';
    }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Login - Banco Nacional</title>
    <link rel="stylesheet" href="loing.css?v=3">
</head>
<body>
    <div class="brand-corner">
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="28" height="28" fill="white">
            <path d="M12 2L2 8v2h20V8L12 2zm-8 9v8h3v-8H4zm5 0v8h3v-8H9zm5 0v8h3v-8h-3zm5 0v8h3v-8h-3zM2 21h20v-2H2v2z"/>
        </svg>
        <span>BANCO<br>NACIONAL</span>
    </div>

    <div class="login-container">
        <div class="bank-icon">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="40" height="40" fill="white">
                <path d="M12 2L2 8v2h20V8L12 2zm-8 9v8h3v-8H4zm5 0v8h3v-8H9zm5 0v8h3v-8h-3zm5 0v8h3v-8h-3zM2 21h20v-2H2v2z"/>
            </svg>
        </div>
        <h2>BANCO NACIONAL</h2>
        <div class="underline"></div>
        <p class="subtitle">BIENVENIDO</p>

        <?php if ($mensaje): ?>
            <p class="login-error"><?= htmlspecialchars($mensaje, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>

        <form id="loginForm" method="POST" action="loing.php" autocomplete="off">
            <label class="field-label" for="usuario">Usuario</label>
            <div class="input-group">
                <span class="icon">👤</span>
                <input type="text" name="usuario" id="usuario" placeholder="Ingresa tu usuario" autocomplete="off" required>
            </div>

            <label class="field-label" for="passwordInput">Contraseña</label>
            <div class="input-group">
                <span class="icon">🔒</span>
                <input type="password" name="contrasena" id="passwordInput" placeholder="Ingresa tu contraseña" autocomplete="new-password">
                <span class="toggle-password" id="togglePassword">👁️</span>
            </div>

            <div class="row-options">
                <label class="checkbox-label">
                    <input type="checkbox" id="recordar">
                    Recordar usuario
                </label>
                <a href="#" class="forgot-link" id="forgotLink">¿Olvidaste tu contraseña?</a>
            </div>

            <button type="submit" class="btn-primary">
                🔒 Iniciar sesión
            </button>

            <div class="divider">
                <span>o</span>
            </div>

            <button type="button" class="btn-secondary" id="securityBtn">
                🛡️ Aviso de seguridad
            </button>

            <p class="footer-note">🔒 Tu información está protegida con altos estándares de seguridad.</p>
        </form>
    </div>

    <!-- Modal de recuperar contraseña -->
    <div class="modal-overlay" id="modalOverlay">
        <div class="modal-box">
            <button class="modal-close" id="modalClose">✕</button>

            <div id="stepEmail">
                <div class="modal-icon">🔑</div>
                <h3>Recuperar contraseña</h3>
                <p class="modal-text">Ingresa el correo electrónico registrado para recibir un código.</p>

                <label class="field-label" for="recoveryInput">Correo electrónico</label>
                <div class="input-group">
                    <span class="icon">✉️</span>
                    <input type="email" id="recoveryInput" placeholder="Ingresa tu correo electrónico" autocomplete="email">
                </div>

                <button type="button" class="btn-primary" id="sendRecoveryBtn">Enviar código</button>
                <button type="button" class="btn-secondary" id="backToLoginBtn">Volver a inicio de sesión</button>
            </div>

            <div id="stepSent" style="display: none;">
                <div class="modal-icon">✉️</div>
                <h3>Escribe el código</h3>
                <p class="modal-text">Revisa el correo registrado y escribe el código de 6 dígitos.</p>
                <input type="hidden" id="recoveryUser">
                <label class="field-label" for="recoveryCode">Código</label>
                <div class="input-group">
                    <span class="icon">🔢</span>
                    <input type="text" id="recoveryCode" inputmode="numeric" maxlength="6" placeholder="Código de 6 dígitos">
                </div>
                <button type="button" class="btn-primary" id="verifyCodeBtn">Verificar código</button>
                <div id="passwordStep" style="display: none;" class="password-panel-wrapper">
                    <button type="button" class="btn-primary password-panel-toggle">Cambiar contraseña</button>
                    <div class="password-panel" hidden>
                        <label class="field-label" for="newRecoveryPassword" style="color: #173b57 !important; opacity: 1 !important; font-size: 13px; font-weight: 700;">Nueva contraseña</label>
                        <small style="display: block; color: #173b57 !important; opacity: 1 !important; font-size: 12px; font-weight: 700;">Mínimo 8 caracteres, una mayúscula, una minúscula y un número.</small>
                        <span class="input-group">
                            <span class="icon">🔒</span>
                            <input class="password-strength-input" type="password" id="newRecoveryPassword" minlength="8" pattern="(?=.*[a-z])(?=.*[A-Z])(?=.*\d).{8,}" title="Mínimo 8 caracteres, una mayúscula, una minúscula y un número" placeholder="Mínimo 8 caracteres, una mayúscula y un número" autocomplete="new-password">
                            <span class="password-requirements" aria-live="polite"></span>
                        </span>
                        <button type="button" class="password-visibility-toggle" data-target="newRecoveryPassword">Mostrar contraseña</button>
                        <button type="button" class="btn-primary" id="resetPasswordBtn">Guardar nueva contraseña</button>
                    </div>
                </div>
                <button type="button" class="btn-secondary" id="closeAfterSentBtn">Cancelar</button>
            </div>
        </div>
    </div>

    <!-- Modal de aviso de seguridad -->
    <div class="modal-overlay" id="securityModalOverlay">
        <div class="modal-box">
            <button class="modal-close" id="securityModalClose">✕</button>
            <div class="modal-icon">🛡️</div>
            <h3>Aviso de seguridad</h3>
            <p class="modal-text" style="text-align: left;">
                Banco Nacional nunca te pedirá tu contraseña completa por teléfono, correo o mensaje.<br><br>
                • Verifica siempre que estés en el sitio oficial antes de ingresar tus datos.<br><br>
                • No compartas tus códigos de verificación con nadie, ni siquiera con personal del banco.<br><br>
                • Si sospechas de un fraude, contacta a nuestra línea de atención inmediatamente.
            </p>
            </p>
            <button type="button" class="btn-primary" id="closeSecurityBtn">Entendido</button>
        </div>
    </div>

    <script src="loing.js"></script>
</body>
</html>