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

// Tasa anual fija definida por la política del banco.
$tasa_anual = 12.00;
$plazos_disponibles = [6, 12, 24, 36, 48];

// Calcular la tabla de amortización con el sistema francés de cuota fija.
function calcular_amortizacion(float $monto, float $tasa_anual, int $plazo_meses): array
{
    $interes_mensual = $tasa_anual / 100 / 12;
    if ($interes_mensual > 0) {
        $cuota = $monto * $interes_mensual / (1 - pow(1 + $interes_mensual, -$plazo_meses));
    } else {
        $cuota = $monto / $plazo_meses;
    }
    $cuota = round($cuota, 2);

    $filas = [];
    $saldo = $monto;
    for ($mes = 1; $mes <= $plazo_meses; $mes++) {
        $interes = round($saldo * $interes_mensual, 2);
        if ($mes === $plazo_meses) {
            // La última cuota ajusta el residuo del redondeo.
            $capital = round($saldo, 2);
            $cuota_mes = round($interes + $capital, 2);
        } else {
            $capital = round($cuota - $interes, 2);
            $cuota_mes = $cuota;
        }
        $saldo = round($saldo - $capital, 2);
        $filas[] = [
            'mes' => $mes,
            'cuota' => $cuota_mes,
            'interes' => $interes,
            'capital' => $capital,
            'saldo' => max($saldo, 0.0)
        ];
    }
    return $filas;
}

$simulacion = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = $_POST['accion'] ?? '';
    $monto_recibido = str_replace(',', '.', trim($_POST['monto'] ?? ''));
    $monto = filter_var($monto_recibido, FILTER_VALIDATE_FLOAT);
    $plazo = filter_input(INPUT_POST, 'plazo_meses', FILTER_VALIDATE_INT);

    if (
        $monto === false || !is_finite((float) $monto) || $monto < 100 || $monto > 50000
        || !$plazo || !in_array($plazo, $plazos_disponibles, true)
    ) {
        $error = 'Escribe un monto entre $100.00 y $50,000.00 y elige un plazo válido.';
    } elseif ($accion === 'simular') {
        $simulacion = [
            'monto' => (float) $monto,
            'plazo' => $plazo,
            'filas' => calcular_amortizacion((float) $monto, $tasa_anual, $plazo)
        ];
    } elseif ($accion === 'solicitar') {
        $insertar = $conexion->prepare(
            'INSERT INTO prestamos (usuario_id, monto, tasa_interes, plazo_meses, estado) VALUES (?, ?, ?, ?, "pendiente")'
        );
        $insertar->bind_param('iddi', $usuario_id, $monto, $tasa_anual, $plazo);
        $insertar->execute();
        $prestamo_id = (int) $insertar->insert_id;
        $insertar->close();

        registrar_auditoria($conexion, $usuario_id, 'Solicitó un préstamo', 'prestamos', $prestamo_id, 'Monto: $' . number_format((float) $monto, 2) . ' a ' . $plazo . ' meses');
        header('Location: prestamos.php?estado=exito');
        exit;
    }
}

// Cargar los préstamos del usuario conectado.
$consulta_prestamos = $conexion->prepare(
    'SELECT id, monto, tasa_interes, plazo_meses, estado, fecha_solicitud
     FROM prestamos
     WHERE usuario_id = ?
     ORDER BY id DESC'
);
$consulta_prestamos->bind_param('i', $usuario_id);
$consulta_prestamos->execute();
$prestamos = $consulta_prestamos->get_result()->fetch_all(MYSQLI_ASSOC);
$consulta_prestamos->close();

// Ver la tabla de amortización de un préstamo propio.
$prestamo_detalle = null;
$tabla_detalle = [];
$ver_id = filter_input(INPUT_GET, 'ver', FILTER_VALIDATE_INT);
if ($ver_id) {
    $consulta_detalle = $conexion->prepare(
        'SELECT id, monto, tasa_interes, plazo_meses, estado
         FROM prestamos
         WHERE id = ? AND usuario_id = ?
         LIMIT 1'
    );
    $consulta_detalle->bind_param('ii', $ver_id, $usuario_id);
    $consulta_detalle->execute();
    $prestamo_detalle = $consulta_detalle->get_result()->fetch_assoc();
    $consulta_detalle->close();

    if ($prestamo_detalle) {
        $tabla_detalle = calcular_amortizacion(
            (float) $prestamo_detalle['monto'],
            (float) $prestamo_detalle['tasa_interes'],
            (int) $prestamo_detalle['plazo_meses']
        );
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Préstamos</title>
    <link rel="stylesheet" href="principal.css">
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
                <a class="nav-enlace" href="tarjetas.php"><span class="icono icono-tarjeta"></span>Mis tarjetas</a>
                <a class="nav-enlace activo" href="prestamos.php"><span class="icono icono-prestamo"></span>Préstamos</a>
            </nav>
        </aside>

        <div class="contenido-app">
            <main class="contenedor">
                <section class="bienvenida reveal" style="min-height:auto; padding:26px 30px;">
                    <div class="bienvenida-contenido">
                        <p class="etiqueta">Soluciones financieras</p>
                        <h1 style="font-size:1.8rem;">Préstamos</h1>
                        <p>Simula tu cuota y envía tu solicitud. Tasa fija del banco: <?= number_format($tasa_anual, 2, '.', ',') ?>% anual.</p>
                    </div>
                </section>

                <?php if ($exito): ?><p class="admin-mensaje admin-mensaje-ok" role="status">Solicitud enviada correctamente. Quedó pendiente de aprobación.</p><?php endif; ?>
                <?php if ($error): ?><p class="admin-mensaje admin-mensaje-error" role="alert"><?= escapar($error) ?></p><?php endif; ?>

                <section class="seccion-panel reveal admin-seccion">
                    <div class="encabezado-seccion">
                        <div><p class="etiqueta">Simulador y solicitud</p><h2>Calcula tu préstamo</h2></div>
                    </div>
                    <form method="POST" action="prestamos.php" class="admin-form-crear">
                        <div class="admin-form-fila">
                            <label>Monto a solicitar ($100.00 - $50,000.00)<input type="text" name="monto" placeholder="0.00" value="<?= $simulacion ? escapar(number_format($simulacion['monto'], 2, '.', '')) : '' ?>" required></label>
                            <label>Plazo
                                <select name="plazo_meses">
                                    <?php foreach ($plazos_disponibles as $plazo_opcion): ?>
                                        <option value="<?= $plazo_opcion ?>" <?= $simulacion && $simulacion['plazo'] === $plazo_opcion ? 'selected' : '' ?>><?= $plazo_opcion ?> meses</option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                        </div>
                        <div>
                            <button class="btn-secondary" type="submit" name="accion" value="simular">Simular cuota</button>
                            <button class="btn-primary" type="submit" name="accion" value="solicitar">Solicitar préstamo</button>
                        </div>
                    </form>
                </section>

                <?php if ($simulacion): ?>
                    <section class="seccion-panel reveal admin-seccion">
                        <div class="encabezado-seccion">
                            <div><p class="etiqueta">Simulación</p><h2>Tabla de amortización</h2></div>
                            <span class="admin-chip">Cuota mensual: $<?= number_format($simulacion['filas'][0]['cuota'], 2, '.', ',') ?></span>
                        </div>
                        <p class="texto-panel">Monto: $<?= number_format($simulacion['monto'], 2, '.', ',') ?> · Plazo: <?= $simulacion['plazo'] ?> meses · Tasa: <?= number_format($tasa_anual, 2, '.', ',') ?>% anual</p>
                        <div class="admin-tabla-cuentas">
                            <?php foreach ($simulacion['filas'] as $fila): ?>
                                <div class="admin-fila-cuenta">
                                    <div><strong>Mes <?= (int) $fila['mes'] ?></strong></div>
                                    <span>Cuota: $<?= number_format($fila['cuota'], 2, '.', ',') ?></span>
                                    <span>Interés: $<?= number_format($fila['interes'], 2, '.', ',') ?></span>
                                    <span>Capital: $<?= number_format($fila['capital'], 2, '.', ',') ?></span>
                                    <span class="admin-saldo">Saldo: $<?= number_format($fila['saldo'], 2, '.', ',') ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </section>
                <?php endif; ?>

                <section class="seccion-panel reveal admin-seccion">
                    <div class="encabezado-seccion">
                        <div><p class="etiqueta">Historial</p><h2>Mis préstamos</h2></div>
                    </div>
                    <?php if ($prestamos): ?>
                        <div class="admin-tabla-cuentas">
                            <?php foreach ($prestamos as $prestamo): ?>
                                <?php
                                $cuota_estimada = calcular_amortizacion((float) $prestamo['monto'], (float) $prestamo['tasa_interes'], (int) $prestamo['plazo_meses'])[0]['cuota'];
                                $clase_estado = in_array($prestamo['estado'], ['aprobado', 'pagado'], true) ? 'admin-estado-activa' : ($prestamo['estado'] === 'rechazado' ? 'admin-estado-bloqueada' : '');
                                ?>
                                <div class="admin-fila-cuenta">
                                    <div>
                                        <strong>Préstamo #<?= (int) $prestamo['id'] ?> · $<?= number_format((float) $prestamo['monto'], 2, '.', ',') ?></strong>
                                        <span><?= (int) $prestamo['plazo_meses'] ?> meses · Cuota: $<?= number_format($cuota_estimada, 2, '.', ',') ?> · <?= escapar(date('d/m/Y', strtotime($prestamo['fecha_solicitud']))) ?></span>
                                    </div>
                                    <a class="admin-ver-cuentas" href="prestamos.php?ver=<?= (int) $prestamo['id'] ?>">Ver tabla</a>
                                    <span class="admin-estado <?= $clase_estado ?>"><?= escapar(ucfirst($prestamo['estado'])) ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <p class="mensaje-vacio">Todavía no has solicitado préstamos.</p>
                    <?php endif; ?>
                </section>

                <?php if ($prestamo_detalle && $tabla_detalle): ?>
                    <section class="seccion-panel reveal admin-seccion">
                        <div class="encabezado-seccion">
                            <div><p class="etiqueta">Detalle</p><h2>Amortización del préstamo #<?= (int) $prestamo_detalle['id'] ?></h2></div>
                            <a class="admin-ver-cuentas" href="prestamos.php">Cerrar</a>
                        </div>
                        <div class="admin-tabla-cuentas">
                            <?php foreach ($tabla_detalle as $fila): ?>
                                <div class="admin-fila-cuenta">
                                    <div><strong>Mes <?= (int) $fila['mes'] ?></strong></div>
                                    <span>Cuota: $<?= number_format($fila['cuota'], 2, '.', ',') ?></span>
                                    <span>Interés: $<?= number_format($fila['interes'], 2, '.', ',') ?></span>
                                    <span>Capital: $<?= number_format($fila['capital'], 2, '.', ',') ?></span>
                                    <span class="admin-saldo">Saldo: $<?= number_format($fila['saldo'], 2, '.', ',') ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </section>
                <?php endif; ?>
            </main>
        </div>
    </div>
</body>
</html>
