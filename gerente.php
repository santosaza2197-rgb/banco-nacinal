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

$gerente_id = (int) $_SESSION['usuario_id'];

// Confirmar que además de tener sesión, el usuario tenga rol de gerente.
$consulta_gerente = $conexion->prepare('SELECT nombre, apellido, rol FROM usuarios WHERE id = ? LIMIT 1');
$consulta_gerente->bind_param('i', $gerente_id);
$consulta_gerente->execute();
$gerente_actual = $consulta_gerente->get_result()->fetch_assoc();
$consulta_gerente->close();

if (!$gerente_actual || $gerente_actual['rol'] !== 'gerente') {
    header('Location: principal.php');
    exit;
}

function escapar($valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

$mensaje = '';
$mensaje_tipo = 'ok'; // 'ok' o 'error'

// ---------------------------------------------------------------
// Acción: aprobar o rechazar una operación pendiente del cajero.
// Al aprobar, el dinero se mueve aquí (la operación estaba congelada).
// ---------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'resolver_operacion') {
    $operacion_id = (int) ($_POST['operacion_id'] ?? 0);
    $decision = ($_POST['decision'] ?? '') === 'aprobada' ? 'aprobada' : 'rechazada';

    try {
        $conexion->begin_transaction();

        $consulta_operacion = $conexion->prepare(
            'SELECT id, cajero_id, cuenta_id, tipo, monto, cuenta_destino, estado
             FROM operaciones_pendientes
             WHERE id = ? FOR UPDATE'
        );
        $consulta_operacion->bind_param('i', $operacion_id);
        $consulta_operacion->execute();
        $operacion = $consulta_operacion->get_result()->fetch_assoc();
        $consulta_operacion->close();

        if (!$operacion || $operacion['estado'] !== 'pendiente') {
            throw new RuntimeException('La solicitud no existe o ya fue resuelta.');
        }

        $cuenta_id = (int) $operacion['cuenta_id'];
        $monto = (float) $operacion['monto'];
        $tipo = $operacion['tipo'];

        if ($decision === 'aprobada') {
            $consulta_origen = $conexion->prepare(
                'SELECT id, saldo, estado FROM cuentas WHERE id = ? FOR UPDATE'
            );
            $consulta_origen->bind_param('i', $cuenta_id);
            $consulta_origen->execute();
            $origen = $consulta_origen->get_result()->fetch_assoc();
            $consulta_origen->close();

            if (!$origen || $origen['estado'] !== 'activa') {
                throw new RuntimeException('La cuenta de origen no está disponible.');
            }

            $registrar = $conexion->prepare(
                'INSERT INTO transacciones (cuenta_id, tipo, monto, descripcion) VALUES (?, ?, ?, ?)'
            );

            if ($tipo === 'retiro') {
                if ((float) $origen['saldo'] < $monto) {
                    throw new RuntimeException('La cuenta ya no tiene saldo suficiente.');
                }
                $descontar = $conexion->prepare('UPDATE cuentas SET saldo = saldo - ? WHERE id = ?');
                $descontar->bind_param('di', $monto, $cuenta_id);
                $descontar->execute();
                $descontar->close();

                $descripcion = 'Retiro en ventanilla autorizado por gerente';
                $registrar->bind_param('isds', $cuenta_id, $tipo, $monto, $descripcion);
                $registrar->execute();
                $transaccion_id = (int) $registrar->insert_id;
                $registrar->close();

                evaluar_transaccion($conexion, $transaccion_id, $cuenta_id, $tipo, $monto);
                registrar_auditoria($conexion, $gerente_id, 'Aprobó un retiro de ventanilla', 'transacciones', $transaccion_id, 'Monto: $' . number_format($monto, 2));
            } elseif ($tipo === 'deposito') {
                $acreditar = $conexion->prepare('UPDATE cuentas SET saldo = saldo + ? WHERE id = ?');
                $acreditar->bind_param('di', $monto, $cuenta_id);
                $acreditar->execute();
                $acreditar->close();

                $descripcion = 'Depósito en ventanilla autorizado por gerente';
                $registrar->bind_param('isds', $cuenta_id, $tipo, $monto, $descripcion);
                $registrar->execute();
                $transaccion_id = (int) $registrar->insert_id;
                $registrar->close();

                evaluar_transaccion($conexion, $transaccion_id, $cuenta_id, $tipo, $monto);
                registrar_auditoria($conexion, $gerente_id, 'Aprobó un depósito de ventanilla', 'transacciones', $transaccion_id, 'Monto: $' . number_format($monto, 2));
            } elseif ($tipo === 'transferencia_enviada') {
                if (empty($operacion['cuenta_destino'])) {
                    throw new RuntimeException('La transferencia no trae cuenta destino y no puede ejecutarse.');
                }
                if ((float) $origen['saldo'] < $monto) {
                    throw new RuntimeException('La cuenta ya no tiene saldo suficiente.');
                }
                $numero_destino = (string) $operacion['cuenta_destino'];
                $consulta_destino = $conexion->prepare('SELECT id FROM cuentas WHERE numero_cuenta = ? FOR UPDATE');
                $consulta_destino->bind_param('s', $numero_destino);
                $consulta_destino->execute();
                $destino = $consulta_destino->get_result()->fetch_assoc();
                $consulta_destino->close();

                if (!$destino || (int) $destino['id'] === $cuenta_id) {
                    throw new RuntimeException('La cuenta de destino no es válida.');
                }

                $descontar = $conexion->prepare('UPDATE cuentas SET saldo = saldo - ? WHERE id = ?');
                $descontar->bind_param('di', $monto, $cuenta_id);
                $descontar->execute();
                $descontar->close();

                $id_destino = (int) $destino['id'];
                $acreditar = $conexion->prepare('UPDATE cuentas SET saldo = saldo + ? WHERE id = ?');
                $acreditar->bind_param('di', $monto, $id_destino);
                $acreditar->execute();
                $acreditar->close();

                $descripcion_salida = 'Transferencia a ' . $numero_destino;
                $registrar->bind_param('isds', $cuenta_id, $tipo, $monto, $descripcion_salida);
                $registrar->execute();
                $transaccion_enviada_id = (int) $registrar->insert_id;

                $tipo_entrada = 'transferencia_recibida';
                $descripcion_entrada = 'Transferencia recibida';
                $registrar->bind_param('isds', $id_destino, $tipo_entrada, $monto, $descripcion_entrada);
                $registrar->execute();
                $registrar->close();

                evaluar_transaccion($conexion, $transaccion_enviada_id, $cuenta_id, $tipo, $monto);
                registrar_auditoria($conexion, $gerente_id, 'Aprobó una transferencia grande', 'transacciones', $transaccion_enviada_id, 'Monto: $' . number_format($monto, 2) . ' a ' . $numero_destino);
            } else {
                $registrar->close();
                throw new RuntimeException('Tipo de operación no soportado.');
            }
        }

        $resolver = $conexion->prepare(
            'UPDATE operaciones_pendientes SET estado = ?, gerente_id = ?, fecha_resolucion = NOW() WHERE id = ?'
        );
        $resolver->bind_param('sii', $decision, $gerente_id, $operacion_id);
        $resolver->execute();
        $resolver->close();

        registrar_auditoria(
            $conexion,
            $gerente_id,
            $decision === 'aprobada' ? 'Aprobó una operación pendiente' : 'Rechazó una operación pendiente',
            'operaciones_pendientes',
            $operacion_id,
            'Tipo: ' . $tipo . ' - Monto: $' . number_format($monto, 2)
        );

        $conexion->commit();
        $mensaje = $decision === 'aprobada' ? 'Operación aprobada y procesada correctamente.' : 'Operación rechazada. No se movió dinero.';
    } catch (Throwable $exception) {
        $conexion->rollback();
        $mensaje = $exception->getMessage();
        $mensaje_tipo = 'error';
    }
}

// ---------------------------------------------------------------
// Datos: pendientes, resueltas y cierres de caja (caja_diaria).
// ---------------------------------------------------------------
$pendientes = [];
$consulta_pendientes = $conexion->prepare(
    'SELECT p.id, p.tipo, p.monto, p.fecha_solicitud, c.numero_cuenta, u.nombre, u.apellido
     FROM operaciones_pendientes AS p
     INNER JOIN cuentas AS c ON c.id = p.cuenta_id
     INNER JOIN usuarios AS u ON u.id = p.cajero_id
     WHERE p.estado = "pendiente"
     ORDER BY p.fecha_solicitud ASC'
);
if ($consulta_pendientes) {
    $consulta_pendientes->execute();
    $pendientes = $consulta_pendientes->get_result()->fetch_all(MYSQLI_ASSOC);
    $consulta_pendientes->close();
}

$resueltas = [];
$consulta_resueltas = $conexion->prepare(
    'SELECT p.id, p.tipo, p.monto, p.estado, p.fecha_resolucion, c.numero_cuenta, u.nombre, u.apellido
     FROM operaciones_pendientes AS p
     INNER JOIN cuentas AS c ON c.id = p.cuenta_id
     INNER JOIN usuarios AS u ON u.id = p.cajero_id
     WHERE p.estado <> "pendiente"
     ORDER BY p.fecha_resolucion DESC
     LIMIT 10'
);
if ($consulta_resueltas) {
    $consulta_resueltas->execute();
    $resueltas = $consulta_resueltas->get_result()->fetch_all(MYSQLI_ASSOC);
    $consulta_resueltas->close();
}

$cierres = [];
$consulta_cierres = $conexion->prepare(
    'SELECT d.id, d.monto_inicial, d.monto_final, d.diferencia, d.estado,
            d.fecha_apertura, d.fecha_cierre, u.nombre, u.apellido
     FROM caja_diaria AS d
     INNER JOIN usuarios AS u ON u.id = d.cajero_id
     ORDER BY d.fecha_apertura DESC
     LIMIT 20'
);
if ($consulta_cierres) {
    $consulta_cierres->execute();
    $cierres = $consulta_cierres->get_result()->fetch_all(MYSQLI_ASSOC);
    $consulta_cierres->close();
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Panel del gerente | Banco Nacional de Changuinola</title>
    <link rel="stylesheet" href="principal.css?v=2">
    <link rel="stylesheet" href="admin.css">
    <script src="admin.js" defer></script>
</head>
<body>
    <div class="aplicacion">
        <aside class="barra-lateral" aria-label="Navegación de gerente">
            <a class="marca" href="gerente.php" aria-label="Ir al panel del gerente">
                <span class="marca-simbolo">BN</span>
                <span><strong>Banco Nacional</strong><small>Gerencia</small></span>
            </a>
            <div class="perfil-lateral">
                <div class="perfil-avatar"><?= escapar(strtoupper(substr($gerente_actual['nombre'], 0, 1) . substr($gerente_actual['apellido'], 0, 1))) ?><span class="perfil-online"></span></div>
                <div class="perfil-datos">
                    <strong><?= escapar($gerente_actual['nombre'] . ' ' . $gerente_actual['apellido']) ?></strong>
                    <span>Gerente de sucursal</span>
                </div>
            </div>
            <nav class="navegacion">
                <a class="nav-enlace activo" href="gerente.php">Autorizaciones</a>
                <a class="nav-enlace" href="admin_tarjetas.php">Tarjetas</a>
                <a class="nav-enlace" href="#cierres">Cierres de caja</a>
            </nav>
            <form class="formulario-salida" method="POST" action="gerente.php">
                <button class="salir-lateral" type="submit" name="cerrar_sesion" value="1">Cerrar sesión</button>
            </form>
        </aside>

        <div class="contenido-app">
            <div class="contenedor">
                <section class="bienvenida reveal" style="min-height:auto; padding:26px 30px;">
                    <div class="bienvenida-contenido">
                        <p class="etiqueta">Gerencia de sucursal</p>
                        <h1 style="font-size:1.8rem;">Panel del gerente</h1>
                        <p>Autoriza operaciones grandes de ventanilla y revisa los cierres de caja.</p>
                    </div>
                </section>

                <?php if ($mensaje): ?>
                    <p class="admin-mensaje admin-mensaje-<?= $mensaje_tipo === 'error' ? 'error' : 'ok' ?>"><?= escapar($mensaje) ?></p>
                <?php endif; ?>

                <section class="admin-resumen reveal">
                    <div class="admin-tarjeta-resumen"><span>Solicitudes pendientes</span><strong><?= count($pendientes) ?></strong></div>
                    <div class="admin-tarjeta-resumen"><span>Resueltas recientes</span><strong><?= count($resueltas) ?></strong></div>
                    <div class="admin-tarjeta-resumen"><span>Cierres de caja (últimos 20)</span><strong><?= count($cierres) ?></strong></div>
                </section>

                <section class="seccion-panel reveal admin-seccion" id="autorizaciones">
                    <div class="encabezado-seccion">
                        <div><p class="etiqueta">Control de operaciones</p><h2>Operaciones pendientes de autorización</h2></div>
                    </div>
                    <?php if ($pendientes): ?>
                        <div class="admin-tabla-cuentas">
                            <?php foreach ($pendientes as $solicitud): ?>
                                <div class="admin-fila-cuenta">
                                    <div>
                                        <strong><?= escapar(ucfirst($solicitud['tipo'])) ?> · $<?= number_format((float) $solicitud['monto'], 2, '.', ',') ?></strong>
                                        <span>
                                            Solicitó: <?= escapar($solicitud['nombre'] . ' ' . $solicitud['apellido']) ?> ·
                                            Cuenta •••• <?= escapar(substr($solicitud['numero_cuenta'], -4)) ?> ·
                                            <?= escapar(date('d/m/Y H:i', strtotime($solicitud['fecha_solicitud']))) ?>
                                        </span>
                                    </div>
                                    <form method="POST" action="gerente.php" class="admin-accion-inline" data-confirmar="¿Aprobar esta operación? El dinero se moverá de inmediato.">
                                        <input type="hidden" name="accion" value="resolver_operacion">
                                        <input type="hidden" name="operacion_id" value="<?= (int) $solicitud['id'] ?>">
                                        <input type="hidden" name="decision" value="aprobada">
                                        <button class="btn-primary" type="submit">Aprobar</button>
                                    </form>
                                    <form method="POST" action="gerente.php" class="admin-accion-inline" data-confirmar="¿Rechazar esta operación? No se moverá dinero.">
                                        <input type="hidden" name="accion" value="resolver_operacion">
                                        <input type="hidden" name="operacion_id" value="<?= (int) $solicitud['id'] ?>">
                                        <input type="hidden" name="decision" value="rechazada">
                                        <button class="btn-secondary" type="submit">Rechazar</button>
                                    </form>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <p class="mensaje-vacio">No hay operaciones pendientes de autorización.</p>
                    <?php endif; ?>
                </section>

                <section class="seccion-panel reveal admin-seccion">
                    <div class="encabezado-seccion">
                        <div><p class="etiqueta">Historial</p><h2>Últimas solicitudes resueltas</h2></div>
                    </div>
                    <?php if ($resueltas): ?>
                        <div class="admin-tabla-cuentas">
                            <?php foreach ($resueltas as $resuelta): ?>
                                <div class="admin-fila-cuenta">
                                    <div>
                                        <strong><?= escapar(ucfirst($resuelta['tipo'])) ?> · $<?= number_format((float) $resuelta['monto'], 2, '.', ',') ?></strong>
                                        <span>
                                            Solicitó: <?= escapar($resuelta['nombre'] . ' ' . $resuelta['apellido']) ?> ·
                                            Cuenta •••• <?= escapar(substr($resuelta['numero_cuenta'], -4)) ?> ·
                                            <?= escapar(date('d/m/Y H:i', strtotime($resuelta['fecha_resolucion']))) ?>
                                        </span>
                                    </div>
                                    <span class="admin-estado <?= $resuelta['estado'] === 'aprobada' ? 'admin-estado-activa' : 'admin-estado-bloqueada' ?>"><?= escapar(ucfirst($resuelta['estado'])) ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <p class="mensaje-vacio">Todavía no hay solicitudes resueltas.</p>
                    <?php endif; ?>
                </section>

                <section class="seccion-panel reveal admin-seccion" id="cierres">
                    <div class="encabezado-seccion">
                        <div><p class="etiqueta">Control de efectivo</p><h2>Reportes de cierre de caja</h2></div>
                    </div>
                    <?php if ($cierres): ?>
                        <div class="admin-tabla-cuentas">
                            <?php foreach ($cierres as $cierre): ?>
                                <div class="admin-fila-cuenta">
                                    <div>
                                        <strong><?= escapar($cierre['nombre'] . ' ' . $cierre['apellido']) ?> · Caja #<?= (int) $cierre['id'] ?></strong>
                                        <span>
                                            Inicial: $<?= number_format((float) $cierre['monto_inicial'], 2, '.', ',') ?>
                                            <?php if ($cierre['estado'] === 'cerrada'): ?>
                                                · Declarado: $<?= number_format((float) $cierre['monto_final'], 2, '.', ',') ?>
                                                · Diferencia: $<?= number_format((float) $cierre['diferencia'], 2, '.', ',') ?>
                                            <?php else: ?>
                                                · (caja aún abierta)
                                            <?php endif; ?>
                                        </span>
                                        <span><?= escapar(date('d/m/Y H:i', strtotime($cierre['fecha_apertura']))) ?><?= $cierre['fecha_cierre'] ? ' → ' . escapar(date('d/m/Y H:i', strtotime($cierre['fecha_cierre']))) : '' ?></span>
                                    </div>
                                    <span class="admin-estado <?= $cierre['estado'] === 'abierta' ? 'admin-estado-activa' : ((float) $cierre['diferencia'] !== 0.0 ? 'admin-estado-bloqueada' : 'admin-estado-activa') ?>">
                                        <?= $cierre['estado'] === 'abierta' ? 'Abierta' : ((float) $cierre['diferencia'] !== 0.0 ? 'Con diferencia' : 'Cuadrada') ?>
                                    </span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <p class="mensaje-vacio">Todavía no hay cajas registradas.</p>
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
