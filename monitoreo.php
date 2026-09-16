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

// Motor de reglas AML. Se llama justo después de insertar una transacción.
// Nunca lanza excepciones: una falla del monitoreo no debe revertir la operación bancaria.
function evaluar_transaccion(
    mysqli $conexion,
    int $transaccion_id,
    int $cuenta_id,
    string $tipo,
    float $monto
): void {
    // Obtener el dueño de la cuenta y su perfil transaccional declarado.
    $consulta_dueno = $conexion->prepare(
        'SELECT u.id AS usuario_id, u.monto_mensual_esperado
         FROM cuentas AS c
         INNER JOIN usuarios AS u ON u.id = c.usuario_id
         WHERE c.id = ?
         LIMIT 1'
    );

    if (!$consulta_dueno) {
        return;
    }

    $consulta_dueno->bind_param('i', $cuenta_id);
    $consulta_dueno->execute();
    $dueno = $consulta_dueno->get_result()->fetch_assoc();
    $consulta_dueno->close();

    if (!$dueno) {
        return;
    }

    $usuario_id = (int) $dueno['usuario_id'];
    $monto_mensual_esperado = (float) $dueno['monto_mensual_esperado'];
    $alertas = [];

    // Regla 1: monto alto en una sola operación.
    if ($monto >= 10000.00) {
        $alertas[] = [
            'Monto alto',
            'Operación de $' . number_format($monto, 2) . ' igual o superior a $10,000.00.',
            'alto'
        ];
    }

    // Regla 2: desviación frente al comportamiento histórico de la cuenta.
    $consulta_promedio = $conexion->prepare(
        'SELECT AVG(monto) AS promedio, COUNT(*) AS total
         FROM transacciones
         WHERE cuenta_id = ? AND id <> ?'
    );

    if ($consulta_promedio) {
        $consulta_promedio->bind_param('ii', $cuenta_id, $transaccion_id);
        $consulta_promedio->execute();
        $historial = $consulta_promedio->get_result()->fetch_assoc();
        $consulta_promedio->close();

        if (
            $historial
            && (int) $historial['total'] >= 5
            && (float) $historial['promedio'] > 0
            && $monto > 3 * (float) $historial['promedio']
        ) {
            $alertas[] = [
                'Desviación de comportamiento',
                'Monto de $' . number_format($monto, 2)
                    . ' supera 3 veces el promedio histórico ($'
                    . number_format((float) $historial['promedio'], 2) . ').',
                'medio'
            ];
        }
    }

    // Regla 3: frecuencia inusual de operaciones en la cuenta.
    $consulta_frecuencia = $conexion->prepare(
        'SELECT
            SUM(CASE WHEN fecha >= DATE_SUB(NOW(), INTERVAL 1 HOUR) THEN 1 ELSE 0 END) AS ultima_hora,
            SUM(CASE WHEN fecha >= DATE_SUB(NOW(), INTERVAL 24 HOUR) THEN 1 ELSE 0 END) AS ultimas_24h
         FROM transacciones
         WHERE cuenta_id = ?'
    );

    if ($consulta_frecuencia) {
        $consulta_frecuencia->bind_param('i', $cuenta_id);
        $consulta_frecuencia->execute();
        $frecuencia = $consulta_frecuencia->get_result()->fetch_assoc();
        $consulta_frecuencia->close();

        if ($frecuencia && ((int) $frecuencia['ultima_hora'] > 5 || (int) $frecuencia['ultimas_24h'] > 10)) {
            $alertas[] = [
                'Frecuencia inusual',
                'La cuenta registra ' . (int) $frecuencia['ultima_hora']
                    . ' operaciones en la última hora y ' . (int) $frecuencia['ultimas_24h']
                    . ' en las últimas 24 horas.',
                'medio'
            ];
        }
    }

    // Regla 4: exceso sobre el perfil transaccional declarado por el cliente.
    if ($monto_mensual_esperado > 0) {
        $consulta_mes = $conexion->prepare(
            'SELECT COALESCE(SUM(monto), 0) AS total_mes
             FROM transacciones
             WHERE cuenta_id = ?
               AND MONTH(fecha) = MONTH(CURDATE())
               AND YEAR(fecha) = YEAR(CURDATE())'
        );

        if ($consulta_mes) {
            $consulta_mes->bind_param('i', $cuenta_id);
            $consulta_mes->execute();
            $mes = $consulta_mes->get_result()->fetch_assoc();
            $consulta_mes->close();

            if ($mes && (float) $mes['total_mes'] > $monto_mensual_esperado) {
                $alertas[] = [
                    'Exceso sobre perfil declarado',
                    'El acumulado del mes ($' . number_format((float) $mes['total_mes'], 2)
                        . ') supera el monto mensual esperado declarado ($'
                        . number_format($monto_mensual_esperado, 2) . ').',
                    'alto'
                ];
            }
        }
    }

    // Registrar cada alerta generada sin interrumpir la operación bancaria.
    foreach ($alertas as [$tipo_alerta, $descripcion, $nivel_riesgo]) {
        $insertar_alerta = $conexion->prepare(
            'INSERT INTO alertas (transaccion_id, cuenta_id, usuario_id, tipo_alerta, descripcion, nivel_riesgo, estado)
             VALUES (?, ?, ?, ?, ?, ?, "pendiente")'
        );

        if (!$insertar_alerta) {
            continue;
        }

        $insertar_alerta->bind_param('iiisss', $transaccion_id, $cuenta_id, $usuario_id, $tipo_alerta, $descripcion, $nivel_riesgo);
        $insertar_alerta->execute();
        $insertar_alerta->close();
    }
}

// Screening de listas PEP/sanciones contra la tabla local lista_pep.
// Devuelve true si hubo coincidencia y genera una alerta de riesgo alto.
// Si la tabla lista_pep no existe todavía, devuelve false sin interrumpir el flujo.
function verificar_lista_pep(
    mysqli $conexion,
    int $usuario_id,
    string $nombre_completo
): bool {
    $nombre_normalizado = trim((string) preg_replace('/\s+/', ' ', $nombre_completo));

    if ($nombre_normalizado === '') {
        return false;
    }

    // La colación utf8mb4_general_ci hace la comparación insensible a mayúsculas y acentos.
    $consulta_lista = $conexion->prepare(
        'SELECT id, nombre_completo, tipo FROM lista_pep WHERE nombre_completo = ? LIMIT 1'
    );

    if (!$consulta_lista) {
        return false;
    }

    $consulta_lista->bind_param('s', $nombre_normalizado);
    $consulta_lista->execute();
    $coincidencia = $consulta_lista->get_result()->fetch_assoc();
    $consulta_lista->close();

    if (!$coincidencia) {
        return false;
    }

    $tipo_alerta = 'Coincidencia ' . $coincidencia['tipo'];
    $descripcion = 'El nombre "' . $nombre_normalizado . '" coincide con la lista '
        . $coincidencia['tipo'] . ' (registro #' . (int) $coincidencia['id'] . ').';

    $insertar_alerta = $conexion->prepare(
        'INSERT INTO alertas (transaccion_id, cuenta_id, usuario_id, tipo_alerta, descripcion, nivel_riesgo, estado)
         VALUES (NULL, NULL, ?, ?, ?, "alto", "pendiente")'
    );

    if ($insertar_alerta) {
        $insertar_alerta->bind_param('iss', $usuario_id, $tipo_alerta, $descripcion);
        $insertar_alerta->execute();
        $insertar_alerta->close();
    }

    return true;
}