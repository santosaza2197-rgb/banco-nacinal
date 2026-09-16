<?php
// Activación automática de tarjetas: pendiente -> activa 24h después de la asignación.
// Uso 1 (job programado en Windows): schtasks /create /tn "BancoActivarTarjetas" /tr "C:\xampp\php\php.exe \"C:\xampp\htdocs\banco nacional\activar_tarjetas.php\"" /sc HOURLY
// Uso 2 (activación diferida): require + activar_tarjetas_pendientes($conexion) al inicio de tarjetas.php / admin_tarjetas.php.

function activar_tarjetas_pendientes(mysqli $conexion, ?int $cambiado_por = null): int
{
    $activadas = 0;

    $consulta = $conexion->prepare(
        'SELECT id FROM tarjetas
         WHERE estado_activacion = "pendiente" AND fecha_activacion_programada <= NOW()'
    );
    if (!$consulta) {
        return 0;
    }
    $consulta->execute();
    $pendientes = $consulta->get_result()->fetch_all(MYSQLI_ASSOC);
    $consulta->close();

    foreach ($pendientes as $fila) {
        $tarjeta_id = (int) $fila['id'];
        try {
            $conexion->begin_transaction();

            $actualizar = $conexion->prepare(
                'UPDATE tarjetas
                 SET estado_activacion = "activa", activa = 1, fecha_activacion = NOW()
                 WHERE id = ? AND estado_activacion = "pendiente"'
            );
            $actualizar->bind_param('i', $tarjeta_id);
            $actualizar->execute();
            $cambio = $actualizar->affected_rows > 0;
            $actualizar->close();

            if ($cambio) {
                $historial = $conexion->prepare(
                    'INSERT INTO tarjeta_historial (tarjeta_id, estado_anterior, estado_nuevo, cambiado_por, detalle)
                     VALUES (?, "pendiente", "activa", ?, "Activación automática a las 24 horas de la asignación.")'
                );
                $historial->bind_param('ii', $tarjeta_id, $cambiado_por);
                $historial->execute();
                $historial->close();
                $activadas++;
            }

            $conexion->commit();
        } catch (Throwable $exception) {
            $conexion->rollback();
        }
    }

    return $activadas;
}

// Ejecución directa por CLI (job programado). No hace nada si se incluye desde otra página.
if (PHP_SAPI === 'cli' && realpath($_SERVER['argv'][0] ?? '') === __FILE__) {
    require_once __DIR__ . '/conexion.php';
    $total = activar_tarjetas_pendientes($conexion, null);
    echo 'Tarjetas activadas: ' . $total . PHP_EOL;
}
