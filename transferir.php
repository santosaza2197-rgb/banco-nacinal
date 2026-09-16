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
$pendiente = isset($_GET['estado']) && $_GET['estado'] === 'pendiente';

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
    $cuenta_origen = filter_input(INPUT_POST, 'cuenta_origen', FILTER_VALIDATE_INT);
    $numero_destino = trim($_POST['numero_destino'] ?? '');
    $monto_recibido = str_replace(',', '.', trim($_POST['monto'] ?? ''));
    $monto = filter_var($monto_recibido, FILTER_VALIDATE_FLOAT);

    if (!$cuenta_origen || $numero_destino === '' || $monto === false || !is_finite((float) $monto) || $monto <= 0) {
        $error = 'Completa los datos con un monto válido mayor que 0.';
    } else {
        try {
            $conexion->begin_transaction();

            $consulta_origen = $conexion->prepare(
                'SELECT id, numero_cuenta, saldo FROM cuentas WHERE id = ? AND usuario_id = ? FOR UPDATE'
            );
            $consulta_origen->bind_param('ii', $cuenta_origen, $usuario_id);
            $consulta_origen->execute();
            $origen = $consulta_origen->get_result()->fetch_assoc();
            $consulta_origen->close();

            $consulta_destino = $conexion->prepare(
                'SELECT id, numero_cuenta FROM cuentas WHERE numero_cuenta = ? FOR UPDATE'
            );
            $consulta_destino->bind_param('s', $numero_destino);
            $consulta_destino->execute();
            $destino = $consulta_destino->get_result()->fetch_assoc();
            $consulta_destino->close();

            if (!$origen || !$destino) {
                throw new RuntimeException('La cuenta de origen o destino no es válida.');
            }
            if ((int) $origen['id'] === (int) $destino['id']) {
                throw new RuntimeException('La cuenta de destino debe ser diferente.');
            }
            if ((float) $origen['saldo'] < (float) $monto) {
                throw new RuntimeException('Saldo insuficiente.');
            }

            // El límite se calcula únicamente con transferencias enviadas hoy.
            $consulta_limite = $conexion->prepare(
                "SELECT COALESCE(l.limite_diario, 5000.00) AS limite_diario,
                        COALESCE(SUM(CASE WHEN t.tipo = 'transferencia_enviada'
                            AND DATE(t.fecha) = CURDATE() THEN t.monto ELSE 0 END), 0) AS usado_hoy
                 FROM cuentas AS c
                 LEFT JOIN limites_transaccion AS l ON l.cuenta_id = c.id
                 LEFT JOIN transacciones AS t ON t.cuenta_id = c.id
                 WHERE c.id = ?
                 GROUP BY c.id, l.limite_diario"
            );
            $id_origen = (int) $origen['id'];
            $consulta_limite->bind_param('i', $id_origen);
            $consulta_limite->execute();
            $limite = $consulta_limite->get_result()->fetch_assoc();
            $consulta_limite->close();

            if (!$limite || (float) $limite['usado_hoy'] + (float) $monto > (float) $limite['limite_diario']) {
                throw new RuntimeException('La transferencia supera tu límite diario de $5,000.00.');
            }

            // Las transferencias mayores a $5,000 requieren autorización del gerente antes de procesarse.
            if ((float) $monto > 5000.00) {
                $solicitar_autorizacion = $conexion->prepare(
                    'INSERT INTO autorizaciones (tipo_operacion, cuenta_id, cuenta_destino, monto, solicitado_por)
                     VALUES ("transferencia", ?, ?, ?, ?)'
                );
                if (!$solicitar_autorizacion) {
                    throw new RuntimeException('El módulo de autorizaciones no está disponible todavía.');
                }
                $solicitar_autorizacion->bind_param('isdi', $id_origen, $numero_destino, $monto, $usuario_id);
                $solicitar_autorizacion->execute();
                $autorizacion_id = (int) $solicitar_autorizacion->insert_id;
                $solicitar_autorizacion->close();

                registrar_auditoria($conexion, $usuario_id, 'Solicitó una transferencia grande', 'autorizaciones', $autorizacion_id, 'Monto: $' . number_format((float) $monto, 2) . ' a la cuenta ' . $numero_destino);

                $conexion->commit();
                header('Location: transferir.php?estado=pendiente');
                exit;
            }

            $descontar = $conexion->prepare('UPDATE cuentas SET saldo = saldo - ? WHERE id = ?');
            $descontar->bind_param('di', $monto, $id_origen);
            $descontar->execute();
            $descontar->close();

            $acreditar = $conexion->prepare('UPDATE cuentas SET saldo = saldo + ? WHERE id = ?');
            $id_destino = (int) $destino['id'];
            $acreditar->bind_param('di', $monto, $id_destino);
            $acreditar->execute();
            $acreditar->close();

            $registrar = $conexion->prepare(
                'INSERT INTO transacciones (cuenta_id, tipo, monto, descripcion) VALUES (?, ?, ?, ?)'
            );
            $tipo_salida = 'transferencia_enviada';
            $descripcion_salida = 'Transferencia a ' . $numero_destino;
            $registrar->bind_param('isds', $id_origen, $tipo_salida, $monto, $descripcion_salida);
            $registrar->execute();
            $transaccion_enviada_id = (int) $registrar->insert_id;

            $tipo_entrada = 'transferencia_recibida';
            $descripcion_entrada = 'Transferencia recibida';
            $registrar->bind_param('isds', $id_destino, $tipo_entrada, $monto, $descripcion_entrada);
            $registrar->execute();
            $registrar->close();

            // Monitoreo AML y auditoría sobre la operación enviada.
            evaluar_transaccion($conexion, $transaccion_enviada_id, $id_origen, $tipo_salida, (float) $monto);
            registrar_auditoria($conexion, $usuario_id, 'Realizó una transferencia', 'transacciones', $transaccion_enviada_id, 'Monto: $' . number_format((float) $monto, 2) . ' a la cuenta ' . $numero_destino);

            $conexion->commit();
            header('Location: transferir.php?estado=exito');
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
    <title>Transferir</title>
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
                <a class="nav-enlace activo" href="transferir.php"><span class="icono icono-flecha"></span>Transferir</a>
                <a class="nav-enlace" href="pagar_servicio.php"><span class="icono icono-documento"></span>Pagar servicios</a>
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
                            <h1>Transferir</h1>
                        </div>
                        <span class="mini-estado mini-estado-azul">En línea</span>
                    </div>

                    <?php if ($exito): ?><p class="mensaje-exito" role="status">Transferencia realizada correctamente.</p><?php endif; ?>
                    <?php if ($pendiente): ?><p class="mensaje-exito" role="status">Tu transferencia supera $5,000.00 y quedó pendiente de autorización del gerente.</p><?php endif; ?>
                    <?php if ($error): ?><p class="mensaje-error" role="alert"><?= escapar($error) ?></p><?php endif; ?>

                    <?php if ($cuentas): ?>
                        <form class="panel-formulario" method="post" action="transferir.php">
                            <label>
                                <span>Cuenta de origen</span>
                                <select name="cuenta_origen" required>
                                    <option value="">Selecciona una cuenta</option>
                                    <?php foreach ($cuentas as $cuenta): ?>
                                        <option value="<?= (int) $cuenta['id'] ?>"><?= escapar($cuenta['tipo_cuenta']) ?> · •••• <?= escapar(substr($cuenta['numero_cuenta'], -4)) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label>
                                <span>Cuenta de destino</span>
                                <input name="numero_destino" type="text" placeholder="Escribe el número de cuenta" required>
                            </label>
                            <label>
                                <span>Monto</span>
                                <input name="monto" type="number" min="0.01" step="0.01" placeholder="Escribe el monto a transferir" required>
                            </label>
                            <button class="boton-principal" type="submit">Confirmar transferencia</button>
                        </form>
                    <?php else: ?>
                        <p class="mensaje-vacio">No tienes cuentas disponibles para transferir.</p>
                    <?php endif; ?>
                </section>
            </main>
        </div>
    </div>
</body>
</html>
