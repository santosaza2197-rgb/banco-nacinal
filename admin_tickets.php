<?php
session_start();
require_once __DIR__ . '/conexion.php';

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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'actualizar_ticket') {
    $ticket_id = (int) ($_POST['ticket_id'] ?? 0);
    $nuevo_estado = in_array($_POST['nuevo_estado'] ?? '', ['pendiente', 'en_proceso', 'resuelto'], true)
        ? $_POST['nuevo_estado']
        : 'pendiente';
    $actualizar = $conexion->prepare('UPDATE tickets_soporte SET estado = ? WHERE id = ?');
    $actualizar->bind_param('si', $nuevo_estado, $ticket_id);
    if ($actualizar->execute()) {
        $mensaje = 'Estado del ticket actualizado.';
    } else {
        $mensaje = 'No se pudo actualizar el estado.';
        $mensaje_tipo = 'error';
    }
    $actualizar->close();
}

$tickets = [];
$consulta_tickets = $conexion->prepare(
    'SELECT t.id, t.categoria, t.asunto, t.mensaje, t.estado, t.fecha_creacion,
            u.nombre, u.apellido
     FROM tickets_soporte AS t
     INNER JOIN usuarios AS u ON u.id = t.usuario_id
     ORDER BY t.fecha_creacion DESC
     LIMIT 50'
);
$consulta_tickets->execute();
$tickets = $consulta_tickets->get_result()->fetch_all(MYSQLI_ASSOC);
$consulta_tickets->close();

$etiquetas_categoria = [
    'cuenta' => 'Atención de cuenta',
    'transferencias' => 'Transferencias',
    'seguridad' => 'Seguridad'
];
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tickets de soporte | Banco Nacional</title>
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
                <a class="nav-enlace" href="compliance.php">Cumplimiento (AML/CFT)</a>
                <a class="nav-enlace activo" href="admin_tickets.php">Tickets de soporte</a>
            </nav>
            <form class="formulario-salida" method="POST" action="admistrador.php">
                <button class="salir-lateral" type="submit" name="cerrar_sesion" value="1">Cerrar sesión</button>
            </form>
        </aside>

        <div class="contenido-app">
            <div class="contenedor">
                <section class="bienvenida reveal" style="min-height:auto; padding:26px 30px;">
                    <div class="bienvenida-contenido">
                        <p class="etiqueta">Soporte</p>
                        <h1 style="font-size:1.8rem;">Tickets de soporte</h1>
                        <p>Revisa y gestiona los tickets de los usuarios.</p>
                    </div>
                </section>

                <?php if ($mensaje): ?>
                    <p class="admin-mensaje admin-mensaje-<?= $mensaje_tipo === 'error' ? 'error' : 'ok' ?>"><?= escapar($mensaje) ?></p>
                <?php endif; ?>

                <section class="admin-resumen reveal">
                    <div class="admin-tarjeta-resumen"><span>Pendientes</span><strong><?= count(array_filter($tickets, fn($t) => $t['estado'] === 'pendiente')) ?></strong></div>
                    <div class="admin-tarjeta-resumen"><span>En proceso</span><strong><?= count(array_filter($tickets, fn($t) => $t['estado'] === 'en_proceso')) ?></strong></div>
                    <div class="admin-tarjeta-resumen"><span>Resueltos</span><strong><?= count(array_filter($tickets, fn($t) => $t['estado'] === 'resuelto')) ?></strong></div>
                </section>

                <section class="seccion-panel reveal admin-seccion">
                    <div class="encabezado-seccion">
                        <div><p class="etiqueta">Tickets</p><h2>Lista de tickets</h2></div>
                    </div>
                    <?php if ($tickets): ?>
                        <div class="admin-tabla-cuentas">
                            <?php foreach ($tickets as $ticket): ?>
                                <div class="admin-fila-cuenta">
                                    <div>
                                        <strong>#<?= (int) $ticket['id'] ?> · <?= escapar($etiquetas_categoria[$ticket['categoria']] ?? $ticket['categoria']) ?></strong>
                                        <span><?= escapar($ticket['asunto']) ?></span>
                                        <span>Usuario: <?= escapar($ticket['nombre'] . ' ' . $ticket['apellido']) ?> · <?= escapar(date('d/m/Y H:i', strtotime($ticket['fecha_creacion']))) ?></span>
                                    </div>
                                    <form method="POST" action="admin_tickets.php" class="admin-accion-inline">
                                        <input type="hidden" name="accion" value="actualizar_ticket">
                                        <input type="hidden" name="ticket_id" value="<?= (int) $ticket['id'] ?>">
                                        <select name="nuevo_estado" style="padding:4px; font-size:12px;">
                                            <option value="pendiente" <?= $ticket['estado'] === 'pendiente' ? 'selected' : '' ?>>Pendiente</option>
                                            <option value="en_proceso" <?= $ticket['estado'] === 'en_proceso' ? 'selected' : '' ?>>En proceso</option>
                                            <option value="resuelto" <?= $ticket['estado'] === 'resuelto' ? 'selected' : '' ?>>Resuelto</option>
                                        </select>
                                        <button class="btn-primary" type="submit">Actualizar</button>
                                    </form>
                                    <span class="admin-estado <?= $ticket['estado'] === 'resuelto' ? 'admin-estado-activa' : ($ticket['estado'] === 'pendiente' ? 'admin-estado-bloqueada' : '') ?>"><?= escapar($ticket['estado']) ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <p class="mensaje-vacio">No hay tickets de soporte.</p>
                    <?php endif; ?>
                </section>
            </div>
        </div>
    </div>
</body>
</html>