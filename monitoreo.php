<?php
function registrar_auditoria(
    mysqli $conexion,
    int $usuario_id,
    string $accion,
    ?string $tabla_afectada = null,
    ?int $registro_id = null,
    ?string $detalle = null
): bool {
    $consulta = $conexion->prepare(
        'INSERT INTO auditoria (usuario_id, accion, tabla_afectada, registro_id, detalle)
         VALUES (?, ?, ?, ?, ?)'
    );

    if (!$consulta) {
        return false;
    }

    $consulta->bind_param('issis', $usuario_id, $accion, $tabla_afectada, $registro_id, $detalle);
    $resultado = $consulta->execute();
    $consulta->close();

    return $resultado;
}