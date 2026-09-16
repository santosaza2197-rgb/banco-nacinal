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

$cajero_id = (int) $_SESSION['usuario_id'];

// Confirmar que además de tener sesión, el usuario tenga rol de cajero.
$consulta_cajero = $conexion->prepare('SELECT nombre, apellido, rol FROM usuarios WHERE id = ? LIMIT 1');
$consulta_cajero->bind_param('i', $cajero_id);
$consulta_cajero->execute();
$cajero_actual = $consulta_cajero->get_result()->fetch_assoc();
$consulta_cajero->close();

if (!$cajero_actual || $cajero_actual['rol'] !== 'cajero') {
    header('Location: principal.php');
    exit;
}

function escapar($valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

// Retiros mayores a este monto requieren autorización del gerente.
$limite_retiro = 3000.00;

$mensaje = '';
$mensaje_tipo = 'ok'; // 'ok' o 'error'

// Buscar la caja abierta del cajero (solo puede haber una a la vez).
function caja_abierta(mysqli $conexion, int $cajero_id): ?array
{
    $consulta = $conexion->prepare(
        'SELECT id, monto_apertura, total_depositos, total_retiros, fecha_apertura
         FROM caja_sesiones
         WHERE cajero_id = ? AND estado = "abierta"
         ORDER BY id DESC
         LIMIT 1'
    );

    if (!$consulta) {
        return null;
    }

    $consulta->bind_param('i', $cajero_id);
    $consulta->execute();
    $caja = $consulta->get_result()->fetch_assoc();
    $consulta->close();

    return $caja ?: null;
}

// ---------------------------------------------------------------
// Acción: abrir la caja del día.
// ---------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'abrir_caja') {
    $monto_apertura_recibido = str_replace(',', '.', trim($_POST['monto_apertura'] ?? ''));
    $monto_apertura = filter_var($monto_apertura_recibido, FILTER_VALIDATE_FLOAT);

    if ($monto_apertura === false || !is_finite((float) $monto_apertura) || $monto_apertura < 0) {
        $mensaje = 'Escribe un monto de apertura válido (0 o mayor).';
        $mensaje_tipo = 'error';
    } elseif (caja_abierta($conexion, $cajero_id)) {
        $mensaje = 'Ya tienes una caja abierta. Debes cerrarla antes de abrir otra.';
        $mensaje_tipo = 'error';
    } else {
        $abrir = $conexion->prepare(
            'INSERT INTO caja_sesiones (cajero_id, monto_apertura) VALUES (?, ?)'
        );
        $abrir->bind_param('id', $cajero_id, $monto_apertura);
        $abrir->execute();
        $nueva_caja_id = (int) $abrir->insert_id;
        $abrir->close();

        registrar_auditoria($conexion, $cajero_id, 'Abrió su caja diaria', 'caja_sesiones', $nueva_caja_id, 'Monto de apertura: $' . number_format((float) $monto_apertura, 2));
        $mensaje = 'Caja abierta correctamente.';
    }
}

// ---------------------------------------------------------------
// Acción: cerrar la caja del día con el efectivo contado.
// ---------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'cerrar_caja') {
    $monto_cierre_recibido = str_replace(',', '.', trim($_POST['monto_cierre'] ?? ''));
    $monto_cierre = filter_var($monto_cierre_recibido, FILTER_VALIDATE_FLOAT);
    $caja = caja_abierta($conexion, $cajero_id);

    if (!$caja) {
        $mensaje = 'No tienes una caja abierta para cerrar.';
        $mensaje_tipo = 'error';
    } elseif ($monto_cierre === false || !is_finite((float) $monto_cierre) || $monto_cierre < 0) {
        $mensaje = 'Escribe el efectivo contado al cierre (0 o mayor).';
        $mensaje_tipo = 'error';
    } else {
        $caja_id = (int) $caja['id'];
        $cerrar = $conexion->prepare(
            'UPDATE caja_sesiones SET monto_cierre = ?, estado = "cerrada", fecha_cierre = NOW() WHERE id = ?'
        );
        $cerrar->bind_param('di', $monto_cierre, $caja_id);
        $cerrar->execute();
        $cerrar->close();

        $esperado = (float) $caja['monto_apertura'] + (float) $caja['total_depositos'] - (float) $caja['total_retiros'];
        registrar_auditoria($conexion, $cajero_id, 'Cerró su caja diaria', 'caja_sesiones', $caja_id, 'Efectivo contado: $' . number_format((float) $monto_cierre, 2) . ' - Esperado: $' . number_format($esperado, 2));
        $mensaje = 'Caja cerrada correctamente.';
    }
}

// ---------------------------------------------------------------
// Acción: registrar un depósito o retiro en efectivo de un cliente.
// ---------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'operacion') {
    $tipo_operacion = ($_POST['tipo_operacion'] ?? '') === 'retiro' ? 'retiro' : 'deposito';
    $numero_cuenta = trim($_POST['numero_cuenta'] ?? '');
    $monto_recibido = str_replace(',', '.', trim($_POST['monto'] ?? ''));
    $monto = filter_var($monto_recibido, FILTER_VALIDATE_FLOAT);
    $caja = caja_abierta($conexion, $cajero_id);

    if (!$caja) {
        $mensaje = 'Debes abrir tu caja antes de registrar operaciones.';
        $mensaje_tipo = 'error';
    } elseif ($numero_cuenta === '' || $monto === false || !is_finite((float) $monto) || $monto <= 0) {
        $mensaje = 'Completa los datos con un monto válido mayor que 0.';
        $mensaje_tipo = 'error';
    } else {
        try {
            $conexion->begin_transaction();

            $consulta_cuenta = $conexion->prepare(
                'SELECT id, saldo, estado FROM cuentas WHERE numero_cuenta = ? FOR UPDATE'
            );
            $consulta_cuenta->bind_param('s', $numero_cuenta);
            $consulta_cuenta->execute();
            $cuenta = $consulta_cuenta->get_result()->fetch_assoc();
            $consulta_cuenta->close();

            if (!$cuenta) {
                throw new RuntimeException('No se encontró la cuenta del cliente.');
            }
            if ($cuenta['estado'] !== 'activa') {
                throw new RuntimeException('La cuenta del cliente está bloqueada.');
            }

            $cuenta_id = (int) $cuenta['id'];
            $caja_id = (int) $caja['id'];

            if ($tipo_operacion === 'retiro' && (float) $monto > $limite_retiro) {
                // Los retiros grandes no se ejecutan: quedan pendientes del gerente.
                $solicitar = $conexion->prepare(
                    'INSERT INTO autorizaciones (tipo_operacion, cuenta_id, cuenta_destino, monto, solicitado_por)
                     VALUES ("retiro", ?, NULL, ?, ?)'
                );
                if (!$solicitar) {
                    throw new RuntimeException('El módulo de autorizaciones no está disponible todavía.');
                }
                $solicitar->bind_param('idi', $cuenta_id, $monto, $cajero_id);
                $solicitar->execute();
                $autorizacion_id = (int) $solicitar->insert_id;
                $solicitar->close();

                registrar_auditoria($conexion, $cajero_id, 'Solicitó un retiro grande', 'autorizaciones', $autorizacion_id, 'Monto: $' . number_format((float) $monto, 2) . ' de la cuenta ' . $numero_cuenta);

                $conexion->commit();
                $mensaje = 'El retiro supera $' . number_format($limite_retiro, 2) . ' y quedó pendiente de autorización del gerente.';
            } else {
                if ($tipo_operacion === 'retiro') {
                    if ((float) $cuenta['saldo'] < (float) $monto) {
                        throw new RuntimeException('El cliente no tiene saldo suficiente.');
                    }
                    $mover = $conexion->prepare('UPDATE cuentas SET saldo = saldo - ? WHERE id = ?');
                    $descripcion = 'Retiro en ventanilla';
                } else {
                    $mover = $conexion->prepare('UPDATE cuentas SET saldo = saldo + ? WHERE id = ?');
                    $descripcion = 'Depósito en ventanilla';
                }
                $mover->bind_param('di', $monto, $cuenta_id);
                $mover->execute();
                $mover->close();

                $registrar = $conexion->prepare(
                    'INSERT INTO transacciones (cuenta_id, tipo, monto, descripcion) VALUES (?, ?, ?, ?)'
                );
                $registrar->bind_param('isds', $cuenta_id, $tipo_operacion, $monto, $descripcion);
                $registrar->execute();
                $transaccion_id = (int) $registrar->insert_id;
                $registrar->close();

                // Actualizar los totales de la caja abierta (columna siempre de una lista blanca).
                $campo_total = $tipo_operacion === 'retiro' ? 'total_retiros' : 'total_depositos';
                $actualizar_caja = $conexion->prepare(
                    "UPDATE caja_sesiones SET {$campo_total} = {$campo_total} + ? WHERE id = ?"
                );
                $actualizar_caja->bind_param('di', $monto, $caja_id);
                $actualizar_caja->execute();
                $actualizar_caja->close();

                // Monitoreo AML y auditoría de la operación de ventanilla.
                evaluar_transaccion($conexion, $transaccion_id, $cuenta_id, $tipo_operacion, (float) $monto);
                registrar_auditoria($conexion, $cajero_id, 'Registró un ' . $tipo_operacion . ' en ventanilla', 'transacciones', $transaccion_id, 'Monto: $' . number_format((float) $monto, 2) . ' - Cuenta ' . $numero_cuenta);

                $conexion->commit();
                $mensaje = $tipo_operacion === 'retiro' ? 'Retiro registrado correctamente.' : 'Depósito registrado correctamente.';
            }
        } catch (Throwable $exception) {
            $conexion->rollback();
            $mensaje = $exception->getMessage();
            $mensaje_tipo = 'error';
        }
    }
}

// ---------------------------------------------------------------
// Datos para mostrar: caja actual y solicitudes recientes del cajero.
// ---------------------------------------------------------------
$caja_actual = caja_abierta($conexion, $cajero_id);
$efectivo_esperado = $caja_actual
    ? (float) $caja_actual['monto_apertura'] + (float) $caja_actual['total_depositos'] - (float) $caja_actual['total_retiros']
    : 0.0;

$solicitudes = [];
$consulta_solicitudes = $conexion->prepare(
    'SELECT a.id, a.tipo_operacion, a.monto, a.estado, a.fecha_solicitud, c.numero_cuenta
     FROM autorizaciones AS a
     INNER JOIN cuentas AS c ON c.id = a.cuenta_id
     WHERE a.solicitado_por = ?
     ORDER BY a.id DESC
     LIMIT 10'
);
if ($consulta_solicitudes) {
    $consulta_solicitudes->bind_param('i', $cajero_id);
    $consulta_solicitudes->execute();
    $solicitudes = $consulta_solicitudes->get_result()->fetch_all(MYSQLI_ASSOC);
    $consulta_solicitudes->close();
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Panel del cajero | Banco Nacional de Changuinola</title>
    <link rel="stylesheet" href="principal.css">
    <link rel="stylesheet" href="admin.css">
    <script src="admin.js" defer></script>
</head>
<body>
    <div class="aplicacion">
        <aside class="barra-lateral" aria-label="Navegación de cajero">
            <a class="marca" href="cajero.php" aria-label="Ir al panel del cajero">
                <span class="marca-simbolo">BN</span>
                <span><strong>Banco Nacional</strong><small>Ventanilla</small></span>
            </a>
            <div class="perfil-lateral">
                <div class="perfil-avatar"><?= escapar(strtoupper(substr($cajero_actual['nombre'], 0, 1) . substr($cajero_actual['apellido'], 0, 1))) ?><span class="perfil-online"></span></div>
                <div class="perfil-datos">
                    <strong><?= escapar($cajero_actual['nombre'] . ' ' . $cajero_actual['apellido']) ?></strong>
                    <span>Cajero</span>
                </div>
            </div>
            <nav class="navegacion">
                <a class="nav-enlace activo" href="cajero.php">Caja y operaciones</a>
            </nav>
            <form class="formulario-salida" method="POST" action="cajero.php">
                <button class="salir-lateral" type="submit" name="cerrar_sesion" value="1">Cerrar sesión</button>
            </form>
        </aside>

        <div class="contenido-app">
            <div class="contenedor">
                <section class="bienvenida reveal" style="min-height:auto; padding:26px 30px;">
                    <div class="bienvenida-contenido">
                        <p class="etiqueta">Ventanilla</p>
                        <h1 style="font-size:1.8rem;">Panel del cajero</h1>
                        <p>Abre tu caja, registra depósitos y retiros en efectivo, y cierra tu caja al final del día.</p>
                    </div>
                </section>

                <?php if ($mensaje): ?>
                    <p class="admin-mensaje admin-mensaje-<?= $mensaje_tipo === 'error' ? 'error' : 'ok' ?>"><?= escapar($mensaje) ?></p>
                <?php endif; ?>

                <section class="admin-resumen reveal">
                    <div class="admin-tarjeta-resumen"><span>Estado de caja</span><strong><?= $caja_actual ? 'Abierta' : 'Cerrada' ?></strong></div>
                    <div class="admin-tarjeta-resumen"><span>Depósitos del día</span><strong>$<?= number_format($caja_actual ? (float) $caja_actual['total_depositos'] : 0, 2, '.', ',') ?></strong></div>
                    <div class="admin-tarjeta-resumen"><span>Retiros del día</span><strong>$<?= number_format($caja_actual ? (float) $caja_actual['total_retiros'] : 0, 2, '.', ',') ?></strong></div>
                    <div class="admin-tarjeta-resumen"><span>Efectivo esperado</span><strong>$<?= number_format($efectivo_esperado, 2, '.', ',') ?></strong></div>
                </section>

                <?php if (!$caja_actual): ?>
                    <section class="seccion-panel reveal admin-seccion">
                        <div class="encabezado-seccion">
                            <div><p class="etiqueta">Inicio del día</p><h2>Abrir caja</h2></div>
                        </div>
                        <form method="POST" action="cajero.php" class="admin-form-crear">
                            <input type="hidden" name="accion" value="abrir_caja">
                            <div class="admin-form-fila">
                                <label>Monto de apertura (efectivo recibido)<input type="text" name="monto_apertura" value="0.00" required></label>
                            </div>
                            <button class="btn-primary" type="submit" style="margin-top:10px;">Abrir caja</button>
                        </form>
                    </section>
                <?php else: ?>
                    <section class="seccion-panel reveal admin-seccion">
                        <div class="encabezado-seccion">
                            <div><p class="etiqueta">Operación de ventanilla</p><h2>Registrar depósito o retiro</h2></div>
                        </div>
                        <form method="POST" action="cajero.php" class="admin-form-crear">
                            <input type="hidden" name="accion" value="operacion">
                            <div class="admin-form-fila">
                                <label>Número de cuenta del cliente<input type="text" name="numero_cuenta" placeholder="Ej. BN000001234" required></label>
                                <label>Tipo de operación
                                    <select name="tipo_operacion">
                                        <option value="deposito">Depósito</option>
                                        <option value="retiro">Retiro</option>
                                    </select>
                                </label>
                                <label>Monto<input type="text" name="monto" placeholder="0.00" required></label>
                            </div>
                            <button class="btn-primary" type="submit" style="margin-top:10px;">Registrar operación</button>
                            <small>Los retiros mayores a $<?= number_format($limite_retiro, 2, '.', ',') ?> quedan pendientes de autorización del gerente.</small>
                        </form>
                    </section>

                    <section class="seccion-panel reveal admin-seccion">
                        <div class="encabezado-seccion">
                            <div><p class="etiqueta">Fin del día</p><h2>Cerrar caja</h2></div>
                        </div>
                        <form method="POST" action="cajero.php" class="admin-form-crear" data-confirmar="¿Confirmas el cierre de caja? No podrás registrar más operaciones hasta abrir una nueva.">
                            <input type="hidden" name="accion" value="cerrar_caja">
                            <div class="admin-form-fila">
                                <label>Efectivo contado al cierre<input type="text" name="monto_cierre" placeholder="0.00" required></label>
                            </div>
                            <button class="btn-secondary" type="submit" style="margin-top:10px;">Cerrar caja</button>
                        </form>
                    </section>
                <?php endif; ?>

                <section class="seccion-panel reveal admin-seccion">
                    <div class="encabezado-seccion">
                        <div><p class="etiqueta">Autorizaciones</p><h2>Mis solicitudes al gerente</h2></div>
                    </div>
                    <?php if ($solicitudes): ?>
                        <div class="admin-tabla-cuentas">
                            <?php foreach ($solicitudes as $solicitud): ?>
                                <div class="admin-fila-cuenta">
                                    <div>
                                        <strong><?= escapar(ucfirst($solicitud['tipo_operacion'])) ?> · $<?= number_format((float) $solicitud['monto'], 2, '.', ',') ?></strong>
                                        <span>Cuenta •••• <?= escapar(substr($solicitud['numero_cuenta'], -4)) ?> · <?= escapar(date('d/m/Y H:i', strtotime($solicitud['fecha_solicitud']))) ?></span>
                                    </div>
                                    <span class="admin-estado <?= $solicitud['estado'] === 'aprobada' ? 'admin-estado-activa' : ($solicitud['estado'] === 'pendiente' ? '' : 'admin-estado-bloqueada') ?>"><?= escapar(ucfirst($solicitud['estado'])) ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <p class="mensaje-vacio">No has enviado solicitudes de autorización.</p>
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
