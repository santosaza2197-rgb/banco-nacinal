<?php
session_start();
require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/monitoreo.php';

// Verificación de sesión expirada (20 minutos = 1200 segundos).
if (isset($_SESSION['ultima_actividad']) && (time() - $_SESSION['ultima_actividad'] > 1200)) {
    session_destroy();
    header('Location: loing.php?expirada=1');
    exit;
}
$_SESSION['ultima_actividad'] = time();

// El cierre de sesión se procesa antes de enviar cualquier HTML.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cerrar_sesion'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: loing.php');
    exit;
}

// Solo usuarios con sesión pueden llegar aquí.
if (!isset($_SESSION['usuario_id']) || !filter_var($_SESSION['usuario_id'], FILTER_VALIDATE_INT)) {
    header('Location: loing.php');
    exit;
}

$usuario_id = (int) $_SESSION['usuario_id'];

// Confirmar que además de tener sesión, el usuario sea administrador.
$consulta_admin = $conexion->prepare('SELECT nombre, apellido, es_admin FROM usuarios WHERE id = ? LIMIT 1');
$consulta_admin->bind_param('i', $usuario_id);
$consulta_admin->execute();
$admin_actual = $consulta_admin->get_result()->fetch_assoc();
$consulta_admin->close();

if (!$admin_actual || (int) $admin_actual['es_admin'] !== 1) {
    header('Location: principal.php');
    exit;
}

function escapar($valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

// Genera una tarjeta del catálogo para una cuenta: queda "Pendiente de activación"
// y se activa sola 24h después (vía activar_tarjetas.php). Crea requisitos e historial.
function asignar_tarjeta_debito(mysqli $conexion, int $cuenta_id, ?int $tipo_id = null, ?int $admin_id = null, ?int $solicitud_id = null): bool
{
    if ($tipo_id === null) {
        $buscar = $conexion->prepare('SELECT id, categoria FROM tipos_tarjeta WHERE codigo = "debito_clave" LIMIT 1');
        $buscar->execute();
        $defecto = $buscar->get_result()->fetch_assoc();
        $buscar->close();
        if (!$defecto) {
            return false;
        }
        $tipo_id = (int) $defecto['id'];
        $categoria = $defecto['categoria'];
    } else {
        $buscar = $conexion->prepare('SELECT categoria FROM tipos_tarjeta WHERE id = ? LIMIT 1');
        $buscar->bind_param('i', $tipo_id);
        $buscar->execute();
        $fila = $buscar->get_result()->fetch_assoc();
        $buscar->close();
        if (!$fila) {
            return false;
        }
        $categoria = $fila['categoria'];
    }

    for ($intento = 0; $intento < 5; $intento++) {
        $numero_tarjeta = '4' . str_pad((string) random_int(0, 999999999999999), 15, '0', STR_PAD_LEFT);
        $existe = $conexion->prepare('SELECT id FROM tarjetas WHERE numero_tarjeta = ? LIMIT 1');
        $existe->bind_param('s', $numero_tarjeta);
        $existe->execute();
        $duplicada = (bool) $existe->get_result()->fetch_assoc();
        $existe->close();

        if ($duplicada) {
            continue;
        }

        $vencimiento = date('Y-m-d', strtotime('+4 years'));
        $insertar = $conexion->prepare(
            'INSERT INTO tarjetas (cuenta_id, numero_tarjeta, tipo, tipo_id, solicitud_id, activa, estado_activacion, fecha_asignacion, fecha_activacion_programada, asignado_por)
             VALUES (?, ?, ?, ?, ?, 0, "pendiente", NOW(), DATE_ADD(NOW(), INTERVAL 1 DAY), ?)'
        );
        $insertar->bind_param('issiii', $cuenta_id, $numero_tarjeta, $categoria, $tipo_id, $solicitud_id, $admin_id);
        $ok = $insertar->execute();
        $tarjeta_id = (int) $insertar->insert_id;
        $insertar->close();

        if (!$ok) {
            return false;
        }

        $req_q = $conexion->prepare('SELECT id FROM requisitos_tarjeta WHERE tipo_id = ? ORDER BY orden, id');
        $req_q->bind_param('i', $tipo_id);
        $req_q->execute();
        $requisitos = $req_q->get_result()->fetch_all(MYSQLI_ASSOC);
        $req_q->close();
        $copiar = $conexion->prepare('INSERT IGNORE INTO tarjeta_requisitos (tarjeta_id, requisito_id) VALUES (?, ?)');
        foreach ($requisitos as $r) {
            $rid = (int) $r['id'];
            $copiar->bind_param('ii', $tarjeta_id, $rid);
            $copiar->execute();
        }
        $copiar->close();

        $detalle_hist = 'Asignada al crear/asignar cuenta. Activación automática en 24h.';
        $hist = $conexion->prepare(
            'INSERT INTO tarjeta_historial (tarjeta_id, estado_anterior, estado_nuevo, cambiado_por, detalle)
             VALUES (?, NULL, "pendiente", ?, ?)'
        );
        $hist->bind_param('iis', $tarjeta_id, $admin_id, $detalle_hist);
        $hist->execute();
        $hist->close();

        return true;
    }

    return false;
}

$mensaje = '';
$mensaje_tipo = 'ok'; // 'ok' o 'error'
$contrasena_temporal_mostrada = '';

// ---------------------------------------------------------------
// Acción: crear un usuario nuevo (con su primera cuenta opcional).
// ---------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['accion']) && $_POST['accion'] === 'crear_usuario') {
    $nombre = trim($_POST['nombre'] ?? '');
    $apellido = trim($_POST['apellido'] ?? '');
    $usuario = trim($_POST['usuario'] ?? '');
    $cedula = trim($_POST['cedula'] ?? '');
    $correo = trim($_POST['correo'] ?? '');
    $telefono = trim($_POST['telefono'] ?? '');
    $contrasena = trim($_POST['contrasena'] ?? '');
    $tipo_cuenta = trim($_POST['tipo_cuenta'] ?? '');
    $saldo_inicial = trim($_POST['saldo_inicial'] ?? '0');

    if (
        $nombre === '' ||
        $apellido === '' ||
        $usuario === '' ||
        $cedula === '' ||
        !filter_var($correo, FILTER_VALIDATE_EMAIL) ||
        $contrasena === '' ||
        !preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d).{8,}$/', $contrasena)
    ) {
        $mensaje = 'La contraseña debe tener mínimo 8 caracteres, una mayúscula, una minúscula y un número.';
        $mensaje_tipo = 'error';
    } else {
        $hash = password_hash($contrasena, PASSWORD_DEFAULT);
$rol = in_array($_POST['rol'] ?? '', ['cliente', 'admin', 'compliance', 'auditor', 'cajero', 'gerente'], true)
            ? $_POST['rol']
            : 'cliente';
        $debe_cambiar = 0;

        $insertar_usuario = $conexion->prepare(
              'INSERT INTO usuarios (nombre, apellido, usuario, cedula, correo, telefono, contrasena, debe_cambiar_contrasena, es_admin, rol)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?)'
        );
            $insertar_usuario->bind_param('sssssssis', $nombre, $apellido, $usuario, $cedula, $correo, $telefono, $hash, $debe_cambiar, $rol);

        if ($insertar_usuario->execute()) {
            $nuevo_usuario_id = $insertar_usuario->insert_id;
            $insertar_usuario->close();

            if ($tipo_cuenta !== '') {
                $numero_cuenta = 'BN' . str_pad((string) $nuevo_usuario_id, 6, '0', STR_PAD_LEFT) . random_int(100, 999);
                $saldo_valido = is_numeric($saldo_inicial) ? (float) $saldo_inicial : 0.0;

                $insertar_cuenta = $conexion->prepare(
                    'INSERT INTO cuentas (usuario_id, numero_cuenta, tipo_cuenta, saldo, estado, fecha_apertura)
                     VALUES (?, ?, ?, ?, "activa", NOW())'
                );
                $insertar_cuenta->bind_param('issd', $nuevo_usuario_id, $numero_cuenta, $tipo_cuenta, $saldo_valido);
                $insertar_cuenta->execute();
                $nueva_cuenta_id = (int) $insertar_cuenta->insert_id;
                $insertar_cuenta->close();

                // Cada cuenta nueva puede llevar su tarjeta asignada (paso opcional del formulario).
                if ($nueva_cuenta_id > 0) {
                    $tipo_tarjeta_elegido = (int) ($_POST['tipo_tarjeta'] ?? 0);
                    if ($tipo_tarjeta_elegido > 0) {
                        asignar_tarjeta_debito($conexion, $nueva_cuenta_id, $tipo_tarjeta_elegido, $usuario_id, null);
                    }
                }
            }

            registrar_auditoria($conexion, $usuario_id, 'Creó un nuevo usuario', 'usuarios', $nuevo_usuario_id, "Nombre: {$nombre} {$apellido}");
            $mensaje = 'Usuario creado correctamente. Deberá cambiar su contraseña al iniciar sesión.';
            $contrasena_temporal_mostrada = $contrasena;

            // Screening contra la lista local PEP/sanciones.
            if (verificar_lista_pep($conexion, $nuevo_usuario_id, $nombre . ' ' . $apellido)) {
                $mensaje = 'Usuario creado correctamente. Atención: el nombre coincide con la lista PEP/sanciones y se generó una alerta de riesgo alto.';
            }
        } else {
            $mensaje = 'No se pudo crear el usuario (¿la cédula o el correo ya existen?).';
            $mensaje_tipo = 'error';
            $insertar_usuario->close();
        }
    }
}

// ---------------------------------------------------------------
// Acción: bloquear o activar una cuenta.
// ---------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['accion']) && $_POST['accion'] === 'cambiar_estado_cuenta') {
    $cuenta_id = (int) ($_POST['cuenta_id'] ?? 0);
    $nuevo_estado = ($_POST['nuevo_estado'] ?? '') === 'bloqueada' ? 'bloqueada' : 'activa';

    $actualizar = $conexion->prepare('UPDATE cuentas SET estado = ? WHERE id = ?');
    $actualizar->bind_param('si', $nuevo_estado, $cuenta_id);
    $actualizar->execute();
    $actualizar->close();

    registrar_auditoria($conexion, $usuario_id, 'Cambió el estado de una cuenta', 'cuentas', $cuenta_id, "Nuevo estado: {$nuevo_estado}");
    $mensaje = $nuevo_estado === 'bloqueada' ? 'Cuenta bloqueada.' : 'Cuenta activada de nuevo.';
}

// ---------------------------------------------------------------
// Acción: ajustar el saldo de una cuenta manualmente.
// ---------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['accion']) && $_POST['accion'] === 'ajustar_saldo') {
    $cuenta_id = (int) ($_POST['cuenta_id'] ?? 0);
    $nuevo_saldo = $_POST['nuevo_saldo'] ?? '';

    if (!is_numeric($nuevo_saldo)) {
        $mensaje = 'El saldo ingresado no es válido.';
        $mensaje_tipo = 'error';
    } else {
        $nuevo_saldo = round((float) $nuevo_saldo, 2);

        $consulta_saldo = $conexion->prepare('SELECT saldo FROM cuentas WHERE id = ? LIMIT 1');
        $consulta_saldo->bind_param('i', $cuenta_id);
        $consulta_saldo->execute();
        $cuenta_actual = $consulta_saldo->get_result()->fetch_assoc();
        $consulta_saldo->close();

        if ($cuenta_actual) {
            $saldo_anterior = (float) $cuenta_actual['saldo'];
            $diferencia = round($nuevo_saldo - $saldo_anterior, 2);

            $actualizar_saldo = $conexion->prepare('UPDATE cuentas SET saldo = ? WHERE id = ?');
            $actualizar_saldo->bind_param('di', $nuevo_saldo, $cuenta_id);
            $actualizar_saldo->execute();
            $actualizar_saldo->close();

            if ($diferencia !== 0.0) {
                $tipo_movimiento = $diferencia > 0 ? 'deposito' : 'retiro';
                $monto_movimiento = abs($diferencia);
                $descripcion = 'Ajuste manual del administrador';

                $insertar_transaccion = $conexion->prepare(
                    'INSERT INTO transacciones (cuenta_id, tipo, monto, descripcion, fecha) VALUES (?, ?, ?, ?, NOW())'
                );
                $insertar_transaccion->bind_param('isds', $cuenta_id, $tipo_movimiento, $monto_movimiento, $descripcion);
                $insertar_transaccion->execute();
                $insertar_transaccion->close();
            }

            registrar_auditoria($conexion, $usuario_id, 'Ajustó el saldo de una cuenta', 'cuentas', $cuenta_id, "De $" . number_format($saldo_anterior, 2) . " a $" . number_format($nuevo_saldo, 2));
            $mensaje = 'Saldo actualizado correctamente.';
        } else {
            $mensaje = 'No se encontró la cuenta indicada.';
            $mensaje_tipo = 'error';
        }
    }
}

// ---------------------------------------------------------------
// Acción: asignar una tarjeta débito a una cuenta que aún no tiene.
// ---------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['accion']) && $_POST['accion'] === 'asignar_tarjeta') {
    $cuenta_id = (int) ($_POST['cuenta_id'] ?? 0);

    $verificar = $conexion->prepare('SELECT id FROM tarjetas WHERE cuenta_id = ? LIMIT 1');
    $verificar->bind_param('i', $cuenta_id);
    $verificar->execute();
    $ya_tiene = (bool) $verificar->get_result()->fetch_assoc();
    $verificar->close();

    if ($cuenta_id <= 0) {
        $mensaje = 'La cuenta indicada no es válida.';
        $mensaje_tipo = 'error';
    } elseif ($ya_tiene) {
        $mensaje = 'Esa cuenta ya tiene una tarjeta asignada.';
        $mensaje_tipo = 'error';
    } elseif (asignar_tarjeta_debito($conexion, $cuenta_id)) {
        registrar_auditoria($conexion, $usuario_id, 'Asignó una tarjeta débito', 'tarjetas', $cuenta_id, "Cuenta ID: {$cuenta_id}");
        $mensaje = 'Tarjeta débito asignada correctamente.';
    } else {
        $mensaje = 'No se pudo asignar la tarjeta. Inténtalo nuevamente.';
        $mensaje_tipo = 'error';
    }
}

// ---------------------------------------------------------------
// Cargar todos los usuarios con sus cuentas para la tabla principal.
// ---------------------------------------------------------------
$usuarios = [];
$resultado_usuarios = $conexion->query(
    'SELECT id, nombre, apellido, usuario, cedula, correo, telefono, es_admin FROM usuarios ORDER BY id DESC'
);
while ($fila_usuario = $resultado_usuarios->fetch_assoc()) {
    $fila_usuario['cuentas'] = [];
    $usuarios[(int) $fila_usuario['id']] = $fila_usuario;
}

$resultado_cuentas = $conexion->query(
    'SELECT id, usuario_id, numero_cuenta, tipo_cuenta, saldo, estado FROM cuentas ORDER BY usuario_id, id'
);
while ($fila_cuenta = $resultado_cuentas->fetch_assoc()) {
    $uid = (int) $fila_cuenta['usuario_id'];
    if (isset($usuarios[$uid])) {
        $usuarios[$uid]['cuentas'][] = $fila_cuenta;
    }
}

$total_usuarios = count($usuarios);
$total_cuentas_bloqueadas = 0;
$saldo_total_banco = 0.0;

// Catálogo de tipos de tarjeta para el paso opcional "Asignar tarjeta" al crear cuenta.
$tipos_tarjeta = [];
$resultado_tipos = $conexion->query('SELECT id, nombre, categoria FROM tipos_tarjeta ORDER BY categoria, nombre');
while ($resultado_tipos && ($fila_tipo = $resultado_tipos->fetch_assoc())) {
    $tipos_tarjeta[] = $fila_tipo;
}

// Mapa de cuentas que ya tienen tarjeta (para mostrar el botón de asignar solo donde falta).
$cuentas_con_tarjeta = [];
$resultado_tarjetas = $conexion->query('SELECT DISTINCT cuenta_id FROM tarjetas');
while ($resultado_tarjetas && ($fila_tarjeta = $resultado_tarjetas->fetch_assoc())) {
    $cuentas_con_tarjeta[(int) $fila_tarjeta['cuenta_id']] = true;
}
foreach ($usuarios as $u) {
    foreach ($u['cuentas'] as $c) {
        $saldo_total_banco += (float) $c['saldo'];
        if ($c['estado'] === 'bloqueada') {
            $total_cuentas_bloqueadas++;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Panel de administrador | Banco Nacional de Changuinola</title>
    <link rel="stylesheet" href="principal.css">
    <link rel="stylesheet" href="admin.css">
    <script src="admin.js" defer></script></head>
<body>
    <div class="aplicacion">
        <aside class="barra-lateral" aria-label="Navegación de administrador">
            <a class="marca" href="admistrador.php" aria-label="Ir al panel de administrador">
                <span class="marca-simbolo">BN</span>
                <span><strong>Banco Nacional</strong><small>Panel admin</small></span>
            </a>
            <div class="perfil-lateral">
                <div class="perfil-avatar"><?= escapar(strtoupper(substr($admin_actual['nombre'], 0, 1) . substr($admin_actual['apellido'], 0, 1))) ?><span class="perfil-online"></span></div>
                <div class="perfil-datos">
                    <strong><?= escapar($admin_actual['nombre'] . ' ' . $admin_actual['apellido']) ?></strong>
                    <span>Administrador</span>
                </div>
            </div>
            <nav class="navegacion">
                <a class="nav-enlace activo" href="admistrador.php">Usuarios y cuentas</a>
                <a class="nav-enlace" href="admin_equipo.php">Equipo y solicitudes</a>
                <a class="nav-enlace" href="admin_tarjetas.php">Tarjetas</a>
                <a class="nav-enlace" href="usuarios_admin.php">Gestionar usuarios</a>
                <a class="nav-enlace" href="admin_prestamos.php">Préstamos</a>
                <a class="nav-enlace" href="compliance.php">Cumplimiento (AML/CFT)</a>
                <a class="nav-enlace" href="admin_tickets.php">Tickets de soporte</a>
            </nav>
            <form class="formulario-salida" method="POST" action="admistrador.php">
                <button class="salir-lateral" type="submit" name="cerrar_sesion" value="1">Cerrar sesión</button>
            </form>
        </aside>

        <div class="contenido-app">
            <div class="contenedor">
                <section class="bienvenida reveal" style="min-height:auto; padding:26px 30px;">
                    <div class="bienvenida-contenido">
                        <p class="etiqueta">Control interno</p>
                        <h1 style="font-size:1.8rem;">Panel de administrador</h1>
                        <p>Gestiona usuarios, cuentas y saldos del banco.</p>
                    </div>
                </section>

                <?php if ($mensaje): ?>
                    <p class="admin-mensaje admin-mensaje-<?= $mensaje_tipo === 'error' ? 'error' : 'ok' ?>"><?= escapar($mensaje) ?></p>
                <?php endif; ?>

                <?php if ($contrasena_temporal_mostrada !== ''): ?>
                    <p class="admin-mensaje admin-mensaje-ok"><strong>Contraseña creada:</strong> <code><?= escapar($contrasena_temporal_mostrada) ?></code><br><small>Entrégasela al usuario de forma segura. No se guarda visible en la base de datos.</small></p>
                <?php endif; ?>

                <section class="admin-resumen reveal">
                    <div class="admin-tarjeta-resumen"><span>Usuarios registrados</span><strong><?= $total_usuarios ?></strong></div>
                    <div class="admin-tarjeta-resumen"><span>Cuentas bloqueadas</span><strong><?= $total_cuentas_bloqueadas ?></strong></div>
                    <div class="admin-tarjeta-resumen"><span>Saldo total en el banco</span><strong>$<?= number_format($saldo_total_banco, 2, '.', ',') ?></strong></div>
                </section>

                <section class="seccion-panel reveal admin-seccion">
                    <div class="encabezado-seccion">
                        <div><p class="etiqueta">Acción rápida</p><h2>Crear nuevo usuario</h2></div>
                    </div>
                    <form method="POST" action="admistrador.php" class="admin-form-crear">
                        <input type="hidden" name="accion" value="crear_usuario">
                        <div class="admin-form-fila">
                            <label>Nombre<input type="text" name="nombre" required></label>
                            <label>Apellido<input type="text" name="apellido" required></label>
                        </div>
                        <div class="admin-form-fila">
                            <label>Usuario<input type="text" name="usuario" required autocomplete="username"></label>
                            <label>Cédula<input type="text" name="cedula" required></label>
                            <label>Teléfono<input type="text" name="telefono"></label>
                        </div>
                        <div class="admin-form-fila">
                            <label>Correo<input type="email" name="correo" required autocomplete="email"></label>
                            <div class="password-panel-wrapper">
                                <button type="button" class="btn-secondary password-panel-toggle">Cambiar contraseña</button>
                                <div class="password-panel" hidden>
                                    <label>Nueva contraseña<input class="password-strength-input" id="contrasena-nuevo" type="password" name="contrasena" minlength="8" pattern="(?=.*[a-z])(?=.*[A-Z])(?=.*\d).{8,}" title="Mínimo 8 caracteres, una mayúscula, una minúscula y un número" autocomplete="new-password" required><button type="button" class="password-visibility-toggle" data-target="contrasena-nuevo">Mostrar contraseña</button><small>Mínimo 8 caracteres, una mayúscula, una minúscula y un número.</small><span class="password-requirements" aria-live="polite"></span></label>
                                </div>
                            </div>
                        </div>
                        <div class="admin-form-fila">
<label>Tipo de cuenta inicial
                                    <select name="tipo_cuenta">
                                        <option value="">No crear cuenta todavía</option>
                                        <option value="Ahorro">Ahorro</option>
                                        <option value="Corriente">Corriente</option>
                                    </select>
                                </label>
                                <label>Rol
                                    <select name="rol">
                                        <option value="cliente">Cliente</option>
                                        <option value="cajero">Cajero</option>
                                        <option value="gerente">Gerente</option>
                                        <option value="admin">Administrador</option>
                                    </select>
                                </label>
                            <label>Saldo inicial<input type="text" name="saldo_inicial" value="0.00"></label>
                            <label>Asignar tarjeta (opcional)
                                <select name="tipo_tarjeta">
                                    <option value="0">Sin tarjeta por ahora</option>
                                    <?php foreach ($tipos_tarjeta as $tt): ?>
                                    <option value="<?= (int) $tt['id'] ?>"><?= escapar($tt['nombre']) ?> (<?= escapar($tt['categoria']) ?>)</option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                        </div>
                        <button class="btn-primary" type="submit" style="margin-top:10px;">Crear usuario</button>
                    </form>
                </section>

                <section class="seccion-panel reveal admin-seccion">
                    <div class="encabezado-seccion">
                        <div><p class="etiqueta">Base de clientes</p><h2>Usuarios y sus cuentas</h2></div>
                        <input id="buscar-usuarios" type="search" placeholder="Buscar por nombre, correo o cédula" style="padding:8px 12px; border:1px solid var(--linea); border-radius:6px; font:inherit;">
                    </div>

                    <?php foreach ($usuarios as $u): ?>
                        <article class="admin-usuario-card" id="cliente-<?= (int) $u['id'] ?>">
                            <div class="admin-usuario-cabecera">
                                <div>
                                    <strong><?= escapar($u['nombre'] . ' ' . $u['apellido']) ?></strong>
                                    <span><?= escapar($u['correo']) ?> · Cédula: <?= escapar($u['cedula']) ?></span>
                                </div>
                                <div class="admin-usuario-acciones">
                                    <a class="admin-ver-cuentas" href="#cliente-<?= (int) $u['id'] ?>">Abrir cuentas</a>
                                    <?php if ((int) $u['es_admin'] === 1): ?><span class="admin-chip">Administrador</span><?php endif; ?>
                                </div>
                            </div>

                            <?php if ($u['cuentas']): ?>
                                <div class="admin-tabla-cuentas">
                                    <?php foreach ($u['cuentas'] as $c): ?>
                                        <div class="admin-fila-cuenta">
                                            <div>
                                                <strong><?= escapar($c['tipo_cuenta']) ?></strong>
                                                <span>N.º <?= escapar($c['numero_cuenta']) ?></span>
                                            </div>
                                            <span class="admin-saldo">$<?= number_format((float) $c['saldo'], 2, '.', ',') ?></span>
                                            <span class="admin-estado admin-estado-<?= $c['estado'] === 'activa' ? 'activa' : 'bloqueada' ?>"><?= $c['estado'] === 'activa' ? 'Activa' : 'Bloqueada' ?></span>

                                            <form method="POST" action="admistrador.php" class="admin-accion-inline">
                                                <input type="hidden" name="accion" value="cambiar_estado_cuenta">
                                                <input type="hidden" name="cuenta_id" value="<?= (int) $c['id'] ?>">
                                                <input type="hidden" name="nuevo_estado" value="<?= $c['estado'] === 'activa' ? 'bloqueada' : 'activa' ?>">
                                                <button class="btn-secondary" type="submit"><?= $c['estado'] === 'activa' ? 'Bloquear' : 'Activar' ?></button>
                                            </form>

                                            <form method="POST" action="admistrador.php" class="admin-accion-inline">
                                                <input type="hidden" name="accion" value="ajustar_saldo">
                                                <input type="hidden" name="cuenta_id" value="<?= (int) $c['id'] ?>">
                                                <input type="text" name="nuevo_saldo" placeholder="Nuevo saldo" required>
                                                <button class="btn-secondary" type="submit">Ajustar</button>
                                            </form>

                                            <?php if (!isset($cuentas_con_tarjeta[(int) $c['id']])): ?>
                                            <form method="POST" action="admistrador.php" class="admin-accion-inline">
                                                <input type="hidden" name="accion" value="asignar_tarjeta">
                                                <input type="hidden" name="cuenta_id" value="<?= (int) $c['id'] ?>">
                                                <button class="btn-secondary" type="submit">Asignar tarjeta</button>
                                            </form>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <p class="mensaje-vacio">Este usuario no tiene cuentas todavía.</p>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </section>
            </div>
        </div>
    </div>
</body>
</html>