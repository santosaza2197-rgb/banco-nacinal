<?php
// Todas las operaciones de esta página requieren una sesión válida.
session_start();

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

require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/monitoreo.php';
$usuario_id = (int) $_SESSION['usuario_id'];
$error = '';
$exito = isset($_GET['estado']) && $_GET['estado'] === 'exito';

function escapar($valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

// Mostrar solamente las cuentas que pertenecen al usuario conectado.
$consulta_cuentas = $conexion->prepare(
    'SELECT id, numero_cuenta, tipo_cuenta, saldo
     FROM cuentas
     WHERE usuario_id = ?
     ORDER BY fecha_apertura DESC, id DESC'
);
$consulta_cuentas->bind_param('i', $usuario_id);
$consulta_cuentas->execute();
$cuentas = $consulta_cuentas->get_result()->fetch_all(MYSQLI_ASSOC);
$consulta_cuentas->close();

$servicios = [];
$consulta_servicios = $conexion->prepare(
    'SELECT id, nombre, descripcion FROM servicios ORDER BY nombre'
);
$consulta_servicios->execute();
$servicios = $consulta_servicios->get_result()->fetch_all(MYSQLI_ASSOC);
$consulta_servicios->close();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $cuenta_id = filter_input(INPUT_POST, 'cuenta_id', FILTER_VALIDATE_INT);
    $servicio_id = filter_input(INPUT_POST, 'servicio_id', FILTER_VALIDATE_INT);
    $referencia = trim($_POST['numero_referencia'] ?? '');
    $monto_recibido = str_replace(',', '.', trim($_POST['monto'] ?? ''));
    $monto = filter_var($monto_recibido, FILTER_VALIDATE_FLOAT);

    if (!$cuenta_id || !$servicio_id || $referencia === '' || $monto === false || !is_finite((float) $monto) || $monto <= 0) {
        $error = 'Completa todos los datos con un monto válido mayor que 0.';
    } else {
        try {
            $conexion->begin_transaction();

            // Bloquear y validar la cuenta evita pagar usando una cuenta ajena.
            $consulta_cuenta = $conexion->prepare(
                'SELECT id, saldo FROM cuentas WHERE id = ? AND usuario_id = ? FOR UPDATE'
            );
            $consulta_cuenta->bind_param('ii', $cuenta_id, $usuario_id);
            $consulta_cuenta->execute();
            $cuenta = $consulta_cuenta->get_result()->fetch_assoc();
            $consulta_cuenta->close();

            $consulta_servicio = $conexion->prepare(
                'SELECT id, nombre FROM servicios WHERE id = ?'
            );
            $consulta_servicio->bind_param('i', $servicio_id);
            $consulta_servicio->execute();
            $servicio = $consulta_servicio->get_result()->fetch_assoc();
            $consulta_servicio->close();

            if (!$cuenta || !$servicio) {
                throw new RuntimeException('La cuenta o el servicio seleccionado no es válido.');
            }
            if ((float) $cuenta['saldo'] < (float) $monto) {
                throw new RuntimeException('Saldo insuficiente para pagar este servicio.');
            }

            $descontar = $conexion->prepare(
                'UPDATE cuentas SET saldo = saldo - ? WHERE id = ? AND usuario_id = ?'
            );
            $descontar->bind_param('dii', $monto, $cuenta_id, $usuario_id);
            $descontar->execute();
            $descontar->close();

            $registrar_pago = $conexion->prepare(
                'INSERT INTO pagos_servicios (cuenta_id, servicio_id, numero_referencia, monto)
                 VALUES (?, ?, ?, ?)'
            );
            $registrar_pago->bind_param('iisd', $cuenta_id, $servicio_id, $referencia, $monto);
            $registrar_pago->execute();
            $registrar_pago->close();

            $tipo = 'retiro';
            $descripcion = 'Pago de ' . $servicio['nombre'] . ' - Ref. ' . $referencia;
            $registrar_transaccion = $conexion->prepare(
                'INSERT INTO transacciones (cuenta_id, tipo, monto, descripcion)
                 VALUES (?, ?, ?, ?)'
            );
            $registrar_transaccion->bind_param('isds', $cuenta_id, $tipo, $monto, $descripcion);
            $registrar_transaccion->execute();
            $transaccion_id = (int) $registrar_transaccion->insert_id;
            $registrar_transaccion->close();

            // Monitoreo AML y auditoría del pago de servicio.
            evaluar_transaccion($conexion, $transaccion_id, $cuenta_id, $tipo, (float) $monto);
            registrar_auditoria($conexion, $usuario_id, 'Pagó un servicio', 'transacciones', $transaccion_id, 'Monto: $' . number_format((float) $monto, 2) . ' - ' . $servicio['nombre']);

            $conexion->commit();
            header('Location: pagar_servicio.php?estado=exito');
            exit;
        } catch (Throwable $exception) {
            $conexion->rollback();
            $error = $exception->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pagar servicios</title>
    <link rel="stylesheet" href="principal.css?v=2">
</head>
<body>
    <div class="aplicacion">
        <aside class="barra-lateral" aria-label="Navegación principal">
            <a class="marca" href="principal.php" aria-label="Ir al inicio">
                <span class="marca-simbolo">BN</span>
                <span><strong>Banco Nacional</strong><small>Changuinola</small></span>
            </a>
            <nav class="navegacion">
                <a class="nav-enlace" href="principal.php"><span class="icono icono-casa"></span>Inicio</a>
                <a class="nav-enlace" href="transferir.php"><span class="icono icono-flecha"></span>Transferir</a>
                <a class="nav-enlace activo" href="pagar_servicio.php"><span class="icono icono-documento"></span>Pagar servicios</a>
                <a class="nav-enlace" href="tarjetas.php"><span class="icono icono-tarjeta"></span>Mis tarjetas</a>
                <a class="nav-enlace" href="prestamos.php"><span class="icono icono-prestamo"></span>Préstamos</a>
            </nav>
        </aside>

        <div class="contenido-app">
            <main class="contenedor">
                <section class="panel-pagina">
                    <div class="panel-pagina-header">
                        <div>
                            <p class="etiqueta">Operación</p>
                            <h1>Pagar servicios</h1>
                        </div>
                        <span class="mini-estado mini-estado-azul">Seguro</span>
                    </div>

                    <?php if ($exito): ?><p class="mensaje-exito" role="status">Pago realizado correctamente.</p><?php endif; ?>
                    <?php if ($error): ?><p class="mensaje-error" role="alert"><?= escapar($error) ?></p><?php endif; ?>

                    <?php if ($cuentas && $servicios): ?>
                        <form class="panel-formulario" method="post" action="pagar_servicio.php">
                            <label>
                                <span>Cuenta de pago</span>
                                <select name="cuenta_id" required>
                                    <option value="">Selecciona una cuenta</option>
                                    <?php foreach ($cuentas as $cuenta): ?>
                                        <option value="<?= (int) $cuenta['id'] ?>"><?= escapar($cuenta['tipo_cuenta']) ?> · •••• <?= escapar(substr($cuenta['numero_cuenta'], -4)) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label>
                                <span>Servicio</span>
                                <select name="servicio_id" required>
                                    <option value="">Selecciona un servicio</option>
                                    <?php foreach ($servicios as $servicio): ?>
                                        <option value="<?= (int) $servicio['id'] ?>"><?= escapar($servicio['nombre']) ?> · <?= escapar($servicio['descripcion']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label>
                                <span>Número de referencia</span>
                                <input name="numero_referencia" type="text" maxlength="100" placeholder="Escribe la referencia" required>
                            </label>
                            <label>
                                <span>Monto</span>
                                <input name="monto" type="number" min="0.01" step="0.01" placeholder="Escribe el monto" required>
                            </label>
                            <button class="boton-principal" type="submit">Pagar servicio</button>
                        </form>
                    <?php else: ?>
                        <p class="mensaje-vacio">No hay cuentas o servicios disponibles para realizar el pago.</p>
                    <?php endif; ?>
                </section>
            </main>
        </div>
    </div>
</body>
</html>
