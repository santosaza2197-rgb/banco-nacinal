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

// Solo rol cajero (tabla `usuarios.rol` ya ampliada con 'cajero' y 'gerente').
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

// Umbrales que requieren autorización del gerente.
$limite_retiro = 3000.00;
$limite_transferencia = 5000.00;

$mensaje = '';
$mensaje_tipo = 'ok'; // 'ok' o 'error'

// Caja abierta del cajero (solo puede haber una a la vez).
function caja_abierta(mysqli $conexion, int $cajero_id): ?array
{
    $consulta = $conexion->prepare(
        'SELECT id, monto_inicial, fecha_apertura
         FROM caja_diaria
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

// Totales del turno: depósitos y retiros de ventanilla desde la apertura.
// Se identifican por la descripción que este mismo panel escribe en `transacciones`.
function totales_turno(mysqli $conexion, string $fecha_apertura): array
{
    $totales = ['depositos' => 0.0, 'retiros' => 0.0];
    $consulta = $conexion->prepare(
        "SELECT tipo, COALESCE(SUM(monto), 0) AS total
         FROM transacciones
         WHERE fecha >= ? AND descripcion LIKE '%ventanilla%'
         GROUP BY tipo"
    );

    if (!$consulta) {
        return $totales;
    }

    $consulta->bind_param('s', $fecha_apertura);
    $consulta->execute();
    $filas = $consulta->get_result()->fetch_all(MYSQLI_ASSOC);
    $consulta->close();

    foreach ($filas as $fila) {
        if ($fila['tipo'] === 'deposito') {
            $totales['depositos'] = (float) $fila['total'];
        } elseif ($fila['tipo'] === 'retiro') {
            $totales['retiros'] = (float) $fila['total'];
        }
    }

    return $totales;
}

// ---------------------------------------------------------------
// Acción: apertura de caja con el monto inicial del turno.
// ---------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'abrir_caja') {
    $inicial_recibido = str_replace(',', '.', trim($_POST['monto_inicial'] ?? ''));
    $monto_inicial = filter_var($inicial_recibido, FILTER_VALIDATE_FLOAT);

    if ($monto_inicial === false || !is_finite((float) $monto_inicial) || $monto_inicial < 0) {
        $mensaje = 'Escribe un monto inicial válido (0 o mayor).';
        $mensaje_tipo = 'error';
    } elseif (caja_abierta($conexion, $cajero_id)) {
        $mensaje = 'Ya tienes una caja abierta. Debes cerrarla antes de abrir otra.';
        $mensaje_tipo = 'error';
    } else {
        $abrir = $conexion->prepare(
            'INSERT INTO caja_diaria (cajero_id, monto_inicial) VALUES (?, ?)'
        );
        $abrir->bind_param('id', $cajero_id, $monto_inicial);
        if ($abrir->execute()) {
            $nueva_caja_id = (int) $abrir->insert_id;
            registrar_auditoria($conexion, $cajero_id, 'Abrió su caja diaria', 'caja_diaria', $nueva_caja_id, 'Monto inicial: $' . number_format((float) $monto_inicial, 2));
            $mensaje = 'Caja abierta correctamente.';
        } else {
            $mensaje = 'No se pudo abrir la caja. Inténtalo nuevamente.';
            $mensaje_tipo = 'error';
        }
        $abrir->close();
    }
}

// ---------------------------------------------------------------
// Acción: depósito o retiro en efectivo a la cuenta de un cliente.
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
                'SELECT c.id, c.saldo, c.estado, c.numero_cuenta, u.id AS cliente_id,
                        CONCAT(u.nombre, " ", u.apellido) AS cliente_nombre
                 FROM cuentas AS c
                 INNER JOIN usuarios AS u ON u.id = c.usuario_id
                 WHERE c.numero_cuenta = ? FOR UPDATE'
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
            $detalle_cliente = 'Cliente: ' . $cuenta['cliente_nombre'] . ' - Cuenta ' . $cuenta['numero_cuenta'];

            // Montos grandes: no se ejecutan, quedan pendientes del gerente.
            $requiere_autorizacion = ($tipo_operacion === 'retiro' && (float) $monto > $limite_retiro)
                || ($tipo_operacion === 'transferencia_enviada' && (float) $monto > $limite_transferencia);

            if ($requiere_autorizacion) {
                $solicitar = $conexion->prepare(
                    'INSERT INTO operaciones_pendientes (cajero_id, cuenta_id, tipo, monto)
                     VALUES (?, ?, ?, ?)'
                );
                if (!$solicitar) {
                    throw new RuntimeException('El módulo de autorizaciones no está disponible todavía.');
                }
                $solicitar->bind_param('iisd', $cajero_id, $cuenta_id, $tipo_operacion, $monto);
                $solicitar->execute();
                $pendiente_id = (int) $solicitar->insert_id;
                $solicitar->close();

                registrar_auditoria($conexion, $cajero_id, 'Solicitó autorización para un ' . $tipo_operacion . ' grande', 'operaciones_pendientes', $pendiente_id, 'Monto: $' . number_format((float) $monto, 2) . ' - ' . $detalle_cliente);

                $conexion->commit();
                $mensaje = 'Esta operación necesita autorización del gerente. Quedó registrada como pendiente.';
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

                // Monitoreo AML y auditoría: el que procesó fue el cajero, el cliente va en el detalle.
                evaluar_transaccion($conexion, $transaccion_id, $cuenta_id, $tipo_operacion, (float) $monto);
                registrar_auditoria($conexion, $cajero_id, 'Registró un ' . $tipo_operacion . ' en ventanilla', 'transacciones', $transaccion_id, 'Monto: $' . number_format((float) $monto, 2) . ' - ' . $detalle_cliente);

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
// Acción: cierre de caja con el efectivo físico contado.
// ---------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'cerrar_caja') {
    $final_recibido = str_replace(',', '.', trim($_POST['monto_final'] ?? ''));
    $monto_final = filter_var($final_recibido, FILTER_VALIDATE_FLOAT);
    $caja = caja_abierta($conexion, $cajero_id);

    if (!$caja) {
        $mensaje = 'No tienes una caja abierta para cerrar.';
        $mensaje_tipo = 'error';
    } elseif ($monto_final === false || !is_finite((float) $monto_final) || $monto_final < 0) {
        $mensaje = 'Escribe el efectivo físico contado al cierre (0 o mayor).';
        $mensaje_tipo = 'error';
    } else {
        $caja_id = (int) $caja['id'];
        $totales = totales_turno($conexion, (string) $caja['fecha_apertura']);
        $esperado = (float) $caja['monto_inicial'] + $totales['depositos'] - $totales['retiros'];
        $diferencia = round((float) $monto_final - $esperado, 2);

        $cerrar = $conexion->prepare(
            'UPDATE caja_diaria
             SET monto_final = ?, fecha_cierre = NOW(), diferencia = ?, estado = "cerrada"
             WHERE id = ? AND estado = "abierta"'
        );
        $cerrar->bind_param('ddi', $monto_final, $diferencia, $caja_id);
        if ($cerrar->execute() && $cerrar->affected_rows > 0) {
            registrar_auditoria($conexion, $cajero_id, 'Cerró su caja diaria', 'caja_diaria', $caja_id, 'Declarado: $' . number_format((float) $monto_final, 2) . ' - Esperado: $' . number_format($esperado, 2) . ' - Diferencia: $' . number_format($diferencia, 2));
            $mensaje = 'Caja cerrada. Diferencia: $' . number_format($diferencia, 2) . '.';
        } else {
            $mensaje = 'No se pudo cerrar la caja. Inténtalo nuevamente.';
            $mensaje_tipo = 'error';
        }
        $cerrar->close();
    }
}

// ---------------------------------------------------------------
// Datos para mostrar: caja actual, búsqueda de cliente y pendientes.
// ---------------------------------------------------------------
$caja_actual = caja_abierta($conexion, $cajero_id);
$totales_actuales = $caja_actual
    ? totales_turno($conexion, (string) $caja_actual['fecha_apertura'])
    : ['depositos' => 0.0, 'retiros' => 0.0];
$efectivo_esperado = $caja_actual
    ? (float) $caja_actual['monto_inicial'] + $totales_actuales['depositos'] - $totales_actuales['retiros']
    : 0.0;

$busqueda = trim($_GET['q'] ?? '');
$cliente_encontrado = null;
if ($busqueda !== '') {
    $consulta_busqueda = $conexion->prepare(
        'SELECT u.id, u.nombre, u.apellido, u.cedula, u.correo
         FROM usuarios AS u
         LEFT JOIN cuentas AS c ON c.usuario_id = u.id
         WHERE u.cedula = ? OR c.numero_cuenta = ?
         LIMIT 1'
    );
    if ($consulta_busqueda) {
        $consulta_busqueda->bind_param('ss', $busqueda, $busqueda);
        $consulta_busqueda->execute();
        $cliente_encontrado = $consulta_busqueda->get_result()->fetch_assoc();
        $consulta_busqueda->close();
    }

    if ($cliente_encontrado) {
        $consulta_cuentas_cliente = $conexion->prepare(
            'SELECT id, numero_cuenta, tipo_cuenta, saldo, estado
             FROM cuentas WHERE usuario_id = ? ORDER BY id'
        );
        $cliente_id = (int) $cliente_encontrado['id'];
        $consulta_cuentas_cliente->bind_param('i', $cliente_id);
        $consulta_cuentas_cliente->execute();
        $cliente_encontrado['cuentas'] = $consulta_cuentas_cliente->get_result()->fetch_all(MYSQLI_ASSOC);
        $consulta_cuentas_cliente->close();
    }
}

$pendientes = [];
$consulta_pendientes = $conexion->prepare(
    'SELECT p.id, p.tipo, p.monto, p.estado, p.fecha_solicitud, c.numero_cuenta
     FROM operaciones_pendientes AS p
     INNER JOIN cuentas AS c ON c.id = p.cuenta_id
     WHERE p.cajero_id = ?
     ORDER BY p.id DESC
     LIMIT 10'
);
if ($consulta_pendientes) {
    $consulta_pendientes->bind_param('i', $cajero_id);
    $consulta_pendientes->execute();
    $pendientes = $consulta_pendientes->get_result()->fetch_all(MYSQLI_ASSOC);
    $consulta_pendientes->close();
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
            <a class="marca" href="caja.php" aria-label="Ir al panel del cajero">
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
                <a class="nav-enlace activo" href="caja.php">Caja y operaciones</a>
            </nav>
            <form class="formulario-salida" method="POST" action="caja.php">
                <button class="salir-lateral" type="submit" name="cerrar_sesion" value="1">Cerrar sesión</button>
            </form>
        </aside>

        <div class="contenido-app">
            <div class="contenedor">
                <section class="bienvenida reveal" style="min-height:auto; padding:26px 30px;">
                    <div class="bienvenida-contenido">
                        <p class="etiqueta">Ventanilla</p>
                        <h1 style="font-size:1.8rem;">Panel del cajero</h1>
                        <p>Abre tu caja, busca clientes, registra depósitos y retiros, y cierra tu caja al final del día.</p>
                    </div>
                </section>

                <?php if ($mensaje): ?>
                    <p class="admin-mensaje admin-mensaje-<?= $mensaje_tipo === 'error' ? 'error' : 'ok' ?>"><?= escapar($mensaje) ?></p>
                <?php endif; ?>

                <section class="admin-resumen reveal">
                    <div class="admin-tarjeta-resumen"><span>Estado de caja</span><strong><?= $caja_actual ? 'Abierta' : 'Cerrada' ?></strong></div>
                    <div class="admin-tarjeta-resumen"><span>Depósitos del día</span><strong>$<?= number_format($totales_actuales['depositos'], 2, '.', ',') ?></strong></div>
                    <div class="admin-tarjeta-resumen"><span>Retiros del día</span><strong>$<?= number_format($totales_actuales['retiros'], 2, '.', ',') ?></strong></div>
                    <div class="admin-tarjeta-resumen"><span>Efectivo esperado</span><strong>$<?= number_format($efectivo_esperado, 2, '.', ',') ?></strong></div>
                </section>

                <?php if (!$caja_actual): ?>
                    <section class="seccion-panel reveal admin-seccion">
                        <div class="encabezado-seccion">
                            <div><p class="etiqueta">Inicio del día</p><h2>Abrir caja</h2></div>
                        </div>
                        <form method="POST" action="caja.php" class="admin-form-crear">
                            <input type="hidden" name="accion" value="abrir_caja">
                            <div class="admin-form-fila">
                                <label>Monto inicial (efectivo con el que empieza el turno)<input type="text" name="monto_inicial" value="0.00" required></label>
                            </div>
                            <button class="btn-primary" type="submit" style="margin-top:10px;">Abrir caja</button>
                        </form>
                    </section>
                <?php else: ?>
                    <section class="seccion-panel reveal admin-seccion">
                        <div class="encabezado-seccion">
                            <div><p class="etiqueta">Clientes</p><h2>Buscar cliente</h2></div>
                        </div>
                        <form method="GET" action="caja.php" class="admin-form-crear">
                            <div class="admin-form-fila">
                                <label>Cédula o número de cuenta<input type="search" name="q" value="<?= escapar($busqueda) ?>" placeholder="Ej. 1-759-1352 o BN000001234"></label>
                            </div>
                            <button class="btn-secondary" type="submit" style="margin-top:10px;">Buscar</button>
                        </form>
                        <?php if ($busqueda !== ''): ?>
                            <?php if ($cliente_encontrado): ?>
                                <div class="admin-tabla-cuentas" style="margin-top:14px;">
                                    <div class="admin-fila-cuenta">
                                        <div>
                                            <strong><?= escapar($cliente_encontrado['nombre'] . ' ' . $cliente_encontrado['apellido']) ?></strong>
                                            <span><?= escapar($cliente_encontrado['correo']) ?> · Cédula: <?= escapar($cliente_encontrado['cedula']) ?></span>
                                        </div>
                                    </div>
                                    <?php foreach ($cliente_encontrado['cuentas'] as $cuenta_cliente): ?>
                                        <div class="admin-fila-cuenta">
                                            <div>
                                                <strong><?= escapar($cuenta_cliente['tipo_cuenta']) ?> · <?= escapar($cuenta_cliente['numero_cuenta']) ?></strong>
                                                <span>Saldo disponible</span>
                                            </div>
                                            <span class="admin-saldo">$<?= number_format((float) $cuenta_cliente['saldo'], 2, '.', ',') ?></span>
                                            <span class="admin-estado <?= $cuenta_cliente['estado'] === 'activa' ? 'admin-estado-activa' : 'admin-estado-bloqueada' ?>"><?= $cuenta_cliente['estado'] === 'activa' ? 'Activa' : 'Bloqueada' ?></span>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <p class="mensaje-vacio">No se encontró ningún cliente con ese dato.</p>
                            <?php endif; ?>
                        <?php endif; ?>
                    </section>

                    <section class="seccion-panel reveal admin-seccion">
                        <div class="encabezado-seccion">
                            <div><p class="etiqueta">Operación de ventanilla</p><h2>Registrar depósito o retiro</h2></div>
                        </div>
                        <form method="POST" action="caja.php" class="admin-form-crear">
                            <input type="hidden" name="accion" value="operacion">
                            <div class="admin-form-fila">
                                <label>Número de cuenta del cliente<input type="text" name="numero_cuenta" value="<?= escapar($busqueda !== '' && $cliente_encontrado && count($cliente_encontrado['cuentas']) === 1 ? $cliente_encontrado['cuentas'][0]['numero_cuenta'] : '') ?>" placeholder="Ej. BN000001234" required></label>
                                <label>Tipo de operación
                                    <select name="tipo_operacion">
                                        <option value="deposito">Depósito</option>
                                        <option value="retiro">Retiro</option>
                                    </select>
                                </label>
                                <label>Monto<input type="text" name="monto" placeholder="0.00" required></label>
                            </div>
                            <button class="btn-primary" type="submit" style="margin-top:10px;">Registrar operación</button>
                            <small>Los retiros mayores a $<?= number_format($limite_retiro, 2, '.', ',') ?> necesitan autorización del gerente.</small>
                        </form>
                    </section>

                    <section class="seccion-panel reveal admin-seccion">
                        <div class="encabezado-seccion">
                            <div><p class="etiqueta">Fin del día</p><h2>Cerrar caja</h2></div>
                        </div>
                        <form method="POST" action="caja.php" class="admin-form-crear" data-confirmar="¿Confirmas el cierre de caja? No podrás registrar más operaciones hasta abrir una nueva.">
                            <input type="hidden" name="accion" value="cerrar_caja">
                            <div class="admin-form-fila">
                                <label>Efectivo físico contado<input type="text" name="monto_final" placeholder="0.00" required></label>
                            </div>
                            <button class="btn-secondary" type="submit" style="margin-top:10px;">Cerrar caja</button>
                        </form>
                    </section>
                <?php endif; ?>

                <section class="seccion-panel reveal admin-seccion">
                    <div class="encabezado-seccion">
                        <div><p class="etiqueta">Autorizaciones</p><h2>Mis operaciones pendientes</h2></div>
                    </div>
                    <?php if ($pendientes): ?>
                        <div class="admin-tabla-cuentas">
                            <?php foreach ($pendientes as $pendiente): ?>
                                <div class="admin-fila-cuenta">
                                    <div>
                                        <strong><?= escapar(ucfirst($pendiente['tipo'])) ?> · $<?= number_format((float) $pendiente['monto'], 2, '.', ',') ?></strong>
                                        <span>Cuenta •••• <?= escapar(substr($pendiente['numero_cuenta'], -4)) ?> · <?= escapar(date('d/m/Y H:i', strtotime($pendiente['fecha_solicitud']))) ?></span>
                                    </div>
                                    <span class="admin-estado <?= $pendiente['estado'] === 'aprobada' ? 'admin-estado-activa' : ($pendiente['estado'] === 'pendiente' ? '' : 'admin-estado-bloqueada') ?>"><?= escapar(ucfirst($pendiente['estado'])) ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <p class="mensaje-vacio">No tienes operaciones pendientes de autorización.</p>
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
