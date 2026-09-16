<?php
session_start();
require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/monitoreo.php';
require_once __DIR__ . '/activar_tarjetas.php';

if (isset($_SESSION['ultima_actividad']) && (time() - $_SESSION['ultima_actividad'] > 1200)) {
    session_destroy();
    header('Location: loing.php?expirada=1');
    exit;
}
$_SESSION['ultima_actividad'] = time();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cerrar_sesion'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: loing.php');
    exit;
}

if (!isset($_SESSION['usuario_id']) || !filter_var($_SESSION['usuario_id'], FILTER_VALIDATE_INT)) {
    header('Location: loing.php');
    exit;
}

$admin_id = (int) $_SESSION['usuario_id'];
$consulta_admin = $conexion->prepare('SELECT nombre, apellido, es_admin, rol FROM usuarios WHERE id = ? LIMIT 1');
$consulta_admin->bind_param('i', $admin_id);
$consulta_admin->execute();
$admin_actual = $consulta_admin->get_result()->fetch_assoc();
$consulta_admin->close();

$es_admin = $admin_actual && (int) $admin_actual['es_admin'] === 1;
$es_gerente = $admin_actual && ($admin_actual['rol'] ?? '') === 'gerente';
if (!$admin_actual || (!$es_admin && !$es_gerente)) {
    header('Location: principal.php');
    exit;
}
$rol_vista = $es_admin ? 'Administrador' : 'Gerente de sucursal';
$volver_href = $es_admin ? 'admistrador.php' : 'gerente.php';

function escapar($valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

// Activación diferida: las vencidas se activan al cargar esta página (además del job programado).
activar_tarjetas_pendientes($conexion, null);

$mensaje = '';
$mensaje_tipo = 'ok';

function generar_numero_tarjeta(mysqli $conexion): ?string
{
    for ($i = 0; $i < 5; $i++) {
        $numero = '4' . str_pad((string) random_int(0, 999999999999999), 15, '0', STR_PAD_LEFT);
        $existe = $conexion->prepare('SELECT id FROM tarjetas WHERE numero_tarjeta = ? LIMIT 1');
        $existe->bind_param('s', $numero);
        $existe->execute();
        $dup = (bool) $existe->get_result()->fetch_assoc();
        $existe->close();
        if (!$dup) {
            return $numero;
        }
    }

    return null;
}

// Crea la tarjeta en estado pendiente + requisitos + historial. Devuelve el id o 0.
// Valida que el cliente no tenga otra tarjeta del mismo tipo activa.
function asignar_tarjeta(
    mysqli $conexion,
    int $admin_id,
    int $cliente_id,
    ?int $cuenta_id,
    int $tipo_id,
    ?int $solicitud_id,
    string &$error
): int {
    $error = '';

    $tipo_q = $conexion->prepare('SELECT id, codigo, nombre, categoria, requiere_cuenta FROM tipos_tarjeta WHERE id = ? LIMIT 1');
    $tipo_q->bind_param('i', $tipo_id);
    $tipo_q->execute();
    $tipo = $tipo_q->get_result()->fetch_assoc();
    $tipo_q->close();
    if (!$tipo) {
        $error = 'El tipo de tarjeta no es válido.';
        return 0;
    }

    if ((int) $tipo['requiere_cuenta'] === 1) {
        if (!$cuenta_id) {
            $error = 'Este tipo de tarjeta requiere una cuenta asociada.';
            return 0;
        }
        $cuenta_q = $conexion->prepare('SELECT id, estado FROM cuentas WHERE id = ? AND usuario_id = ? LIMIT 1');
        $cuenta_q->bind_param('ii', $cuenta_id, $cliente_id);
        $cuenta_q->execute();
        $cuenta = $cuenta_q->get_result()->fetch_assoc();
        $cuenta_q->close();
        if (!$cuenta) {
            $error = 'La cuenta no pertenece al cliente.';
            return 0;
        }
        if ($cuenta['estado'] !== 'activa') {
            $error = 'La cuenta del cliente está bloqueada.';
            return 0;
        }
    } else {
        $cuenta_id = null;
    }

    // No duplicar el mismo tipo activo para el cliente.
    $dup_q = $conexion->prepare(
        'SELECT t.id FROM tarjetas AS t
         INNER JOIN cuentas AS c ON c.id = t.cuenta_id
         WHERE c.usuario_id = ? AND t.tipo_id = ? AND t.estado_activacion = "activa" AND t.activa = 1
         LIMIT 1'
    );
    // Nota: tarjetas sin cuenta (BEN) se validan por solicitud aprobada previa del mismo cliente.
    $dup_q->bind_param('ii', $cliente_id, $tipo_id);
    $dup_q->execute();
    $dup = (bool) $dup_q->get_result()->fetch_assoc();
    $dup_q->close();
    if ($dup) {
        $error = 'El cliente ya tiene una tarjeta activa de este tipo.';
        return 0;
    }

    $numero = generar_numero_tarjeta($conexion);
    if ($numero === null) {
        $error = 'No se pudo generar el número de tarjeta.';
        return 0;
    }

    try {
        $conexion->begin_transaction();
        $vencimiento = date('Y-m-d', strtotime('+4 years'));
        $categoria = $tipo['categoria'];
        $insertar = $conexion->prepare(
            'INSERT INTO tarjetas (cuenta_id, numero_tarjeta, tipo, tipo_id, solicitud_id, activa, estado_activacion, fecha_asignacion, fecha_activacion_programada, asignado_por)
             VALUES (?, ?, ?, ?, ?, 0, "pendiente", NOW(), DATE_ADD(NOW(), INTERVAL 1 DAY), ?)'
        );
        $insertar->bind_param('issiii', $cuenta_id, $numero, $categoria, $tipo_id, $solicitud_id, $admin_id);
        $insertar->execute();
        $tarjeta_id = (int) $insertar->insert_id;
        $insertar->close();

        // Copiar los requisitos del catálogo a la tarjeta.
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

        $hist = $conexion->prepare(
            'INSERT INTO tarjeta_historial (tarjeta_id, estado_anterior, estado_nuevo, cambiado_por, detalle)
             VALUES (?, NULL, "pendiente", ?, ?)'
        );
        $detalle = 'Asignada (' . $tipo['nombre'] . '). Se activará automáticamente 24h después.';
        $hist->bind_param('iis', $tarjeta_id, $admin_id, $detalle);
        $hist->execute();
        $hist->close();

        registrar_auditoria($conexion, $admin_id, 'Asignó una tarjeta ' . $tipo['nombre'], 'tarjetas', $tarjeta_id, 'Cliente ID: ' . $cliente_id);

        $conexion->commit();

        return $tarjeta_id;
    } catch (Throwable $exception) {
        $conexion->rollback();
        $error = 'No se pudo asignar la tarjeta.';
        return 0;
    }
}

// ---------------------------------------------------------------
// Acción: aprobar solicitud y asignar en un paso.
// ---------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'resolver_solicitud') {
    $solicitud_id = (int) ($_POST['solicitud_id'] ?? 0);
    $decision = ($_POST['decision'] ?? '') === 'aprobada' ? 'aprobada' : 'rechazada';
    $cuenta_id = (int) ($_POST['cuenta_id'] ?? 0);
    $motivo = trim($_POST['motivo'] ?? '');

    $sol_q = $conexion->prepare(
        'SELECT id, usuario_id, cuenta_id, tipo_id, estado FROM solicitudes_tarjeta WHERE id = ? LIMIT 1'
    );
    $sol_q->bind_param('i', $solicitud_id);
    $sol_q->execute();
    $sol = $sol_q->get_result()->fetch_assoc();
    $sol_q->close();

    if (!$sol || $sol['estado'] !== 'pendiente') {
        $mensaje = 'La solicitud no existe o ya fue resuelta.';
        $mensaje_tipo = 'error';
    } elseif ($decision === 'rechazada') {
        $upd = $conexion->prepare('UPDATE solicitudes_tarjeta SET estado = "rechazada", fecha_resolucion = NOW(), resuelto_por = ?, motivo = ? WHERE id = ?');
        $upd->bind_param('isi', $admin_id, $motivo, $solicitud_id);
        $upd->execute();
        $upd->close();
        registrar_auditoria($conexion, $admin_id, 'Rechazó una solicitud de tarjeta', 'solicitudes_tarjeta', $solicitud_id, $motivo);
        $mensaje = 'Solicitud rechazada.';
    } else {
        $cuenta_final = $cuenta_id > 0 ? $cuenta_id : ($sol['cuenta_id'] ? (int) $sol['cuenta_id'] : null);
        $error = '';
        $tarjeta_id = asignar_tarjeta($conexion, $admin_id, (int) $sol['usuario_id'], $cuenta_final, (int) $sol['tipo_id'], $solicitud_id, $error);
        if ($tarjeta_id > 0) {
            $upd = $conexion->prepare('UPDATE solicitudes_tarjeta SET estado = "aprobada", fecha_resolucion = NOW(), resuelto_por = ? WHERE id = ?');
            $upd->bind_param('ii', $admin_id, $solicitud_id);
            $upd->execute();
            $upd->close();
            $mensaje = 'Solicitud aprobada y tarjeta asignada (pendiente de activación en 24h).';
        } else {
            $mensaje = $error;
            $mensaje_tipo = 'error';
        }
    }
}

// ---------------------------------------------------------------
// Acción: asignación manual a cliente existente.
// ---------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'asignar_manual') {
    $cliente_id = (int) ($_POST['cliente_id'] ?? 0);
    $cuenta_id = (int) ($_POST['cuenta_id'] ?? 0);
    $tipo_id = (int) ($_POST['tipo_id'] ?? 0);

    $cli_q = $conexion->prepare('SELECT id, cedula FROM usuarios WHERE id = ? LIMIT 1');
    $cli_q->bind_param('i', $cliente_id);
    $cli_q->execute();
    $cli = $cli_q->get_result()->fetch_assoc();
    $cli_q->close();

    if (!$cli) {
        $mensaje = 'El cliente no existe.';
        $mensaje_tipo = 'error';
    } else {
        $error = '';
        $tarjeta_id = asignar_tarjeta($conexion, $admin_id, $cliente_id, $cuenta_id > 0 ? $cuenta_id : null, $tipo_id, null, $error);
        if ($tarjeta_id > 0) {
            $mensaje = 'Tarjeta asignada correctamente (pendiente de activación en 24h).';
        } else {
            $mensaje = $error;
            $mensaje_tipo = 'error';
        }
    }
}

// ---------------------------------------------------------------
// Acción: marcar requisito cumplido / no cumplido.
// ---------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'verificar_requisito') {
    $tarjeta_id = (int) ($_POST['tarjeta_id'] ?? 0);
    $requisito_id = (int) ($_POST['requisito_id'] ?? 0);
    $cumplido = ($_POST['cumplido'] ?? '') === '1' ? 1 : 0;
    $upd = $conexion->prepare(
        'UPDATE tarjeta_requisitos SET cumplido = ?, verificado_por = ?, fecha_verificacion = NOW()
         WHERE tarjeta_id = ? AND requisito_id = ?'
    );
    $upd->bind_param('iiii', $cumplido, $admin_id, $tarjeta_id, $requisito_id);
    $upd->execute();
    $upd->close();
    registrar_auditoria($conexion, $admin_id, 'Verificó un requisito de tarjeta', 'tarjeta_requisitos', $tarjeta_id, 'Requisito ID: ' . $requisito_id . ' -> ' . ($cumplido ? 'cumplido' : 'pendiente'));
    $mensaje = 'Requisito actualizado.';
}

// Datos: tipos, solicitudes pendientes, pendientes de activación.
$tipos = $conexion->query('SELECT id, codigo, nombre, categoria FROM tipos_tarjeta ORDER BY categoria, nombre')->fetch_all(MYSQLI_ASSOC);

$solicitudes = [];
$q_sol = $conexion->prepare(
    'SELECT s.id, s.usuario_id, s.nombre_completo, s.cedula, s.ingresos_mensuales, s.estado, s.fecha_solicitud, s.cuenta_id,
            t.nombre AS tipo_nombre, t.categoria, t.requiere_cuenta, u.usuario AS login_cliente, c.numero_cuenta
     FROM solicitudes_tarjeta AS s
     INNER JOIN tipos_tarjeta AS t ON t.id = s.tipo_id
     INNER JOIN usuarios AS u ON u.id = s.usuario_id
     LEFT JOIN cuentas AS c ON c.id = s.cuenta_id
     WHERE s.estado = "pendiente" ORDER BY s.id ASC'
);
$q_sol->execute();
$solicitudes = $q_sol->get_result()->fetch_all(MYSQLI_ASSOC);
$q_sol->close();

// Documentos por solicitud pendiente.
$docs_por_solicitud = [];
if ($solicitudes) {
    $ids = implode(',', array_map('intval', array_column($solicitudes, 'id')));
    $r_docs = $conexion->query("SELECT solicitud_id, tipo_doc, ruta_archivo FROM solicitud_documentos WHERE solicitud_id IN ($ids)");
    while ($r_docs && ($d = $r_docs->fetch_assoc())) {
        $docs_por_solicitud[(int) $d['solicitud_id']][] = $d;
    }
}

// Cuentas por cliente (para elegir al aprobar si la solicitud no trae cuenta).
$cuentas_por_usuario = [];
$r_ctas = $conexion->query('SELECT id, numero_cuenta, tipo_cuenta, estado, usuario_id FROM cuentas');
while ($r_ctas && ($cc = $r_ctas->fetch_assoc())) {
    $cuentas_por_usuario[(int) $cc['usuario_id']][] = $cc;
}

// Tarjetas pendientes de activación con tiempo restante.
$pendientes = [];
$q_pen = $conexion->prepare(
    'SELECT t.id, t.numero_tarjeta, t.fecha_asignacion, t.fecha_activacion_programada,
            TIMESTAMPDIFF(MINUTE, NOW(), t.fecha_activacion_programada) AS minutos_restantes,
            tp.nombre AS tipo_nombre, u.nombre, u.apellido
     FROM tarjetas AS t
     INNER JOIN tipos_tarjeta AS tp ON tp.id = t.tipo_id
     LEFT JOIN cuentas AS c ON c.id = t.cuenta_id
     LEFT JOIN usuarios AS u ON u.id = c.usuario_id
     WHERE t.estado_activacion = "pendiente"
     ORDER BY t.fecha_activacion_programada ASC'
);
if ($q_pen) {
    $q_pen->execute();
    $pendientes = $q_pen->get_result()->fetch_all(MYSQLI_ASSOC);
    $q_pen->close();
}

// Búsqueda de cliente para asignación manual y detalle.
$busqueda = trim($_GET['q'] ?? '');
$cliente_detalle = null;
if ($busqueda !== '') {
    $q_cli = $conexion->prepare(
        'SELECT id, nombre, apellido, cedula, correo, telefono FROM usuarios
         WHERE cedula = ? OR usuario = ? OR correo = ? LIMIT 1'
    );
    $q_cli->bind_param('sss', $busqueda, $busqueda, $busqueda);
    $q_cli->execute();
    $cliente_detalle = $q_cli->get_result()->fetch_assoc();
    $q_cli->close();

    if ($cliente_detalle) {
        $cid = (int) $cliente_detalle['id'];
        $q_cc = $conexion->prepare('SELECT id, numero_cuenta, tipo_cuenta, saldo, estado FROM cuentas WHERE usuario_id = ? ORDER BY id');
        $q_cc->bind_param('i', $cid);
        $q_cc->execute();
        $cliente_detalle['cuentas'] = $q_cc->get_result()->fetch_all(MYSQLI_ASSOC);
        $q_cc->close();

        $q_tc = $conexion->prepare(
            'SELECT t.id, t.numero_tarjeta, t.estado_activacion, t.activa, t.fecha_asignacion,
                    t.fecha_activacion_programada, t.fecha_activacion,
                    TIMESTAMPDIFF(MINUTE, NOW(), t.fecha_activacion_programada) AS minutos_restantes,
                    tp.nombre AS tipo_nombre, tp.codigo, c.numero_cuenta
             FROM tarjetas AS t
             INNER JOIN tipos_tarjeta AS tp ON tp.id = t.tipo_id
             LEFT JOIN cuentas AS c ON c.id = t.cuenta_id
             WHERE (c.usuario_id = ? OR t.solicitud_id IN (SELECT id FROM solicitudes_tarjeta WHERE usuario_id = ?))
             ORDER BY t.id DESC'
        );
        $q_tc->bind_param('ii', $cid, $cid);
        $q_tc->execute();
        $cliente_detalle['tarjetas'] = $q_tc->get_result()->fetch_all(MYSQLI_ASSOC);
        $q_tc->close();

        foreach ($cliente_detalle['tarjetas'] as &$tj) {
            $tid = (int) $tj['id'];
            $q_rq = $conexion->prepare(
                'SELECT tr.requisito_id AS id, r.nombre, r.descripcion, r.obligatorio, tr.cumplido, tr.fecha_verificacion
                 FROM tarjeta_requisitos AS tr
                 INNER JOIN requisitos_tarjeta AS r ON r.id = tr.requisito_id
                 WHERE tr.tarjeta_id = ? ORDER BY r.orden, r.id'
            );
            $q_rq->bind_param('i', $tid);
            $q_rq->execute();
            $tj['requisitos'] = $q_rq->get_result()->fetch_all(MYSQLI_ASSOC);
            $q_rq->close();

            $q_hh = $conexion->prepare(
                'SELECT estado_anterior, estado_nuevo, detalle, fecha FROM tarjeta_historial
                 WHERE tarjeta_id = ? ORDER BY id DESC LIMIT 10'
            );
            $q_hh->bind_param('i', $tid);
            $q_hh->execute();
            $tj['historial'] = $q_hh->get_result()->fetch_all(MYSQLI_ASSOC);
            $q_hh->close();
        }
        unset($tj);
    }
}

function resta_legible(?int $minutos): string
{
    if ($minutos === null) {
        return '—';
    }
    if ($minutos <= 0) {
        return 'activándose…';
    }
    $h = intdiv($minutos, 60);
    $m = $minutos % 60;
    if ($h >= 24) {
        return intdiv($h, 24) . ' día(s) ' . ($h % 24) . ' h';
    }

    return $h . ' h ' . $m . ' min';
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tarjetas: solicitudes y asignación | Banco Nacional</title>
    <link rel="stylesheet" href="principal.css?v=2">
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
                <div class="perfil-avatar"><?= escapar(strtoupper(substr($admin_actual['nombre'], 0, 1) . substr($admin_actual['apellido'], 0, 1))) ?><span class="perfil-online"></span></div>
                <div class="perfil-datos">
                    <strong><?= escapar($admin_actual['nombre'] . ' ' . $admin_actual['apellido']) ?></strong>
                    <span><?= escapar($rol_vista) ?></span>
                </div>
            </div>
            <nav class="navegacion">
                <?php if ($es_admin): ?>
                <a class="nav-enlace" href="admistrador.php">Usuarios y cuentas</a>
                <a class="nav-enlace" href="admin_equipo.php">Equipo y solicitudes</a>
                <a class="nav-enlace activo" href="admin_tarjetas.php">Tarjetas</a>
                <a class="nav-enlace" href="usuarios_admin.php">Gestionar usuarios</a>
                <a class="nav-enlace" href="admin_prestamos.php">Préstamos</a>
                <a class="nav-enlace" href="compliance.php">Cumplimiento (AML/CFT)</a>
                <a class="nav-enlace" href="admin_tickets.php">Tickets de soporte</a>
                <?php else: ?>
                <a class="nav-enlace" href="gerente.php">Autorizaciones</a>
                <a class="nav-enlace activo" href="admin_tarjetas.php">Tarjetas</a>
                <a class="nav-enlace" href="gerente.php#cierres">Cierres de caja</a>
                <?php endif; ?>
                <a class="nav-enlace" href="usuarios_admin.php">Gestionar usuarios</a>
                <a class="nav-enlace" href="admin_prestamos.php">Préstamos</a>
                <a class="nav-enlace" href="compliance.php">Cumplimiento (AML/CFT)</a>
                <a class="nav-enlace" href="admin_tickets.php">Tickets de soporte</a>
            </nav>
            <form class="formulario-salida" method="POST" action="admin_tarjetas.php">
                <button class="salir-lateral" type="submit" name="cerrar_sesion" value="1">Cerrar sesión</button>
            </form>
        </aside>

        <div class="contenido-app">
            <div class="contenedor">
                <section class="bienvenida reveal" style="min-height:auto; padding:26px 30px;">
                    <div class="bienvenida-contenido">
                        <p class="etiqueta">Productos</p>
                        <h1 style="font-size:1.8rem;">Solicitudes y asignación de tarjetas</h1>
                        <p>Aprueba solicitudes, asigna tarjetas y verifica requisitos.</p>
                    </div>
                </section>

                <?php if ($mensaje): ?>
                    <p class="admin-mensaje admin-mensaje-<?= $mensaje_tipo === 'error' ? 'error' : 'ok' ?>"><?= escapar($mensaje) ?></p>
                <?php endif; ?>

                <section class="admin-resumen reveal">
                    <div class="admin-tarjeta-resumen"><span>Solicitudes pendientes</span><strong><?= count($solicitudes) ?></strong></div>
                    <div class="admin-tarjeta-resumen"><span>Pendientes de activación</span><strong><?= count($pendientes) ?></strong></div>
                </section>

                <section class="seccion-panel reveal admin-seccion">
                    <div class="encabezado-seccion">
                        <div><p class="etiqueta">Solicitudes</p><h2>Pendientes de revisión</h2></div>
                    </div>
                    <?php if ($solicitudes): ?>
                        <div class="admin-tabla-cuentas">
                            <?php foreach ($solicitudes as $s): ?>
                                <div class="admin-fila-cuenta">
                                    <div>
                                        <strong><?= escapar($s['tipo_nombre']) ?> · <?= escapar($s['nombre_completo']) ?></strong>
                                        <span>Cédula: <?= escapar($s['cedula']) ?> · Cliente: <?= escapar($s['login_cliente']) ?><?= $s['numero_cuenta'] ? ' · Cuenta ' . escapar($s['numero_cuenta']) : '' ?><?= $s['ingresos_mensuales'] ? ' · Ingresos $' . number_format((float) $s['ingresos_mensuales'], 2) : '' ?></span>
                                        <span>
                                            Docs:
                                            <?php foreach ($docs_por_solicitud[(int) $s['id']] ?? [] as $d): ?>
                                                <a class="admin-ver-cuentas" href="<?= escapar($d['ruta_archivo']) ?>" target="_blank" rel="noopener"><?= escapar($d['tipo_doc']) ?></a>
                                            <?php endforeach; ?>
                                            · <?= escapar(date('d/m/Y H:i', strtotime($s['fecha_solicitud']))) ?>
                                        </span>
                                    </div>
                                    <form method="POST" action="admin_tarjetas.php" class="admin-accion-inline">
                                        <input type="hidden" name="accion" value="resolver_solicitud">
                                        <input type="hidden" name="solicitud_id" value="<?= (int) $s['id'] ?>">
                                        <input type="hidden" name="decision" value="aprobada">
                                        <select name="cuenta_id" title="Cuenta a asociar">
                                            <option value="0">Cuenta de la solicitud<?= $s['numero_cuenta'] ? ' (' . escapar($s['numero_cuenta']) . ')' : '' ?></option>
                                            <?php foreach ($cuentas_por_usuario[(int) $s['usuario_id']] ?? [] as $cc): ?>
                                            <option value="<?= (int) $cc['id'] ?>"><?= escapar($cc['numero_cuenta']) ?> · <?= escapar($cc['estado']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button class="btn-primary" type="submit">Aprobar y asignar</button>
                                    </form>
                                    <form method="POST" action="admin_tarjetas.php" class="admin-accion-inline">
                                        <input type="hidden" name="accion" value="resolver_solicitud">
                                        <input type="hidden" name="solicitud_id" value="<?= (int) $s['id'] ?>">
                                        <input type="hidden" name="decision" value="rechazada">
                                        <input type="text" name="motivo" placeholder="Motivo (opcional)">
                                        <button class="btn-secondary" type="submit">Rechazar</button>
                                    </form>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <p class="mensaje-vacio">No hay solicitudes pendientes.</p>
                    <?php endif; ?>
                </section>

                <section class="seccion-panel reveal admin-seccion">
                    <div class="encabezado-seccion">
                        <div><p class="etiqueta">Asignación manual</p><h2>Buscar cliente y asignar</h2></div>
                    </div>
                    <form method="GET" action="admin_tarjetas.php" class="admin-form-crear">
                        <div class="admin-form-fila">
                            <label>Buscar por cédula, usuario o correo<input type="search" name="q" value="<?= escapar($busqueda) ?>" placeholder="Ej. 1-759-1352"></label>
                        </div>
                        <button class="btn-secondary" type="submit" style="margin-top:10px;">Buscar</button>
                    </form>

                    <?php if ($busqueda !== '' && !$cliente_detalle): ?>
                        <p class="mensaje-vacio">No se encontró el cliente.</p>
                    <?php endif; ?>

                    <?php if ($cliente_detalle): ?>
                        <div class="admin-tabla-cuentas" style="margin-top:14px;">
                            <div class="admin-fila-cuenta">
                                <div>
                                    <strong><?= escapar($cliente_detalle['nombre'] . ' ' . $cliente_detalle['apellido']) ?></strong>
                                    <span>Cédula: <?= escapar($cliente_detalle['cedula']) ?> · <?= escapar($cliente_detalle['correo']) ?> · Tel: <?= escapar($cliente_detalle['telefono'] ?? '—') ?></span>
                                </div>
                            </div>
                            <?php foreach ($cliente_detalle['cuentas'] as $cc): ?>
                                <div class="admin-fila-cuenta">
                                    <div>
                                        <strong><?= escapar($cc['tipo_cuenta']) ?> · <?= escapar($cc['numero_cuenta']) ?></strong>
                                        <span>Saldo $<?= number_format((float) $cc['saldo'], 2) ?></span>
                                    </div>
                                    <span class="admin-estado <?= $cc['estado'] === 'activa' ? 'admin-estado-activa' : 'admin-estado-bloqueada' ?>"><?= $cc['estado'] === 'activa' ? 'Activa' : 'Bloqueada' ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>

                        <form method="POST" action="admin_tarjetas.php?q=<?= urlencode($busqueda) ?>" class="admin-form-crear" style="margin-top:14px;">
                            <input type="hidden" name="accion" value="asignar_manual">
                            <input type="hidden" name="cliente_id" value="<?= (int) $cliente_detalle['id'] ?>">
                            <div class="admin-form-fila">
                                <label>Tipo de tarjeta
                                    <select name="tipo_id" required>
                                        <?php foreach ($tipos as $t): ?>
                                        <option value="<?= (int) $t['id'] ?>"><?= escapar($t['nombre']) ?> (<?= escapar($t['categoria']) ?>)</option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                                <label>Cuenta a asociar (0 si no requiere)
                                    <select name="cuenta_id">
                                        <option value="0">Sin cuenta</option>
                                        <?php foreach ($cliente_detalle['cuentas'] as $cc): ?>
                                        <option value="<?= (int) $cc['id'] ?>"><?= escapar($cc['numero_cuenta']) ?> · <?= escapar($cc['estado']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                            </div>
                            <button class="btn-primary" type="submit" style="margin-top:10px;">Confirmar asignación</button>
                            <small>La tarjeta queda "Pendiente de activación" y se activa sola en 24 horas.</small>
                        </form>

                        <?php foreach ($cliente_detalle['tarjetas'] as $tj): ?>
                            <div class="admin-usuario-gestion" style="margin-top:14px;">
                                <div class="admin-usuario-gestion-cabecera">
                                    <div>
                                        <strong><?= escapar($tj['tipo_nombre']) ?> · •••• <?= escapar(substr(preg_replace('/\D+/', '', $tj['numero_tarjeta']), -4)) ?></strong>
                                        <span>
                                            Estado: <?= $tj['estado_activacion'] === 'activa' ? 'Activa' : 'Pendiente de activación' ?>
                                            <?php if ($tj['estado_activacion'] === 'pendiente'): ?>
                                                · Se activa: <?= escapar($tj['fecha_activacion_programada']) ?> (falta <?= escapar(resta_legible($tj['minutos_restantes'] !== null ? (int) $tj['minutos_restantes'] : null)) ?>)
                                            <?php else: ?>
                                                · Activada: <?= escapar($tj['fecha_activacion'] ?? $tj['fecha_asignacion']) ?>
                                            <?php endif; ?>
                                        </span>
                                    </div>
                                </div>
                                <div><strong>Requisitos</strong></div>
                                <?php foreach ($tj['requisitos'] as $rq): ?>
                                    <form method="POST" action="admin_tarjetas.php?q=<?= urlencode($busqueda) ?>" class="admin-accion-inline" style="margin-top:6px;">
                                        <input type="hidden" name="accion" value="verificar_requisito">
                                        <input type="hidden" name="tarjeta_id" value="<?= (int) $tj['id'] ?>">
                                        <input type="hidden" name="requisito_id" value="<?= (int) $rq['id'] ?? 0 ?>">
                                        <span style="flex:1;"><?= escapar($rq['nombre']) ?> <?= (int) $rq['cumplido'] === 1 ? '✓' : '○' ?></span>
                                        <input type="hidden" name="cumplido" value="<?= (int) $rq['cumplido'] === 1 ? '0' : '1' ?>">
                                        <button class="btn-secondary" type="submit"><?= (int) $rq['cumplido'] === 1 ? 'Marcar pendiente' : 'Marcar cumplido' ?></button>
                                    </form>
                                <?php endforeach; ?>
                                <?php if ($tj['historial']): ?>
                                    <div style="margin-top:8px;"><strong>Historial</strong></div>
                                    <?php foreach ($tj['historial'] as $h): ?>
                                        <span class="admin-nota-contrasena"><?= escapar(($h['estado_anterior'] ?? '—') . ' → ' . $h['estado_nuevo'] . ' · ' . $h['fecha'] . ($h['detalle'] ? ' · ' . $h['detalle'] : '')) ?></span>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </section>

                <section class="seccion-panel reveal admin-seccion">
                    <div class="encabezado-seccion">
                        <div><p class="etiqueta">Activación automática</p><h2>Pendientes (se activan solas en 24h)</h2></div>
                    </div>
                    <?php if ($pendientes): ?>
                        <div class="admin-tabla-cuentas">
                            <?php foreach ($pendientes as $p): ?>
                                <div class="admin-fila-cuenta">
                                    <div>
                                        <strong><?= escapar($p['tipo_nombre']) ?> · <?= escapar($p['nombre'] . ' ' . $p['apellido']) ?></strong>
                                        <span>Asignada: <?= escapar($p['fecha_asignacion']) ?> · Se activa: <?= escapar($p['fecha_activacion_programada']) ?></span>
                                    </div>
                                    <span class="admin-estado">Falta <?= escapar(resta_legible($p['minutos_restantes'] !== null ? (int) $p['minutos_restantes'] : null)) ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <p class="mensaje-vacio">No hay tarjetas pendientes de activación.</p>
                    <?php endif; ?>
                </section>
            </div>
        </div>
    </div>
</body>
</html>
