<?php
session_start();

// Verificación de sesión expirada (20 minutos = 1200 segundos).
if (isset($_SESSION['ultima_actividad']) && (time() - $_SESSION['ultima_actividad'] > 1200)) {
    session_destroy();
    header('Location: loing.php?expirada=1');
    exit;
}
$_SESSION['ultima_actividad'] = time();

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['usuario_id']) || !filter_var($_SESSION['usuario_id'], FILTER_VALIDATE_INT)) {
    http_response_code(401);
    echo json_encode([
        'ok' => false,
        'mensaje' => 'No autorizado.'
    ]);
    exit;
}

require_once __DIR__ . '/conexion.php';

$usuario_id = (int) $_SESSION['usuario_id'];

function responderJson($ok, $mensaje, $datos = []) {
    echo json_encode([
        'ok' => $ok,
        'mensaje' => $mensaje,
        'datos' => $datos
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $entrada = json_decode(file_get_contents('php://input'), true);
    $categoria = trim((string) ($entrada['categoria'] ?? ''));
    $asunto = trim((string) ($entrada['asunto'] ?? ''));
    $mensaje = trim((string) ($entrada['mensaje'] ?? ''));

    // La etiqueta visible se traduce al valor del enum de la base de datos.
    $categorias_validas = [
        'Atención de cuenta' => 'cuenta',
        'Transferencias' => 'transferencias',
        'Seguridad' => 'seguridad'
    ];

    if (!isset($categorias_validas[$categoria])) {
        http_response_code(400);
        responderJson(false, 'Categoría no válida.');
    }

    if ($asunto === '' || $mensaje === '') {
        http_response_code(400);
        responderJson(false, 'Debes completar el asunto y el mensaje.');
    }

    $categoria_bd = $categorias_validas[$categoria];

    $stmt = $conexion->prepare(
        'INSERT INTO tickets_soporte (usuario_id, categoria, asunto, mensaje, estado, fecha_creacion)
         VALUES (?, ?, ?, ?, "pendiente", NOW())'
    );

    if (!$stmt) {
        http_response_code(500);
        responderJson(false, 'No se pudo preparar la consulta.');
    }

    $stmt->bind_param('isss', $usuario_id, $categoria_bd, $asunto, $mensaje);

    if (!$stmt->execute()) {
        $stmt->close();
        http_response_code(500);
        responderJson(false, 'Error al guardar el ticket.');
    }

    $stmt->close();

    responderJson(true, 'Tu solicitud fue enviada, te responderemos pronto.');
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $conexion->prepare(
        'SELECT id, categoria, asunto, mensaje, estado, fecha_creacion
         FROM tickets_soporte
         WHERE usuario_id = ?
         ORDER BY fecha_creacion DESC'
    );

    if (!$stmt) {
        http_response_code(500);
        responderJson(false, 'No se pudo preparar la consulta de tickets.');
    }

    $stmt->bind_param('i', $usuario_id);
    $stmt->execute();
    $resultado = $stmt->get_result();

    // Traducir el enum de la base de datos a la etiqueta visible.
    $etiquetas_categoria = [
        'cuenta' => 'Atención de cuenta',
        'transferencias' => 'Transferencias',
        'seguridad' => 'Seguridad'
    ];

    $tickets = [];
    while ($fila = $resultado->fetch_assoc()) {
        $tickets[] = [
            'id' => (int) $fila['id'],
            'categoria' => $etiquetas_categoria[$fila['categoria']] ?? $fila['categoria'],
            'asunto' => $fila['asunto'],
            'mensaje' => $fila['mensaje'],
            'estado' => $fila['estado'],
            'fecha_creacion' => $fila['fecha_creacion']
        ];
    }

    $stmt->close();
    responderJson(true, 'Tickets cargados.', ['tickets' => $tickets]);
}

http_response_code(405);
responderJson(false, 'Método no permitido.');
