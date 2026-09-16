<?php
session_start();
require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/monitoreo.php';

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
$consulta_admin = $conexion->prepare('SELECT nombre, apellido, es_admin FROM usuarios WHERE id = ? LIMIT 1');
$consulta_admin->bind_param('i', $admin_id);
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

// Puesto y funciones por rol (catálogo visible del equipo).
$puestos = [
    'admin' => ['Administrador', 'Gestiona usuarios, cuentas, saldos y tarjetas del banco.'],
    'gerente' => ['Gerente de sucursal', 'Autoriza operaciones grandes de ventanilla y revisa cierres de caja y tarjetas.'],
    'cajero' => ['Cajero (ventanilla)', 'Abre su caja diaria, registra depósitos y retiros en efectivo y cierra con su diferencia.'],
    'compliance' => ['Cumplimiento (AML/CFT)', 'Revisa alertas de monitoreo, screening PEP y reportes de cumplimiento.'],
    'auditor' => ['Auditor', 'Consulta el historial de auditoría y los movimientos del banco.'],
];

// Trabajadores: todo usuario cuyo rol no sea cliente.
$trabajadores = [];
$r_trab = $conexion->query(
    "SELECT id, nombre, apellido, usuario, cedula, correo, telefono, rol, es_admin
     FROM usuarios WHERE rol <> 'cliente' ORDER BY rol, nombre"
);
while ($r_trab && ($f = $r_trab->fetch_assoc())) {
    $trabajadores[] = $f;
}

// Bandeja de solicitudes: tarjetas pendientes + operaciones de caja pendientes.
$bandeja_tarjetas = [];
$q_bt = $conexion->prepare(
    'SELECT s.id, s.nombre_completo, s.fecha_solicitud, t.nombre AS tipo_nombre, u.usuario AS login_cliente
     FROM solicitudes_tarjeta AS s
     INNER JOIN tipos_tarjeta AS t ON t.id = s.tipo_id
     INNER JOIN usuarios AS u ON u.id = s.usuario_id
     WHERE s.estado = "pendiente" ORDER BY s.id ASC LIMIT 20'
);
if ($q_bt) {
    $q_bt->execute();
    $bandeja_tarjetas = $q_bt->get_result()->fetch_all(MYSQLI_ASSOC);
    $q_bt->close();
}

$bandeja_caja = [];
$q_bc = $conexion->prepare(
    'SELECT p.id, p.tipo, p.monto, p.fecha_solicitud, u.nombre, u.apellido
     FROM operaciones_pendientes AS p
     INNER JOIN usuarios AS u ON u.id = p.cajero_id
     WHERE p.estado = "pendiente" ORDER BY p.id ASC LIMIT 20'
);
if ($q_bc) {
    $q_bc->execute();
    $bandeja_caja = $q_bc->get_result()->fetch_all(MYSQLI_ASSOC);
    $q_bc->close();
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Equipo y solicitudes | Banco Nacional</title>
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
                    <span>Administrador</span>
                </div>
            </div>
            <nav class="navegacion">
                <a class="nav-enlace" href="admistrador.php">Usuarios y cuentas</a>
                <a class="nav-enlace activo" href="admin_equipo.php">Equipo y solicitudes</a>
                <a class="nav-enlace" href="admin_tarjetas.php">Tarjetas</a>
                <a class="nav-enlace" href="usuarios_admin.php">Gestionar usuarios</a>
                <a class="nav-enlace" href="admin_prestamos.php">Préstamos</a>
                <a class="nav-enlace" href="compliance.php">Cumplimiento (AML/CFT)</a>
                <a class="nav-enlace" href="admin_tickets.php">Tickets de soporte</a>
            </nav>
            <form class="formulario-salida" method="POST" action="admin_equipo.php">
                <button class="salir-lateral" type="submit" name="cerrar_sesion" value="1">Cerrar sesión</button>
            </form>
        </aside>

        <div class="contenido-app">
            <div class="contenedor">
                <section class="bienvenida reveal" style="min-height:auto; padding:26px 30px;">
                    <div class="bienvenida-contenido">
                        <p class="etiqueta">Administración</p>
                        <h1 style="font-size:1.8rem;">Equipo y bandeja de solicitudes</h1>
                        <p>Trabajadores del banco con su puesto y funciones, y solicitudes pendientes.</p>
                    </div>
                </section>

                <section class="admin-resumen reveal">
                    <div class="admin-tarjeta-resumen"><span>Trabajadores</span><strong><?= count($trabajadores) ?></strong></div>
                    <div class="admin-tarjeta-resumen"><span>Solicitudes de tarjeta</span><strong><?= count($bandeja_tarjetas) ?></strong></div>
                    <div class="admin-tarjeta-resumen"><span>Operaciones de caja</span><strong><?= count($bandeja_caja) ?></strong></div>
                </section>

                <section class="seccion-panel reveal admin-seccion">
                    <div class="encabezado-seccion">
                        <div><p class="etiqueta">Personal</p><h2>Lista de trabajadores</h2></div>
                    </div>
                    <?php if ($trabajadores): ?>
                        <div class="admin-tabla-cuentas">
                            <?php foreach ($trabajadores as $t): ?>
                                <?php $puesto = $puestos[$t['rol']] ?? [ucfirst($t['rol']), 'Sin descripción de funciones.']; ?>
                                <div class="admin-fila-cuenta">
                                    <div>
                                        <strong><?= escapar($t['nombre'] . ' ' . $t['apellido']) ?> · <?= escapar($puesto[0]) ?></strong>
                                        <span><?= escapar($puesto[1]) ?></span>
                                        <span><?= escapar($t['correo']) ?><?= $t['telefono'] ? ' · Tel: ' . escapar($t['telefono']) : '' ?> · Cédula: <?= escapar($t['cedula']) ?></span>
                                    </div>
                                    <span class="admin-chip"><?= escapar($puesto[0]) ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <p class="mensaje-vacio">No hay trabajadores registrados (solo clientes).</p>
                    <?php endif; ?>
                </section>

                <section class="seccion-panel reveal admin-seccion">
                    <div class="encabezado-seccion">
                        <div><p class="etiqueta">Bandeja</p><h2>Solicitudes de tarjeta pendientes</h2></div>
                        <a class="admin-ver-cuentas" href="admin_tarjetas.php">Ir a tarjetas →</a>
                    </div>
                    <?php if ($bandeja_tarjetas): ?>
                        <div class="admin-tabla-cuentas">
                            <?php foreach ($bandeja_tarjetas as $s): ?>
                                <div class="admin-fila-cuenta">
                                    <div>
                                        <strong><?= escapar($s['tipo_nombre']) ?> · <?= escapar($s['nombre_completo']) ?></strong>
                                        <span>Cliente: <?= escapar($s['login_cliente']) ?> · <?= escapar(date('d/m/Y H:i', strtotime($s['fecha_solicitud']))) ?></span>
                                    </div>
                                    <span class="admin-estado">Pendiente</span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <p class="mensaje-vacio">No hay solicitudes de tarjeta pendientes.</p>
                    <?php endif; ?>
                </section>

                <section class="seccion-panel reveal admin-seccion">
                    <div class="encabezado-seccion">
                        <div><p class="etiqueta">Bandeja</p><h2>Operaciones de caja pendientes</h2></div>
                    </div>
                    <?php if ($bandeja_caja): ?>
                        <div class="admin-tabla-cuentas">
                            <?php foreach ($bandeja_caja as $p): ?>
                                <div class="admin-fila-cuenta">
                                    <div>
                                        <strong><?= escapar(ucfirst($p['tipo'])) ?> · $<?= number_format((float) $p['monto'], 2, '.', ',') ?></strong>
                                        <span>Cajero: <?= escapar($p['nombre'] . ' ' . $p['apellido']) ?> · <?= escapar(date('d/m/Y H:i', strtotime($p['fecha_solicitud']))) ?></span>
                                    </div>
                                    <span class="admin-estado">Pendiente</span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <p class="texto-panel">Estas operaciones las resuelve el gerente en su panel.</p>
                    <?php else: ?>
                        <p class="mensaje-vacio">No hay operaciones de caja pendientes.</p>
                    <?php endif; ?>
                </section>
            </div>
        </div>
    </div>
</body>
</html>
