<?php
// Proteger la página de perfil con la misma sesión del panel.
session_start();

if (!isset($_SESSION['usuario_id']) || !filter_var($_SESSION['usuario_id'], FILTER_VALIDATE_INT)) {
    header('Location: loing.php');
    exit;
}

require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/monitoreo.php';
$usuario_id = (int) $_SESSION['usuario_id'];
$mensaje = '';
$error = '';

// Guardar los datos editables usando una consulta preparada.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $nombre = trim($_POST['nombre'] ?? '');
    $apellido = trim($_POST['apellido'] ?? '');
    $correo = trim($_POST['correo'] ?? '');
    $telefono = trim($_POST['telefono'] ?? '');

    if ($nombre === '' || $apellido === '' || !filter_var($correo, FILTER_VALIDATE_EMAIL)) {
        $error = 'Completa nombre, apellido y un correo válido.';
    } else {
        $actualizar = $conexion->prepare(
            'UPDATE usuarios SET nombre = ?, apellido = ?, correo = ?, telefono = ? WHERE id = ?'
        );
        $actualizar->bind_param('ssssi', $nombre, $apellido, $correo, $telefono, $usuario_id);

        if ($actualizar->execute()) {
            $mensaje = 'Tus datos fueron actualizados correctamente.';
            // Screening silencioso contra la lista PEP/sanciones: no se revela el resultado al cliente.
            verificar_lista_pep($conexion, $usuario_id, $nombre . ' ' . $apellido);
        } else {
            $error = 'No fue posible actualizar tus datos.';
        }
        $actualizar->close();
    }
}

// Cargar los datos actuales para mostrarlos en el formulario.
$consulta = $conexion->prepare(
    'SELECT nombre, apellido, correo, telefono FROM usuarios WHERE id = ? LIMIT 1'
);
$consulta->bind_param('i', $usuario_id);
$consulta->execute();
$usuario = $consulta->get_result()->fetch_assoc();
$consulta->close();

if (!$usuario) {
    session_destroy();
    header('Location: loing.php');
    exit;
}

function escapar_perfil($valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

$iniciales = strtoupper(substr($usuario['nombre'], 0, 1) . substr($usuario['apellido'], 0, 1));
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Editar perfil | Banco Nacional de Changuinola</title>
    <link rel="stylesheet" href="perfil.css">
</head>
<body>
    <main class="perfil-pagina">
        <a class="volver" href="principal.php">← Volver al panel</a>
        <section class="perfil-card">
            <div class="perfil-encabezado">
                <div class="perfil-avatar-grande"><?= escapar_perfil($iniciales) ?></div>
                <div>
                    <p class="eyebrow">Configuración de cuenta</p>
                    <h1>Editar perfil</h1>
                    <p>Actualiza tus datos personales.</p>
                </div>
            </div>

            <?php if ($mensaje): ?><div class="alerta exito"><?= escapar_perfil($mensaje) ?></div><?php endif; ?>
            <?php if ($error): ?><div class="alerta error"><?= escapar_perfil($error) ?></div><?php endif; ?>

            <form method="post" action="perfil.php" class="formulario-perfil">
                <label>Nombre<input name="nombre" type="text" value="<?= escapar_perfil($usuario['nombre']) ?>" required></label>
                <label>Apellido<input name="apellido" type="text" value="<?= escapar_perfil($usuario['apellido']) ?>" required></label>
                <label>Correo electrónico<input name="correo" type="email" value="<?= escapar_perfil($usuario['correo']) ?>" required></label>
                <label>Teléfono<input name="telefono" type="tel" value="<?= escapar_perfil($usuario['telefono']) ?>"></label>
                <button type="submit">Guardar cambios</button>
            </form>
        </section>
    </main>
</body>
</html>
