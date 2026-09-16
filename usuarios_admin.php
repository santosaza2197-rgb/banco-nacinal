<?php
session_start();
require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/monitoreo.php';
require_once __DIR__ . '/tarjeta_card.php';

// Verificación de sesión expirada (20 minutos = 1200 segundos).
if (isset($_SESSION['ultima_actividad']) && (time() - $_SESSION['ultima_actividad'] > 1200)) {
    session_destroy();
    header('Location: loing.php?expirada=1');
    exit;
}
$_SESSION['ultima_actividad'] = time();

if (!isset($_SESSION['usuario_id']) || !filter_var($_SESSION['usuario_id'], FILTER_VALIDATE_INT)) {
    header('Location: loing.php');
    exit;
}

$usuario_admin_id = (int) $_SESSION['usuario_id'];
$consulta_admin = $conexion->prepare('SELECT nombre, apellido, es_admin FROM usuarios WHERE id = ? LIMIT 1');
$consulta_admin->bind_param('i', $usuario_admin_id);
$consulta_admin->execute();
$admin_actual = $consulta_admin->get_result()->fetch_assoc();
$consulta_admin->close();

if (!$admin_actual || (int) $admin_actual['es_admin'] !== 1) {
    header('Location: principal.php');
    exit;
}

function escapar_usuario($valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

$mensaje = '';
$mensaje_tipo = 'ok';
$contrasena_temporal_mostrada = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = $_POST['accion'] ?? '';
    $usuario_id = (int) ($_POST['usuario_id'] ?? 0);

    if ($accion === 'editar_usuario') {
        $nombre = trim($_POST['nombre'] ?? '');
        $apellido = trim($_POST['apellido'] ?? '');
        $usuario = trim($_POST['usuario'] ?? '');
        $cedula = trim($_POST['cedula'] ?? '');
        $correo = trim($_POST['correo'] ?? '');
        $telefono = trim($_POST['telefono'] ?? '');
        $rol = in_array($_POST['rol'] ?? '', ['cliente', 'admin', 'compliance', 'auditor', 'cajero', 'gerente'], true)
            ? $_POST['rol']
            : 'cliente';
        $es_admin = isset($_POST['es_admin']) ? 1 : 0;

        if ($usuario_id === $usuario_admin_id) {
            $es_admin = 1;
            $rol = 'admin';
        }

        if ($nombre === '' || $apellido === '' || $usuario === '' || $cedula === '' || !filter_var($correo, FILTER_VALIDATE_EMAIL)) {
            $mensaje = 'Completa los datos obligatorios con valores válidos.';
            $mensaje_tipo = 'error';
        } else {
            $actualizar = $conexion->prepare(
                'UPDATE usuarios SET nombre = ?, apellido = ?, usuario = ?, cedula = ?, correo = ?, telefono = ?, rol = ?, es_admin = ? WHERE id = ?'
            );
            $actualizar->bind_param('sssssssii', $nombre, $apellido, $usuario, $cedula, $correo, $telefono, $rol, $es_admin, $usuario_id);
            if ($actualizar->execute()) {
                registrar_auditoria($conexion, $usuario_admin_id, 'Modificó datos de usuario', 'usuarios', $usuario_id, "Usuario: {$correo}");
                $mensaje = 'Datos del usuario actualizados.';

                // Screening contra la lista local PEP/sanciones con el nombre actualizado.
                if (verificar_lista_pep($conexion, $usuario_id, $nombre . ' ' . $apellido)) {
                    $mensaje .= ' Atención: el nombre coincide con la lista PEP/sanciones y se generó una alerta de riesgo alto.';
                }
            } else {
                $mensaje = 'No se pudieron actualizar los datos. Verifica que la cédula o el correo no estén repetidos.';
                $mensaje_tipo = 'error';
            }
            $actualizar->close();
        }
    }

    if ($accion === 'cambiar_contrasena') {
        $nueva_contrasena = $_POST['nueva_contrasena'] ?? '';

        if ($usuario_id <= 0 || !preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d).{8,}$/', $nueva_contrasena)) {
            $mensaje = 'La contraseña debe tener mínimo 8 caracteres, una mayúscula, una minúscula y un número.';
            $mensaje_tipo = 'error';
        } else {
            $hash = password_hash($nueva_contrasena, PASSWORD_DEFAULT);
            $actualizar = $conexion->prepare('UPDATE usuarios SET contrasena = ?, debe_cambiar_contrasena = 0 WHERE id = ?');
            $actualizar->bind_param('si', $hash, $usuario_id);
            if ($actualizar->execute()) {
                $verificar = $conexion->prepare('SELECT correo, contrasena FROM usuarios WHERE id = ? LIMIT 1');
                $verificar->bind_param('i', $usuario_id);
                $verificar->execute();
                $usuario_verificado = $verificar->get_result()->fetch_assoc();
                $verificar->close();

                if ($usuario_verificado && password_verify($nueva_contrasena, $usuario_verificado['contrasena'])) {
                    registrar_auditoria($conexion, $usuario_admin_id, 'Cambió la contraseña de usuario', 'usuarios', $usuario_id, 'Se estableció una nueva contraseña permanente.');
                    $mensaje = 'Contraseña guardada y validada. Inicia sesión con ' . $usuario_verificado['correo'] . ' y la nueva contraseña.';
                    $contrasena_temporal_mostrada = $nueva_contrasena;
                } else {
                    $mensaje = 'La contraseña no pudo validarse después de guardarla.';
                    $mensaje_tipo = 'error';
                }
            } else {
                $mensaje = 'No se pudo cambiar la contraseña.';
                $mensaje_tipo = 'error';
            }
            $actualizar->close();
        }
    }
}

$usuarios = [];
$resultado = $conexion->query(
    'SELECT id, nombre, apellido, usuario, cedula, correo, telefono, es_admin, rol, debe_cambiar_contrasena
    FROM usuarios ORDER BY es_admin DESC, id DESC'
);
while ($usuario = $resultado->fetch_assoc()) {
    $usuarios[] = $usuario;
}

// Tarjetas por cliente con tipo, cuenta, requisitos y activación (misma card del cliente).
$tarjetas_por_usuario = [];
$ids_clientes = array_column(array_filter($usuarios, fn($u) => (int) $u['es_admin'] !== 1), 'id');
if ($ids_clientes) {
    $lista_ids = implode(',', array_map('intval', $ids_clientes));
    $r_tj = $conexion->query(
        'SELECT t.id, t.numero_tarjeta, t.tipo, t.fecha_vencimiento, t.activa,
                t.estado_activacion, t.fecha_asignacion, t.fecha_activacion_programada, t.fecha_activacion,
                tp.nombre AS tipo_nombre, c.numero_cuenta, c.usuario_id
         FROM tarjetas AS t
         INNER JOIN cuentas AS c ON c.id = t.cuenta_id
         LEFT JOIN tipos_tarjeta AS tp ON tp.id = t.tipo_id
         WHERE c.usuario_id IN (' . $lista_ids . ')
         ORDER BY t.id DESC'
    );
    while ($r_tj && ($tj = $r_tj->fetch_assoc())) {
        $tarjetas_por_usuario[(int) $tj['usuario_id']][] = $tj;
    }

    foreach ($tarjetas_por_usuario as $uid => $lista) {
        foreach ($lista as $k => $tj) {
            $tid = (int) $tj['id'];
            $q_rq = $conexion->prepare(
                'SELECT r.nombre, tr.cumplido
                 FROM tarjeta_requisitos AS tr
                 INNER JOIN requisitos_tarjeta AS r ON r.id = tr.requisito_id
                 WHERE tr.tarjeta_id = ? ORDER BY r.orden, r.id'
            );
            $q_rq->bind_param('i', $tid);
            $q_rq->execute();
            $tarjetas_por_usuario[$uid][$k]['requisitos'] = $q_rq->get_result()->fetch_all(MYSQLI_ASSOC);
            $q_rq->close();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Usuarios | Panel de administrador</title>
    <link rel="stylesheet" href="principal.css">
    <link rel="stylesheet" href="admin.css">
    <script src="admin.js" defer></script>
</head>
<body>
    <div class="aplicacion">
        <aside class="barra-lateral" aria-label="Navegación de administrador">
            <a class="marca" href="admistrador.php" aria-label="Ir al panel de administrador">
                <span class="marca-simbolo">BN</span>
                <span><strong>Banco Nacional</strong><small>Panel admin</small></span>
            </a>
            <div class="perfil-lateral">
                <div class="perfil-avatar"><?= escapar_usuario(strtoupper(substr($admin_actual['nombre'], 0, 1) . substr($admin_actual['apellido'], 0, 1))) ?></div>
                <div class="perfil-datos">
                    <strong><?= escapar_usuario($admin_actual['nombre'] . ' ' . $admin_actual['apellido']) ?></strong>
                    <span>Administrador</span>
                </div>
            </div>
            <nav class="navegacion">
                <a class="nav-enlace" href="admistrador.php">Usuarios y cuentas</a>
                <a class="nav-enlace activo" href="usuarios_admin.php">Gestionar usuarios</a>
            </nav>
            <form class="formulario-salida" method="POST" action="admistrador.php">
                <button class="salir-lateral" type="submit" name="cerrar_sesion" value="1">Cerrar sesión</button>
            </form>
        </aside>

        <div class="contenido-app">
            <div class="contenedor">
                <section class="bienvenida reveal" style="min-height:auto; padding:26px 30px;">
                    <div class="bienvenida-contenido">
                        <p class="etiqueta">Administración</p>
                        <h1 style="font-size:1.8rem;">Gestionar usuarios</h1>
                        <p>Modifica los datos y establece nuevas contraseñas permanentes.</p>
                    </div>
                </section>

                <?php if ($mensaje): ?>
                    <p class="admin-mensaje admin-mensaje-<?= $mensaje_tipo === 'error' ? 'error' : 'ok' ?>"><?= escapar_usuario($mensaje) ?></p>
                <?php endif; ?>

                <?php if ($contrasena_temporal_mostrada !== ''): ?>
                    <p class="admin-mensaje admin-mensaje-ok"><strong>Nueva contraseña:</strong> <code><?= escapar_usuario($contrasena_temporal_mostrada) ?></code><br><small>Guárdala ahora. Se almacenó cifrada y permanecerá activa hasta que vuelvas a cambiarla.</small></p>
                <?php endif; ?>

                <section class="seccion-panel reveal admin-seccion">
                    <div class="encabezado-seccion">
                        <div><p class="etiqueta">Base de usuarios</p><h2><?= count($usuarios) ?> usuarios registrados</h2></div>
                    </div>

                    <div class="admin-usuarios-lista" id="lista-usuarios-admin">
                        <?php $grupo_actual = null; ?>
                        <?php foreach ($usuarios as $usuario): ?>
                            <?php $grupo = (int) $usuario['es_admin'] === 1 ? 'Administradores' : 'Clientes'; ?>
                            <?php if ($grupo !== $grupo_actual): ?>
                                <?php if ($grupo_actual !== null): ?></div></div></details><?php endif; ?>
                                <details class="admin-grupo-usuarios" data-grupo="<?= strtolower($grupo) ?>">
                                    <summary><?= $grupo ?></summary>
                                    <div class="admin-grupo-contenido">
                                        <input class="admin-buscador admin-buscador-grupo" type="search" placeholder="Buscar en <?= strtolower($grupo) ?>" aria-label="Buscar en <?= strtolower($grupo) ?>">
                                        <div class="admin-usuarios-lista">
                            <?php $grupo_actual = $grupo; endif; ?>
                            <article class="admin-usuario-gestion" data-busqueda="<?= escapar_usuario($usuario['nombre'] . ' ' . $usuario['apellido'] . ' ' . $usuario['usuario'] . ' ' . $usuario['correo'] . ' ' . $usuario['cedula']) ?>">
                                <div class="admin-usuario-gestion-cabecera">
                                    <div>
                                        <strong><?= escapar_usuario($usuario['nombre'] . ' ' . $usuario['apellido']) ?></strong>
                                        <span><?= escapar_usuario($usuario['correo']) ?> · <?= escapar_usuario($usuario['rol']) ?></span>
                                    </div>
                                    <?php if ((int) $usuario['es_admin'] === 1): ?><span class="admin-chip">Administrador</span><?php endif; ?>
                                </div>

                                <form method="POST" action="usuarios_admin.php" class="admin-form-gestion">
                                    <input type="hidden" name="accion" value="editar_usuario">
                                    <input type="hidden" name="usuario_id" value="<?= (int) $usuario['id'] ?>">
                                    <label>Nombre<input type="text" name="nombre" value="<?= escapar_usuario($usuario['nombre']) ?>" required></label>
                                    <label>Apellido<input type="text" name="apellido" value="<?= escapar_usuario($usuario['apellido']) ?>" required></label>
                                    <label>Usuario<input type="text" name="usuario" value="<?= escapar_usuario($usuario['usuario']) ?>" required autocomplete="username"></label>
                                    <label>Cédula<input type="text" name="cedula" value="<?= escapar_usuario($usuario['cedula']) ?>" required></label>
                                    <label>Correo<input type="email" name="correo" value="<?= escapar_usuario($usuario['correo']) ?>" required></label>
                                    <label>Teléfono<input type="text" name="telefono" value="<?= escapar_usuario($usuario['telefono']) ?>"></label>
                                    <label>Rol<select name="rol">
                                        <?php foreach (['cliente', 'admin', 'compliance', 'auditor', 'cajero', 'gerente'] as $rol): ?>
                                            <option value="<?= $rol ?>" <?= $usuario['rol'] === $rol ? 'selected' : '' ?>><?= ucfirst($rol) ?></option>
                                        <?php endforeach; ?>
                                    </select></label>
                                    <label class="admin-checkbox"><input type="checkbox" name="es_admin" value="1" <?= (int) $usuario['es_admin'] === 1 ? 'checked' : '' ?>> Acceso administrativo</label>
                                    <button class="btn-secondary" type="submit">Guardar datos</button>
                                </form>

                                <form method="POST" action="usuarios_admin.php" class="admin-form-contrasena">
                                    <input type="hidden" name="accion" value="cambiar_contrasena">
                                    <input type="hidden" name="usuario_id" value="<?= (int) $usuario['id'] ?>">
                                    <div class="password-panel-wrapper">
                                        <button type="button" class="btn-secondary password-panel-toggle">Cambiar contraseña</button>
                                        <div class="password-panel" hidden>
                                            <label>Nueva contraseña<input class="password-strength-input" id="nueva-contrasena-<?= (int) $usuario['id'] ?>" type="password" name="nueva_contrasena" minlength="8" pattern="(?=.*[a-z])(?=.*[A-Z])(?=.*\d).{8,}" title="Mínimo 8 caracteres, una mayúscula, una minúscula y un número" autocomplete="new-password" required><button type="button" class="password-visibility-toggle" data-target="nueva-contrasena-<?= (int) $usuario['id'] ?>">Mostrar contraseña</button><small>Mínimo 8 caracteres, una mayúscula, una minúscula y un número.</small><span class="password-requirements" aria-live="polite"></span></label>
                                            <button class="btn-secondary" type="submit">Guardar nueva contraseña</button>
                                        </div>
                                    </div>
                                    <label class="admin-checkbox"><input type="checkbox" data-mostrar-contrasena="nueva-contrasena-<?= (int) $usuario['id'] ?>"> Mostrar nueva contraseña</label>
                                    <?php if ((int) $usuario['debe_cambiar_contrasena'] === 1): ?><small>Debe cambiarla al iniciar sesión.</small><?php endif; ?>
                                </form>
                                <small class="admin-nota-contrasena">La contraseña actual no se puede mostrar porque está cifrada. Aquí puedes establecer una nueva.</small>
                                <?php if ((int) $usuario['es_admin'] !== 1): ?>
                                <div style="margin-top:14px;">
                                    <div><strong>Tarjetas del cliente</strong></div>
                                    <div class="tarjetas-lista" style="margin-top:8px;">
                                        <?php $tjs = $tarjetas_por_usuario[(int) $usuario['id']] ?? []; ?>
                                        <?php if ($tjs): ?>
                                            <?php foreach ($tjs as $tj): ?>
                                                <?= tarjeta_card_html($tj) ?>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <?= tarjeta_vacia_html('admin_tarjetas.php?q=' . urlencode($usuario['cedula']), 'Asignar tarjeta') ?>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <?php endif; ?>
                            </article>
                        <?php endforeach; ?>
                        <?php if ($grupo_actual !== null): ?></div></div></details><?php endif; ?>
                        <?php if ($grupo_actual === 'Administradores'): ?>
                            <details class="admin-grupo-usuarios" data-grupo="clientes">
                                <summary>Clientes</summary>
                                <div class="admin-grupo-contenido">
                                    <input class="admin-buscador admin-buscador-grupo" type="search" placeholder="Buscar en clientes" aria-label="Buscar en clientes">
                                    <p class="mensaje-vacio">Todavía no hay usuarios registrados como clientes.</p>
                                </div>
                            </details>
                        <?php endif; ?>
                    </div>
                </section>
            </div>
        </div>
    </div>
</body>
<script>
document.querySelectorAll('[data-mostrar-contrasena]').forEach((control) => {
    control.addEventListener('change', () => {
        const campo = document.getElementById(control.dataset.mostrarContrasena);
        campo.type = control.checked ? 'text' : 'password';
    });
});
</script>
</html>
