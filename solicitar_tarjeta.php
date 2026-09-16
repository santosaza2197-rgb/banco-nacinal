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

function escapar($valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

$mensaje = '';
$mensaje_tipo = 'ok';

// Catálogo de tipos (agrupados por categoría para el formulario).
$tipos = [];
$consulta_tipos = $conexion->prepare(
    'SELECT id, codigo, nombre, categoria, requiere_cuenta, requiere_ingresos, descripcion
     FROM tipos_tarjeta ORDER BY categoria, nombre'
);
$consulta_tipos->execute();
$tipos = $consulta_tipos->get_result()->fetch_all(MYSQLI_ASSOC);
$consulta_tipos->close();
$tipos_por_id = [];
foreach ($tipos as $t) {
    $tipos_por_id[(int) $t['id']] = $t;
}

// Cuentas del cliente para asociar (solo si el tipo requiere cuenta).
$consulta_cuentas = $conexion->prepare(
    'SELECT id, numero_cuenta, tipo_cuenta, saldo FROM cuentas WHERE usuario_id = ? ORDER BY id'
);
$consulta_cuentas->bind_param('i', $usuario_id);
$consulta_cuentas->execute();
$cuentas = $consulta_cuentas->get_result()->fetch_all(MYSQLI_ASSOC);
$consulta_cuentas->close();

function guardar_documento(array $archivo, string $destino_dir, array &$errores): ?string
{
    if (!isset($archivo['error']) || $archivo['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($archivo['error'] !== UPLOAD_ERR_OK) {
        $errores[] = 'Error al subir un documento.';
        return null;
    }
    if ($archivo['size'] > 5 * 1024 * 1024) {
        $errores[] = 'Cada documento debe pesar máximo 5 MB.';
        return null;
    }
    $extension = strtolower(pathinfo($archivo['name'], PATHINFO_EXTENSION));
    if (!in_array($extension, ['pdf', 'jpg', 'jpeg', 'png'], true)) {
        $errores[] = 'Documentos permitidos: PDF, JPG o PNG.';
        return null;
    }
    if (!is_dir($destino_dir) && !mkdir($destino_dir, 0755, true)) {
        $errores[] = 'No se pudo preparar la carpeta de documentos.';
        return null;
    }
    $nombre = 'sol_' . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . $extension;
    $ruta = $destino_dir . '/' . $nombre;
    if (!move_uploaded_file($archivo['tmp_name'], $ruta)) {
        $errores[] = 'No se pudo guardar un documento.';
        return null;
    }

    return 'documentos_tarjetas/' . $nombre;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $nombre_completo = trim($_POST['nombre_completo'] ?? '');
    $cedula = trim($_POST['cedula'] ?? '');
    $tipo_cuenta = in_array($_POST['tipo_cuenta'] ?? '', ['ahorro', 'corriente'], true) ? $_POST['tipo_cuenta'] : '';
    $tipo_id = (int) ($_POST['tipo_id'] ?? 0);
    $cuenta_id = (int) ($_POST['cuenta_id'] ?? 0);
    $ingresos_recibidos = str_replace(',', '.', trim($_POST['ingresos_mensuales'] ?? ''));
    $tipo = $tipos_por_id[$tipo_id] ?? null;
    $errores = [];

    if ($nombre_completo === '' || $cedula === '' || $tipo_cuenta === '' || !$tipo) {
        $errores[] = 'Completa nombre, cédula, tipo de cuenta y tipo de tarjeta.';
    }

    $es_credito = $tipo && $tipo['categoria'] === 'credito';
    $ingresos = $ingresos_recibidos === '' ? null : filter_var($ingresos_recibidos, FILTER_VALIDATE_FLOAT);
    if ($es_credito && ($ingresos === null || $ingresos === false || $ingresos <= 0)) {
        $errores[] = 'Para tarjetas de crédito los ingresos mensuales son obligatorios.';
    }

    // Documentos: cédula siempre; ingresos solo crédito; actividad solo agropecuaria.
    $dir = __DIR__ . '/documentos_tarjetas';
    $doc_cedula = guardar_documento($_FILES['doc_cedula'] ?? [], $dir, $errores);
    if ($doc_cedula === null && empty($errores)) {
        $errores[] = 'La copia de cédula es obligatoria.';
    }
    $doc_ingresos = null;
    if ($es_credito) {
        $doc_ingresos = guardar_documento($_FILES['doc_ingresos'] ?? [], $dir, $errores);
        if ($doc_ingresos === null && empty($errores)) {
            $errores[] = 'La evidencia de ingresos es obligatoria para crédito.';
        }
    }
    $doc_agro = null;
    if ($tipo && $tipo['codigo'] === 'visa_agropecuaria') {
        $doc_agro = guardar_documento($_FILES['doc_agro'] ?? [], $dir, $errores);
        if ($doc_agro === null && empty($errores)) {
            $errores[] = 'La evidencia de actividad agropecuaria es obligatoria.';
        }
    }

    // La cuenta asociada debe pertenecer al cliente (si el tipo la requiere).
    if ($tipo && (int) $tipo['requiere_cuenta'] === 1) {
        $cuenta_valida = false;
        foreach ($cuentas as $c) {
            if ((int) $c['id'] === $cuenta_id && strtolower($c['tipo_cuenta']) === $tipo_cuenta) {
                $cuenta_valida = true;
                break;
            }
        }
        if (!$cuenta_valida) {
            $errores[] = 'Selecciona una cuenta válida de tu propiedad del tipo indicado.';
        }
    } else {
        $cuenta_id = 0;
    }

    if ($errores) {
        $mensaje = implode(' ', $errores);
        $mensaje_tipo = 'error';
    } else {
        try {
            $conexion->begin_transaction();

            $cuenta_param = $cuenta_id > 0 ? $cuenta_id : null;
            $insertar = $conexion->prepare(
                'INSERT INTO solicitudes_tarjeta (usuario_id, cuenta_id, tipo_id, nombre_completo, cedula, ingresos_mensuales)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            // bind_param no acepta NULL directo en 'i': se usa variable y tipo 'i' con null funciona en mysqli.
            $insertar->bind_param('iiissd', $usuario_id, $cuenta_param, $tipo_id, $nombre_completo, $cedula, $ingresos);
            $insertar->execute();
            $solicitud_id = (int) $insertar->insert_id;
            $insertar->close();

            $guardar_doc = $conexion->prepare(
                'INSERT INTO solicitud_documentos (solicitud_id, tipo_doc, ruta_archivo) VALUES (?, ?, ?)'
            );
            $docs = [['cedula', $doc_cedula]];
            if ($doc_ingresos) {
                $docs[] = ['ingresos', $doc_ingresos];
            }
            if ($doc_agro) {
                $docs[] = ['actividad_agropecuaria', $doc_agro];
            }
            foreach ($docs as [$tipo_doc, $ruta]) {
                $guardar_doc->bind_param('iss', $solicitud_id, $tipo_doc, $ruta);
                $guardar_doc->execute();
            }
            $guardar_doc->close();

            registrar_auditoria($conexion, $usuario_id, 'Solicitó una tarjeta', 'solicitudes_tarjeta', $solicitud_id, $tipo['nombre'] . ' - Cédula ' . $cedula);

            $conexion->commit();
            header('Location: solicitar_tarjeta.php?estado=exito');
            exit;
        } catch (Throwable $exception) {
            $conexion->rollback();
            $mensaje = 'No se pudo registrar la solicitud. Inténtalo nuevamente.';
            $mensaje_tipo = 'error';
        }
    }
}

$exito = isset($_GET['estado']) && $_GET['estado'] === 'exito';

// Solicitudes del cliente (solo lectura del estado).
$consulta_mias = $conexion->prepare(
    'SELECT s.id, s.nombre_completo, s.cedula, s.ingresos_mensuales, s.estado, s.fecha_solicitud,
            t.nombre AS tipo_nombre, t.categoria
     FROM solicitudes_tarjeta AS s
     INNER JOIN tipos_tarjeta AS t ON t.id = s.tipo_id
     WHERE s.usuario_id = ? ORDER BY s.id DESC'
);
$consulta_mias->bind_param('i', $usuario_id);
$consulta_mias->execute();
$mis_solicitudes = $consulta_mias->get_result()->fetch_all(MYSQLI_ASSOC);
$consulta_mias->close();
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Solicitar tarjeta</title>
    <link rel="stylesheet" href="principal.css?v=2">
    <link rel="stylesheet" href="admin.css">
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
                            <h1>Solicitar tarjeta</h1>
                        </div>
                        <a class="mini-estado mini-estado-azul" href="tarjetas.php" style="text-decoration:none;">Mis tarjetas</a>
                    </div>

                    <?php if ($exito): ?><p class="mensaje-exito" role="status">Solicitud enviada. Te avisaremos cuando sea revisada.</p><?php endif; ?>
                    <?php if ($mensaje): ?><p class="mensaje-<?= $mensaje_tipo === 'error' ? 'error' : 'exito' ?>" role="alert"><?= escapar($mensaje) ?></p><?php endif; ?>

                    <form class="panel-formulario" method="post" action="solicitar_tarjeta.php" enctype="multipart/form-data">
                        <label>
                            <span>Nombre completo</span>
                            <input name="nombre_completo" type="text" maxlength="150" placeholder="Como aparece en tu cédula" required>
                        </label>
                        <label>
                            <span>Número de cédula</span>
                            <input name="cedula" type="text" maxlength="20" placeholder="Ej. 1-759-1352" required>
                        </label>
                        <label>
                            <span>Tipo de cuenta asociada</span>
                            <select name="tipo_cuenta" required>
                                <option value="ahorro">Ahorro</option>
                                <option value="corriente">Corriente</option>
                            </select>
                        </label>
                        <label>
                            <span>Tipo de tarjeta solicitada</span>
                            <select name="tipo_id" id="tipo-tarjeta" required>
                                <option value="">Selecciona una tarjeta</option>
                                <optgroup label="Débito">
                                    <?php foreach ($tipos as $t): if ($t['categoria'] !== 'debito') continue; ?>
                                    <option value="<?= (int) $t['id'] ?>" data-categoria="debito" data-codigo="<?= escapar($t['codigo']) ?>" data-ingresos="<?= (int) $t['requiere_ingresos'] ?>"><?= escapar($t['nombre']) ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
                                <optgroup label="Crédito">
                                    <?php foreach ($tipos as $t): if ($t['categoria'] !== 'credito') continue; ?>
                                    <option value="<?= (int) $t['id'] ?>" data-categoria="credito" data-codigo="<?= escapar($t['codigo']) ?>" data-ingresos="<?= (int) $t['requiere_ingresos'] ?>"><?= escapar($t['nombre']) ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
                            </select>
                        </label>
                        <?php if ($cuentas): ?>
                        <label>
                            <span>Cuenta a asociar (si el tipo la requiere)</span>
                            <select name="cuenta_id">
                                <option value="0">Selecciona una cuenta</option>
                                <?php foreach ($cuentas as $c): ?>
                                <option value="<?= (int) $c['id'] ?>"><?= escapar($c['tipo_cuenta']) ?> · <?= escapar($c['numero_cuenta']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <?php endif; ?>
                        <label id="campo-ingresos" hidden>
                            <span>Ingresos mensuales (obligatorio para crédito)</span>
                            <input name="ingresos_mensuales" type="number" min="0.01" step="0.01" placeholder="Ej. 850.00">
                        </label>
                        <label>
                            <span>Copia de cédula (PDF, JPG o PNG, máx. 5 MB)</span>
                            <input name="doc_cedula" type="file" accept=".pdf,.jpg,.jpeg,.png" required>
                        </label>
                        <label id="campo-doc-ingresos" hidden>
                            <span>Evidencia de ingresos (solo crédito)</span>
                            <input name="doc_ingresos" type="file" accept=".pdf,.jpg,.jpeg,.png">
                        </label>
                        <label id="campo-doc-agro" hidden>
                            <span>Evidencia de actividad agropecuaria (solo Visa Agropecuaria)</span>
                            <input name="doc_agro" type="file" accept=".pdf,.jpg,.jpeg,.png">
                        </label>
                        <button class="boton-principal" type="submit">Enviar solicitud</button>
                    </form>
                </section>

                <section class="panel-pagina" style="margin-top:20px;">
                    <div class="panel-pagina-header">
                        <div><p class="etiqueta">Seguimiento</p><h2 style="margin:0;color:var(--azul);font-family:Georgia,serif;">Mis solicitudes</h2></div>
                    </div>
                    <?php if ($mis_solicitudes): ?>
                        <div class="admin-tabla-cuentas">
                            <?php foreach ($mis_solicitudes as $s): ?>
                                <div class="admin-fila-cuenta">
                                    <div>
                                        <strong><?= escapar($s['tipo_nombre']) ?></strong>
                                        <span>Solicitud #<?= (int) $s['id'] ?> · <?= escapar(date('d/m/Y H:i', strtotime($s['fecha_solicitud']))) ?></span>
                                    </div>
                                    <span class="admin-estado <?= $s['estado'] === 'aprobada' ? 'admin-estado-activa' : ($s['estado'] === 'pendiente' ? '' : 'admin-estado-bloqueada') ?>"><?= escapar(ucfirst($s['estado'])) ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <p class="mensaje-vacio">Aún no tienes solicitudes de tarjeta.</p>
                    <?php endif; ?>
                </section>
            </main>
        </div>
    </div>
    <script>
    // Mostrar ingresos y documentos extra solo cuando aplican al tipo elegido.
    const selTipo = document.getElementById('tipo-tarjeta');
    const campoIngresos = document.getElementById('campo-ingresos');
    const campoDocIngresos = document.getElementById('campo-doc-ingresos');
    const campoDocAgro = document.getElementById('campo-doc-agro');
    function actualizarCampos() {
        const op = selTipo.options[selTipo.selectedIndex];
        const esCredito = op && op.dataset.categoria === 'credito';
        const esAgro = op && op.dataset.codigo === 'visa_agropecuaria';
        campoIngresos.hidden = !esCredito;
        campoDocIngresos.hidden = !esCredito;
        campoDocAgro.hidden = !esAgro;
        campoIngresos.querySelector('input').required = !!esCredito;
    }
    selTipo.addEventListener('change', actualizarCampos);
    actualizarCampos();
    </script>
</body>
</html>
