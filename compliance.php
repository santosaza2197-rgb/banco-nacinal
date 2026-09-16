<?php
session_start();
require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/monitoreo.php';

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

function escapar($valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

$mensaje = '';
$mensaje_tipo = 'ok';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'marcar_alertas') {
    $alerta_id = (int) ($_POST['alerta_id'] ?? 0);
    $nuevo_estado = in_array($_POST['nuevo_estado'] ?? '', ['pendiente', 'en_revision', 'reportada_uaf', 'descartada'], true)
        ? $_POST['nuevo_estado']
        : 'pendiente';
    $actualizar = $conexion->prepare('UPDATE alertas SET estado = ? WHERE id = ?');
    $actualizar->bind_param('si', $nuevo_estado, $alerta_id);
    if ($actualizar->execute()) {
        $mensaje = 'Estado de alerta actualizado.';
    } else {
        $mensaje = 'No se pudo actualizar el estado.';
        $mensaje_tipo = 'error';
    }
    $actualizar->close();
}

$alertas_pendientes = [];
$consulta_pendientes = $conexion->prepare(
    'SELECT a.id, a.tipo_alerta, a.descripcion, a.nivel_riesgo, a.estado, a.fecha_generada,
            u.nombre, u.apellido, c.numero_cuenta
     FROM alertas AS a
     LEFT JOIN usuarios AS u ON u.id = a.usuario_id
     LEFT JOIN cuentas AS c ON c.id = a.cuenta_id
     WHERE a.estado = "pendiente"
     ORDER BY a.nivel_riesgo DESC, a.fecha_generada DESC'
);
$consulta_pendientes->execute();
$alertas_pendientes = $consulta_pendientes->get_result()->fetch_all(MYSQLI_ASSOC);
$consulta_pendientes->close();

$alertas_historial = [];
$consulta_historial = $conexion->prepare(
    'SELECT a.id, a.tipo_alerta, a.descripcion, a.nivel_riesgo, a.estado, a.fecha_generada,
            u.nombre, u.apellido
     FROM alertas AS a
     LEFT JOIN usuarios AS u ON u.id = a.usuario_id
     WHERE a.estado <> "pendiente"
     ORDER BY a.id DESC
     LIMIT 20'
);
$consulta_historial->execute();
$alertas_historial = $consulta_historial->get_result()->fetch_all(MYSQLI_ASSOC);
$consulta_historial->close();
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cumplimiento AML/CFT | Banco Nacional</title>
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
                <div class="perfil-avatar"><?= escapar(strtoupper(substr($admin_actual['nombre'], 0, 1) . substr($admin_actual['apellido'], 0, 1))) ?><span class="perfil-online"></span></div>
                <div class="perfil-datos">
                    <strong><?= escapar($admin_actual['nombre'] . ' ' . $admin_actual['apellido']) ?></strong>
                    <span>Administrador</span>
                </div>
            </div>
            <nav class="navegacion">
                <a class="nav-enlace" href="admistrador.php">Usuarios y cuentas</a>
                <a class="nav-enlace" href="usuarios_admin.php">Gestionar usuarios</a>
                <a class="nav-enlace" href="admin_prestamos.php">Préstamos</a>
                <a class="nav-enlace activo" href="compliance.php">Cumplimiento (AML/CFT)</a>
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
                        <p class="etiqueta">Cumplimiento normativo</p>
                        <h1 style="font-size:1.8rem;">AML / CFT</h1>
                        <p>Monitoreo de alertas, screening PEP/sanciones y reportes de cumplimiento.</p>
                    </div>
                </section>

                <?php if ($mensaje): ?>
                    <p class="admin-mensaje admin-mensaje-<?= $mensaje_tipo === 'error' ? 'error' : 'ok' ?>"><?= escapar($mensaje) ?></p>
                <?php endif; ?>

                <section class="admin-resumen reveal">
                    <div class="admin-tarjeta-resumen"><span>Alertas pendientes</span><strong><?= count($alertas_pendientes) ?></strong></div>
                    <div class="admin-tarjeta-resumen"><span>Riesgo alto</span><strong><?= count(array_filter($alertas_pendientes, fn($a) => $a['nivel_riesgo'] === 'alto')) ?></strong></div>
                    <div class="admin-tarjeta-resumen"><span>Riesgo medio</span><strong><?= count(array_filter($alertas_pendientes, fn($a) => $a['nivel_riesgo'] === 'medio')) ?></strong></div>
                </section>

                <section class="seccion-panel reveal admin-seccion">
                    <div class="encabezado-seccion">
                        <div><p class="etiqueta">Alertas pendientes</p><h2>Requieren atención</h2></div>
                    </div>
                    <?php if ($alertas_pendientes): ?>
                        <div class="admin-tabla-cuentas">
                            <?php foreach ($alertas_pendientes as $alerta): ?>
                                <div class="admin-fila-cuenta">
                                    <div>
                                        <strong><?= escapar($alerta['tipo_alerta']) ?> · <?= escapar(strtoupper($alerta['nivel_riesgo'])) ?></strong>
                                        <span><?= escapar($alerta['descripcion']) ?></span>
                                        <span>Usuario: <?= escapar($alerta['nombre'] . ' ' . $alerta['apellido']) ?> · Cuenta: <?= escapar($alerta['numero_cuenta'] ?? 'N/A') ?></span>
                                    </div>
                                    <form method="POST" action="compliance.php" class="admin-accion-inline">
                                        <input type="hidden" name="accion" value="marcar_alertas">
                                        <input type="hidden" name="alerta_id" value="<?= (int) $alerta['id'] ?>">
                                        <select name="nuevo_estado" style="padding:4px; font-size:12px;">
                                            <option value="en_revision" <?= $alerta['estado'] === 'en_revision' ? 'selected' : '' ?>>En revisión</option>
                                            <option value="reportada_uaf" <?= $alerta['estado'] === 'reportada_uaf' ? 'selected' : '' ?>>Reportada (UAIF)</option>
                                            <option value="descartada" <?= $alerta['estado'] === 'descartada' ? 'selected' : '' ?>>Descartada</option>
                                        </select>
                                        <button class="btn-primary" type="submit">Actualizar</button>
                                    </form>
                                    <span class="admin-estado <?= $alerta['nivel_riesgo'] === 'alto' ? 'admin-estado-bloqueada' : ($alerta['nivel_riesgo'] === 'medio' ? '' : 'admin-estado-activa') ?>">
                                        <?= escapar(strtoupper($alerta['nivel_riesgo'])) ?>
                                    </span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <p class="mensaje-vacio">No hay alertas pendientes.</p>
                    <?php endif; ?>
                </section>

                <section class="seccion-panel reveal admin-seccion">
                    <div class="encabezado-seccion">
                        <div><p class="etiqueta">Historial</p><h2>Alertas procesadas</h2></div>
                    </div>
                    <?php if ($alertas_historial): ?>
                        <div class="admin-tabla-cuentas">
                            <?php foreach ($alertas_historial as $alerta): ?>
                                <div class="admin-fila-cuenta">
                                    <div>
                                        <strong><?= escapar($alerta['tipo_alerta']) ?> · <?= escapar($alerta['nivel_riesgo']) ?></strong>
                                        <span><?= escapar($alerta['descripcion']) ?></span>
                                        <span>Usuario: <?= escapar($alerta['nombre'] . ' ' . $alerta['apellido']) ?></span>
                                    </div>
                                    <span class="admin-estado <?= $alerta['estado'] === 'pendiente' ? 'admin-estado-bloqueada' : 'admin-estado-activa' ?>"><?= escapar($alerta['estado']) ?></span>
                                    <span><?= escapar(date('d/m/Y H:i', strtotime($alerta['fecha_generada']))) ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <p class="mensaje-vacio">No hay alertas procesadas.</p>
                    <?php endif; ?>
                </section>
            </div>
        </div>
    </div>
</body>
</html>