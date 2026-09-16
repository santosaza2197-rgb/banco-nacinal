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

function escapar_prestamo($valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

// Calcular la tabla de amortización con el sistema francés de cuota fija.
function calcular_amortizacion(float $monto, float $tasa_anual, int $plazo_meses): array
{
    $interes_mensual = $tasa_anual / 100 / 12;
    if ($interes_mensual > 0) {
        $cuota = $monto * $interes_mensual / (1 - pow(1 + $interes_mensual, -$plazo_meses));
    } else {
        $cuota = $monto / $plazo_meses;
    }
    $cuota = round($cuota, 2);

    $filas = [];
    $saldo = $monto;
    for ($mes = 1; $mes <= $plazo_meses; $mes++) {
        $interes = round($saldo * $interes_mensual, 2);
        if ($mes === $plazo_meses) {
            $capital = round($saldo, 2);
            $cuota_mes = round($interes + $capital, 2);
        } else {
            $capital = round($cuota - $interes, 2);
            $cuota_mes = $cuota;
        }
        $saldo = round($saldo - $capital, 2);
        $filas[] = [
            'mes' => $mes,
            'cuota' => $cuota_mes,
            'interes' => $interes,
            'capital' => $capital,
            'saldo' => max($saldo, 0.0)
        ];
    }
    return $filas;
}

$mensaje = '';
$mensaje_tipo = 'ok'; // 'ok' o 'error'

// ---------------------------------------------------------------
// Acción: aprobar o rechazar una solicitud de préstamo.
// Solo cambia el estado; no hay desembolso de dinero.
// ---------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'resolver_prestamo') {
    $prestamo_id = (int) ($_POST['prestamo_id'] ?? 0);
    $decision = ($_POST['decision'] ?? '') === 'aprobado' ? 'aprobado' : 'rechazado';

    $consulta_prestamo = $conexion->prepare(
        'SELECT id, usuario_id, monto, plazo_meses, estado FROM prestamos WHERE id = ? LIMIT 1'
    );
    $consulta_prestamo->bind_param('i', $prestamo_id);
    $consulta_prestamo->execute();
    $prestamo = $consulta_prestamo->get_result()->fetch_assoc();
    $consulta_prestamo->close();

    if (!$prestamo || $prestamo['estado'] !== 'pendiente') {
        $mensaje = 'La solicitud no existe o ya fue resuelta.';
        $mensaje_tipo = 'error';
    } else {
        $resolver = $conexion->prepare(
            'UPDATE prestamos SET estado = ? WHERE id = ? AND estado = "pendiente"'
        );
        $resolver->bind_param('si', $decision, $prestamo_id);
        $resolver->execute();
        $resuelto = $resolver->affected_rows > 0;
        $resolver->close();

        if ($resuelto) {
            registrar_auditoria(
                $conexion,
                $usuario_admin_id,
                $decision === 'aprobado' ? 'Aprobó un préstamo' : 'Rechazó un préstamo',
                'prestamos',
                $prestamo_id,
                'Monto: $' . number_format((float) $prestamo['monto'], 2) . ' a ' . (int) $prestamo['plazo_meses'] . ' meses'
            );
            $mensaje = $decision === 'aprobado' ? 'Préstamo aprobado.' : 'Préstamo rechazado.';
        } else {
            $mensaje = 'La solicitud ya fue resuelta por otro administrador.';
            $mensaje_tipo = 'error';
        }
    }
}

// ---------------------------------------------------------------
// Datos para mostrar: pendientes, historial y detalle opcional.
// ---------------------------------------------------------------
$pendientes = [];
$consulta_pendientes = $conexion->prepare(
    'SELECT p.id, p.monto, p.tasa_interes, p.plazo_meses, p.fecha_solicitud,
            u.nombre, u.apellido, u.cedula
     FROM prestamos AS p
     INNER JOIN usuarios AS u ON u.id = p.usuario_id
     WHERE p.estado = "pendiente"
     ORDER BY p.fecha_solicitud ASC'
);
$consulta_pendientes->execute();
$pendientes = $consulta_pendientes->get_result()->fetch_all(MYSQLI_ASSOC);
$consulta_pendientes->close();

$historial = [];
$consulta_historial = $conexion->prepare(
    'SELECT p.id, p.monto, p.plazo_meses, p.estado, p.fecha_solicitud,
            u.nombre, u.apellido
     FROM prestamos AS p
     INNER JOIN usuarios AS u ON u.id = p.usuario_id
     WHERE p.estado <> "pendiente"
     ORDER BY p.id DESC
     LIMIT 10'
);
$consulta_historial->execute();
$historial = $consulta_historial->get_result()->fetch_all(MYSQLI_ASSOC);
$consulta_historial->close();

$prestamo_detalle = null;
$tabla_detalle = [];
$ver_id = filter_input(INPUT_GET, 'ver', FILTER_VALIDATE_INT);
if ($ver_id) {
    $consulta_detalle = $conexion->prepare(
        'SELECT p.id, p.monto, p.tasa_interes, p.plazo_meses, p.estado, u.nombre, u.apellido
         FROM prestamos AS p
         INNER JOIN usuarios AS u ON u.id = p.usuario_id
         WHERE p.id = ?
         LIMIT 1'
    );
    $consulta_detalle->bind_param('i', $ver_id);
    $consulta_detalle->execute();
    $prestamo_detalle = $consulta_detalle->get_result()->fetch_assoc();
    $consulta_detalle->close();

    if ($prestamo_detalle) {
        $tabla_detalle = calcular_amortizacion(
            (float) $prestamo_detalle['monto'],
            (float) $prestamo_detalle['tasa_interes'],
            (int) $prestamo_detalle['plazo_meses']
        );
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Préstamos | Panel de administrador</title>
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
                <div class="perfil-avatar"><?= escapar_prestamo(strtoupper(substr($admin_actual['nombre'], 0, 1) . substr($admin_actual['apellido'], 0, 1))) ?></div>
                <div class="perfil-datos">
                    <strong><?= escapar_prestamo($admin_actual['nombre'] . ' ' . $admin_actual['apellido']) ?></strong>
                    <span>Administrador</span>
                </div>
            </div>
            <nav class="navegacion">
                <a class="nav-enlace" href="admistrador.php">Usuarios y cuentas</a>
                <a class="nav-enlace" href="usuarios_admin.php">Gestionar usuarios</a>
                <a class="nav-enlace activo" href="admin_prestamos.php">Préstamos</a>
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
                        <p class="etiqueta">Administración</p>
                        <h1 style="font-size:1.8rem;">Solicitudes de préstamos</h1>
                        <p>Revisa la amortización de cada solicitud y apruébala o recházala.</p>
                    </div>
                </section>

                <?php if ($mensaje): ?>
                    <p class="admin-mensaje admin-mensaje-<?= $mensaje_tipo === 'error' ? 'error' : 'ok' ?>"><?= escapar_prestamo($mensaje) ?></p>
                <?php endif; ?>

                <section class="seccion-panel reveal admin-seccion">
                    <div class="encabezado-seccion">
                        <div><p class="etiqueta">Por decidir</p><h2><?= count($pendientes) ?> solicitud(es) pendiente(s)</h2></div>
                    </div>
                    <?php if ($pendientes): ?>
                        <div class="admin-tabla-cuentas">
                            <?php foreach ($pendientes as $solicitud): ?>
                                <?php $cuota = calcular_amortizacion((float) $solicitud['monto'], (float) $solicitud['tasa_interes'], (int) $solicitud['plazo_meses'])[0]['cuota']; ?>
                                <div class="admin-fila-cuenta">
                                    <div>
                                        <strong><?= escapar_prestamo($solicitud['nombre'] . ' ' . $solicitud['apellido']) ?> · $<?= number_format((float) $solicitud['monto'], 2, '.', ',') ?></strong>
                                        <span>
                                            Cédula: <?= escapar_prestamo($solicitud['cedula']) ?> ·
                                            <?= (int) $solicitud['plazo_meses'] ?> meses ·
                                            Cuota: $<?= number_format($cuota, 2, '.', ',') ?> ·
                                            <?= escapar_prestamo(date('d/m/Y H:i', strtotime($solicitud['fecha_solicitud']))) ?>
                                        </span>
                                    </div>
                                    <a class="admin-ver-cuentas" href="admin_prestamos.php?ver=<?= (int) $solicitud['id'] ?>">Ver tabla</a>
                                    <form method="POST" action="admin_prestamos.php" class="admin-accion-inline" data-confirmar="¿Aprobar este préstamo?">
                                        <input type="hidden" name="accion" value="resolver_prestamo">
                                        <input type="hidden" name="prestamo_id" value="<?= (int) $solicitud['id'] ?>">
                                        <input type="hidden" name="decision" value="aprobado">
                                        <button class="btn-primary" type="submit">Aprobar</button>
                                    </form>
                                    <form method="POST" action="admin_prestamos.php" class="admin-accion-inline" data-confirmar="¿Rechazar este préstamo?">
                                        <input type="hidden" name="accion" value="resolver_prestamo">
                                        <input type="hidden" name="prestamo_id" value="<?= (int) $solicitud['id'] ?>">
                                        <input type="hidden" name="decision" value="rechazado">
                                        <button class="btn-secondary" type="submit">Rechazar</button>
                                    </form>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <p class="mensaje-vacio">No hay solicitudes de préstamos pendientes.</p>
                    <?php endif; ?>
                </section>

                <?php if ($prestamo_detalle && $tabla_detalle): ?>
                    <section class="seccion-panel reveal admin-seccion">
                        <div class="encabezado-seccion">
                            <div>
                                <p class="etiqueta">Detalle</p>
                                <h2>Amortización del préstamo #<?= (int) $prestamo_detalle['id'] ?> · <?= escapar_prestamo($prestamo_detalle['nombre'] . ' ' . $prestamo_detalle['apellido']) ?></h2>
                            </div>
                            <a class="admin-ver-cuentas" href="admin_prestamos.php">Cerrar</a>
                        </div>
                        <div class="admin-tabla-cuentas">
                            <?php foreach ($tabla_detalle as $fila): ?>
                                <div class="admin-fila-cuenta">
                                    <div><strong>Mes <?= (int) $fila['mes'] ?></strong></div>
                                    <span>Cuota: $<?= number_format($fila['cuota'], 2, '.', ',') ?></span>
                                    <span>Interés: $<?= number_format($fila['interes'], 2, '.', ',') ?></span>
                                    <span>Capital: $<?= number_format($fila['capital'], 2, '.', ',') ?></span>
                                    <span class="admin-saldo">Saldo: $<?= number_format($fila['saldo'], 2, '.', ',') ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </section>
                <?php endif; ?>

                <section class="seccion-panel reveal admin-seccion">
                    <div class="encabezado-seccion">
                        <div><p class="etiqueta">Historial</p><h2>Últimas solicitudes resueltas</h2></div>
                    </div>
                    <?php if ($historial): ?>
                        <div class="admin-tabla-cuentas">
                            <?php foreach ($historial as $resuelta): ?>
                                <div class="admin-fila-cuenta">
                                    <div>
                                        <strong><?= escapar_prestamo($resuelta['nombre'] . ' ' . $resuelta['apellido']) ?> · $<?= number_format((float) $resuelta['monto'], 2, '.', ',') ?></strong>
                                        <span><?= (int) $resuelta['plazo_meses'] ?> meses · <?= escapar_prestamo(date('d/m/Y', strtotime($resuelta['fecha_solicitud']))) ?></span>
                                    </div>
                                    <span class="admin-estado <?= in_array($resuelta['estado'], ['aprobado', 'pagado'], true) ? 'admin-estado-activa' : 'admin-estado-bloqueada' ?>"><?= escapar_prestamo(ucfirst($resuelta['estado'])) ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <p class="mensaje-vacio">Todavía no hay solicitudes resueltas.</p>
                    <?php endif; ?>
                </section>
            </div>
        </div>
    </div>
    <script>
    document.querySelectorAll('form[data-confirmar]').forEach((form) => {
        form.addEventListener('submit', (evento) => {
            if (!window.confirm(form.dataset.confirmar)) {
                evento.preventDefault();
            }
        });
    });
    </script>
</body>
</html>
