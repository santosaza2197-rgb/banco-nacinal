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

$usuario_id = (int) $_SESSION['usuario_id'];
require_once __DIR__ . '/conexion.php';

$error = '';
$exito = isset($_GET['estado']) && $_GET['estado'] === 'exito';

// Cambiar el estado solo si la tarjeta pertenece al usuario de la sesión.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $tarjeta_id = filter_input(INPUT_POST, 'tarjeta_id', FILTER_VALIDATE_INT);
    $nuevo_estado = filter_input(INPUT_POST, 'nuevo_estado', FILTER_VALIDATE_INT);

    if (!$tarjeta_id || !in_array($nuevo_estado, [0, 1], true)) {
        $error = 'La tarjeta seleccionada no es válida.';
    } else {
        $actualizar = $conexion->prepare(
            'UPDATE tarjetas AS t
             INNER JOIN cuentas AS c ON c.id = t.cuenta_id
             SET t.activa = ?
             WHERE t.id = ? AND c.usuario_id = ?'
        );
        $actualizar->bind_param('iii', $nuevo_estado, $tarjeta_id, $usuario_id);
        $actualizar->execute();
        $actualizo = $actualizar->affected_rows > 0;
        $actualizar->close();

        if ($actualizo) {
            header('Location: tarjetas.php?estado=exito');
            exit;
        }

        $error = 'No se pudo actualizar la tarjeta.';
    }
}

// Obtener únicamente tarjetas vinculadas a cuentas del usuario conectado.
$consulta_tarjetas = $conexion->prepare(
    'SELECT t.id, t.numero_tarjeta, t.tipo, t.fecha_vencimiento, t.activa,
            c.numero_cuenta, c.tipo_cuenta
     FROM tarjetas AS t
     INNER JOIN cuentas AS c ON c.id = t.cuenta_id
     WHERE c.usuario_id = ?
     ORDER BY t.id DESC'
);
$consulta_tarjetas->bind_param('i', $usuario_id);
$consulta_tarjetas->execute();
$tarjetas = $consulta_tarjetas->get_result()->fetch_all(MYSQLI_ASSOC);
$consulta_tarjetas->close();

function escapar($valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mis tarjetas</title>
    <link rel="stylesheet" href="principal.css">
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
                <a class="nav-enlace" href="pagar_servicio.php"><span class="icono icono-documento"></span>Pagar servicios</a>
                <a class="nav-enlace activo" href="tarjetas.php"><span class="icono icono-tarjeta"></span>Mis tarjetas</a>
                <a class="nav-enlace" href="prestamos.php"><span class="icono icono-prestamo"></span>Préstamos</a>
            </nav>
        </aside>

        <div class="contenido-app">
            <main class="contenedor">
                <section class="panel-pagina">
                    <div class="panel-pagina-header">
                        <div>
                            <p class="etiqueta">Productos</p>
                            <h1>Mis tarjetas</h1>
                        </div>
                        <span class="mini-estado mini-estado-verde"><?= count($tarjetas) ?> tarjeta(s)</span>
                    </div>

                    <?php if ($exito): ?><p class="mensaje-exito" role="status">Estado de tarjeta actualizado.</p><?php endif; ?>
                    <?php if ($error): ?><p class="mensaje-error" role="alert"><?= escapar($error) ?></p><?php endif; ?>

                    <?php if ($tarjetas): ?>
                        <div class="tarjetas-lista">
                            <?php foreach ($tarjetas as $tarjeta): ?>
                                <?php $numero = preg_replace('/\D+/', '', (string) $tarjeta['numero_tarjeta']); ?>
                                <article class="tarjeta-item">
                                    <div class="tarjeta-ppal">
                                        <div class="card-top">
                                            <span class="card-banco">Banco Nacional · <?= escapar($tarjeta['tipo']) ?></span>
                                            <span class="card-chip"></span>
                                        </div>
                                        <div class="card-number">•••• <?= escapar(substr($numero, -4)) ?></div>
                                        <div class="card-bottom">
                                            <div>
                                                <span>Cuenta</span>
                                                <strong>•••• <?= escapar(substr($tarjeta['numero_cuenta'], -4)) ?></strong>
                                            </div>
                                            <span class="card-validity"><?= escapar($tarjeta['fecha_vencimiento']) ?></span>
                                        </div>
                                    </div>
                                    <div class="tarjeta-controles">
                                        <span class="mini-estado <?= (int) $tarjeta['activa'] === 1 ? 'mini-estado-verde' : 'mini-estado-rojo' ?>">
                                            <?= (int) $tarjeta['activa'] === 1 ? 'Activa' : 'Bloqueada' ?>
                                        </span>
                                        <form method="post" action="tarjetas.php">
                                            <input type="hidden" name="tarjeta_id" value="<?= (int) $tarjeta['id'] ?>">
                                            <input type="hidden" name="nuevo_estado" value="<?= (int) $tarjeta['activa'] === 1 ? 0 : 1 ?>">
                                            <button class="boton-linea" type="submit">
                                                <?= (int) $tarjeta['activa'] === 1 ? 'Bloquear tarjeta' : 'Desbloquear tarjeta' ?>
                                            </button>
                                        </form>
                                    </div>
                                </article>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <p class="mensaje-vacio">No tienes tarjetas registradas.</p>
                    <?php endif; ?>
                </section>
            </main>
        </div>
    </div>
</body>
</html>
