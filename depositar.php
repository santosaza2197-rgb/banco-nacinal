<?php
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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $cuenta_id = filter_input(INPUT_POST, 'cuenta_id', FILTER_VALIDATE_INT);
    $monto_recibido = str_replace(',', '.', trim($_POST['monto'] ?? ''));
    $monto = filter_var($monto_recibido, FILTER_VALIDATE_FLOAT);

    if (!$cuenta_id || $monto === false || !is_finite((float) $monto) || $monto <= 0) {
        $error = 'Escribe un monto válido mayor que 0 y selecciona una cuenta.';
    } else {
        try {
            $conexion->begin_transaction();

            $consulta_cuenta = $conexion->prepare(
                'SELECT id FROM cuentas WHERE id = ? AND usuario_id = ? FOR UPDATE'
            );
            $consulta_cuenta->bind_param('ii', $cuenta_id, $usuario_id);
            $consulta_cuenta->execute();
            $cuenta_valida = $consulta_cuenta->get_result()->fetch_assoc();
            $consulta_cuenta->close();

            if (!$cuenta_valida) {
                throw new RuntimeException('La cuenta seleccionada no es válida.');
            }

            $actualizar_saldo = $conexion->prepare(
                'UPDATE cuentas SET saldo = saldo + ? WHERE id = ? AND usuario_id = ?'
            );
            $actualizar_saldo->bind_param('dii', $monto, $cuenta_id, $usuario_id);
            $actualizar_saldo->execute();
            $actualizar_saldo->close();

            $registrar = $conexion->prepare(
                'INSERT INTO transacciones (cuenta_id, tipo, monto, descripcion) VALUES (?, ?, ?, ?)'
            );
            $tipo = 'deposito';
            $descripcion = 'Depósito realizado';
            $registrar->bind_param('isds', $cuenta_id, $tipo, $monto, $descripcion);
            $registrar->execute();
            $transaccion_id = (int) $registrar->insert_id;
            $registrar->close();

            // Monitoreo AML y auditoría del depósito.
            evaluar_transaccion($conexion, $transaccion_id, $cuenta_id, $tipo, (float) $monto);
            registrar_auditoria($conexion, $usuario_id, 'Realizó un depósito', 'transacciones', $transaccion_id, 'Monto: $' . number_format((float) $monto, 2));

            $conexion->commit();
            header('Location: depositar.php?estado=exito');
            exit;
        } catch (Throwable $exception) {
            $conexion->rollback();
            $error = 'No se pudo realizar el depósito. Inténtalo nuevamente.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Depositar</title>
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
                <a class="nav-enlace activo" href="depositar.php"><span class="icono icono-mas"></span>Depositar</a>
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
                            <h1>Depósito</h1>
                        </div>
                        <span class="mini-estado mini-estado-verde">Rápido</span>
                    </div>

                    <?php if ($exito): ?><p class="mensaje-exito" role="status">Depósito realizado correctamente.</p><?php endif; ?>
                    <?php if ($error): ?><p class="mensaje-error" role="alert"><?= escapar($error) ?></p><?php endif; ?>

                    <?php if ($cuentas): ?>
                        <form class="panel-formulario" method="post" action="depositar.php">
                            <label>
                                <span>Cuenta para depositar</span>
                                <select name="cuenta_id" required>
                                    <option value="">Selecciona una cuenta</option>
                                    <?php foreach ($cuentas as $cuenta): ?>
                                        <option value="<?= (int) $cuenta['id'] ?>"><?= escapar($cuenta['tipo_cuenta']) ?> · •••• <?= escapar(substr($cuenta['numero_cuenta'], -4)) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label>
                                <span>Monto a depositar</span>
                                <input name="monto" type="number" min="0.01" step="0.01" placeholder="Escribe el monto a depositar" required>
                            </label>
                            <button class="boton-principal" type="submit">Confirmar depósito</button>
                        </form>
                    <?php else: ?>
                        <p class="mensaje-vacio">No tienes cuentas disponibles para recibir el depósito.</p>
                    <?php endif; ?>
                </section>
            </main>
        </div>
    </div>
</body>
</html>
