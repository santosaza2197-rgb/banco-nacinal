<?php
// Iniciar la sesión antes de leer o modificar $_SESSION.
session_start();

// Evitar que el navegador muestre una versión vieja guardada de esta página.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

// Verificación de sesión expirada (20 minutos = 1200 segundos).
if (isset($_SESSION['ultima_actividad']) && (time() - $_SESSION['ultima_actividad'] > 1200)) {
    session_destroy();
    header('Location: loing.php?expirada=1');
    exit;
}
$_SESSION['ultima_actividad'] = time();

// El cierre de sesión se procesa antes de enviar cualquier HTML.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cerrar_sesion'])) {
	$_SESSION = [];

	if (ini_get('session.use_cookies')) {
		$parametros_cookie = session_get_cookie_params();
		setcookie(
			session_name(),
			'',
			time() - 42000,
			$parametros_cookie['path'],
			$parametros_cookie['domain'],
			$parametros_cookie['secure'],
			$parametros_cookie['httponly']
		);
	}

	session_destroy();
	header('Location: loing.php');
	exit;
}

// Un usuario sin sesión no puede acceder al panel.
if (!isset($_SESSION['usuario_id']) || !filter_var($_SESSION['usuario_id'], FILTER_VALIDATE_INT)) {
	header('Location: loing.php');
	exit;
}

$usuario_id = (int) $_SESSION['usuario_id'];

require_once __DIR__ . '/conexion.php';

// Buscar los datos básicos del usuario con una consulta preparada.
$consulta_usuario = $conexion->prepare(
	'SELECT nombre, apellido FROM usuarios WHERE id = ? LIMIT 1'
);
$consulta_usuario->bind_param('i', $usuario_id);
$consulta_usuario->execute();
$resultado_usuario = $consulta_usuario->get_result();
$usuario = $resultado_usuario->fetch_assoc();
$consulta_usuario->close();

if (!$usuario) {
	session_destroy();
	header('Location: loing.php');
	exit;
}

// Obtener las cuentas del usuario y calcular su saldo total.
$consulta_cuentas = $conexion->prepare(
	'SELECT numero_cuenta, tipo_cuenta, saldo
	 FROM cuentas
	 WHERE usuario_id = ?
	 ORDER BY fecha_apertura DESC, id DESC'
);
$consulta_cuentas->bind_param('i', $usuario_id);
$consulta_cuentas->execute();
$resultado_cuentas = $consulta_cuentas->get_result();
$cuentas = [];
$saldo_total = 0.0;

while ($cuenta = $resultado_cuentas->fetch_assoc()) {
	$cuenta['saldo'] = (float) $cuenta['saldo'];
	$saldo_total += $cuenta['saldo'];
	$cuentas[] = $cuenta;
}
$consulta_cuentas->close();

// Traer únicamente las últimas cinco transacciones de las cuentas del usuario.
$consulta_transacciones = $conexion->prepare(
	'SELECT t.tipo, t.monto, t.descripcion, t.fecha
	 FROM transacciones AS t
	 INNER JOIN cuentas AS c ON c.id = t.cuenta_id
	 WHERE c.usuario_id = ?
	 ORDER BY t.fecha DESC, t.id DESC
	 LIMIT 5'
);
$consulta_transacciones->bind_param('i', $usuario_id);
$consulta_transacciones->execute();
$resultado_transacciones = $consulta_transacciones->get_result();
$transacciones = [];

while ($transaccion = $resultado_transacciones->fetch_assoc()) {
	$transaccion['monto'] = (float) $transaccion['monto'];
	$transacciones[] = $transaccion;
}
$consulta_transacciones->close();

// Escapar todo valor procedente de la base de datos antes de mostrarlo.
function escapar($valor): string
{
	return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

$iniciales = strtoupper(
	substr((string) $usuario['nombre'], 0, 1) .
	substr((string) $usuario['apellido'], 0, 1)
);

// Preparar un resumen visual de los movimientos sin modificar las consultas existentes.
$categorias_gastos = [];
foreach ($transacciones as $transaccion) {
	$tipo_gasto = ucfirst(strtolower((string) $transaccion['tipo']));
	if (in_array(strtolower((string) $transaccion['tipo']), ['deposito', 'depósito', 'ingreso', 'abono', 'transferencia_recibida'])) {
		continue;
	}
	$categorias_gastos[$tipo_gasto] = ($categorias_gastos[$tipo_gasto] ?? 0) + abs($transaccion['monto']);
}
$mayor_gasto = $categorias_gastos ? max($categorias_gastos) : 1;
?>
<!DOCTYPE html>
<html lang="es">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<title>Panel del cliente | Banco Nacional de Changuinola</title>
	<link rel="stylesheet" href="principal.css?v=2">
	<script src="principal.js?v=2" defer></script>
</head>
<body>
	<div class="aplicacion">
		<aside class="barra-lateral" aria-label="Navegación principal">
			<a class="marca" href="principal.php" aria-label="Ir al inicio">
				<span class="marca-simbolo">BN</span>
				<span><strong>Banco Nacional</strong><small>Changuinola</small></span>
			</a>
			<div class="perfil-lateral">
				<div class="perfil-avatar"><?= escapar($iniciales) ?><span class="perfil-online"></span></div>
				<div class="perfil-datos">
					<strong><?= escapar($usuario['nombre'] . ' ' . $usuario['apellido']) ?></strong>
					<span>Cliente bancario</span>
				</div>
				<span class="perfil-menu">•••</span>
			</div>
			<nav class="navegacion">
				<a class="nav-enlace activo" href="principal.php"><span class="icono icono-casa"></span>Inicio</a>
				<a class="nav-enlace" href="transferir.php"><span class="icono icono-flecha"></span>Transferir</a>
				<a class="nav-enlace" href="pagar_servicio.php"><span class="icono icono-documento"></span>Pagar servicios</a>
				<a class="nav-enlace" href="tarjetas.php"><span class="icono icono-tarjeta"></span>Mis tarjetas</a>
				<a class="nav-enlace" href="prestamos.php"><span class="icono icono-prestamo"></span>Préstamos</a>
			</nav>
			<div class="seguridad">
				<span class="punto-seguridad"></span>
				<div><strong>Sesión protegida</strong><small>Tus datos están seguros</small></div>
				<form method="post" action="principal.php" class="formulario-salida">
					<button class="salir-lateral" type="submit" name="cerrar_sesion">Salir</button>
				</form>
			</div>
		</aside>

		<div class="contenido-app">
			<main class="contenedor">
				<section class="utilidades-panel reveal" aria-label="Herramientas del panel">
					<div class="ultima-sesion"><span class="seguridad-mini"></span><span>Sesión protegida</span><strong>Último acceso: <?= escapar(date('d/m/Y H:i')) ?></strong></div>
					<div class="herramientas-usuario">
						<div class="notificaciones-wrap">
							<button class="herramienta-btn" id="boton-notificaciones" type="button" aria-expanded="false" aria-controls="panel-notificaciones" title="Ver notificaciones"><span class="icono icono-campana"></span><span class="contador-notificaciones">3</span></button>
							<div class="notificaciones-panel" id="panel-notificaciones" hidden>
								<strong>Notificaciones</strong>
								<p><span class="notificacion-punto"></span>Revisa tus movimientos recientes.</p>
								<p><span class="notificacion-punto"></span>Tus datos están protegidos.</p>
								<p><span class="notificacion-punto"></span>Recuerda mantener tu contraseña privada.</p>
							</div>
						</div>
						<button class="herramienta-btn" id="boton-tema" type="button" title="Cambiar tema" aria-label="Cambiar entre modo claro y oscuro"><span class="icono icono-luna"></span></button>
						<a class="herramienta-btn" href="perfil.php" title="Editar perfil" aria-label="Editar perfil"><span class="icono icono-ajustes"></span></a>
					</div>
				</section>

				<section class="bienvenida reveal">
					<div class="bienvenida-fondos" aria-hidden="true">
						<img class="hero-fondo activo" src="promocion-prestamos.jpg" alt="">
						<img class="hero-fondo" src="promocion-sectores.jpg" alt="">
						<img class="hero-fondo" src="cuenta-mi-futuro.jpg" alt="">
						<img class="hero-fondo" src="promocion-adicional.jpg" alt="">
					</div>
					<div class="bienvenida-contenido"><p class="etiqueta">Resumen financiero</p><h1>Tu dinero, bajo control.</h1><p>Consulta tus cuentas y movimientos desde un solo lugar.</p></div>
					<span class="fecha-hoy" id="fecha-hoy"></span>
				</section>

				<section class="resumen reveal" aria-label="Resumen de cuentas">
					<div class="tarjeta-saldo">
						<div class="decoracion-saldo"></div>
						<div class="saldo-cabecera"><span class="etiqueta etiqueta-clara">Saldo disponible</span><span class="chip-contactless">•••</span></div>
						<strong class="saldo-valor" data-saldo="<?= escapar(number_format($saldo_total, 2, '.', '')) ?>">$0.00</strong>
						<div class="saldo-pie"><span><?= count($cuentas) ?> cuenta(s) activa(s)</span><span class="saldo-actualizado">Actualizado ahora</span></div>
					</div>
					<div class="tarjeta acciones">
						<div class="seccion-titulo"><div><p class="etiqueta">Accesos rápidos</p><h2>¿Qué deseas hacer?</h2></div><span class="punto-menu">•••</span></div>
						<div class="enlaces-acciones">
							<a class="accion accion-transferir" href="transferir.php"><span class="accion-icono icono-flecha"></span><span><strong>Transferir</strong><small>Envía dinero</small></span><span class="accion-flecha">→</span></a>
							<a class="accion accion-tarjetas" href="tarjetas.php"><span class="accion-icono icono-tarjeta"></span><span><strong>Tarjetas</strong><small>Administra tus tarjetas</small></span><span class="accion-flecha">→</span></a>
						</div>
					</div>
				</section>

				<section class="panel-institucional reveal" id="prestamos" aria-label="Información de préstamos">
					<div class="panel-institucional-icono icono-prestamo"></div>
					<div><p class="etiqueta">Soluciones financieras</p><h2>Préstamos para tus proyectos</h2><p>Conoce las opciones de financiamiento del Banco Nacional de Changuinola.</p></div>
					<a class="boton-secundario" href="prestamos.php">Solicitar préstamo <span>→</span></a>
				</section>

				<section class="seccion-panel reveal">
					<div class="encabezado-seccion"><div><p class="etiqueta">Tus productos</p><h2>Cuentas bancarias</h2></div><a class="enlace-ver" href="#cuentas">Ver todas <span>→</span></a></div>
					<?php if ($cuentas): ?>
						<?php if (count($cuentas) > 1): ?>
						<div class="tabs-cuentas" role="tablist" aria-label="Seleccionar cuenta">
							<?php foreach ($cuentas as $indice => $cuenta): ?>
								<button class="tab-cuenta <?= $indice === 0 ? 'activo' : '' ?>" type="button" role="tab" aria-selected="<?= $indice === 0 ? 'true' : 'false' ?>" data-cuenta-tab="<?= $indice ?>"><?= escapar($cuenta['tipo_cuenta']) ?><small>•••• <?= escapar(substr($cuenta['numero_cuenta'], -4)) ?></small></button>
							<?php endforeach; ?>
						</div>
						<?php endif; ?>
						<div class="lista-cuentas" id="cuentas">
							<?php foreach ($cuentas as $indice => $cuenta): ?>
								<article class="fila-cuenta <?= $indice === 0 ? 'cuenta-seleccionada' : '' ?>" data-cuenta-panel="<?= $indice ?>"><span class="cuenta-icono icono-cuenta"></span><div class="cuenta-info"><strong><?= escapar($cuenta['tipo_cuenta']) ?></strong><span class="numero-cuenta">N.º <?= escapar($cuenta['numero_cuenta']) ?></span></div><strong class="cuenta-saldo">$<?= number_format($cuenta['saldo'], 2, '.', ',') ?></strong><span class="estado-cuenta">Activa</span></article>
							<?php endforeach; ?>
						</div>
					<?php else: ?><p class="mensaje-vacio">Todavía no tienes cuentas registradas.</p><?php endif; ?>
				</section>

				<section class="seccion-panel panel-gastos reveal">
						<div class="encabezado-seccion"><div><p class="etiqueta">Análisis</p><h2>Gastos recientes</h2></div><span class="periodo-badge">Últimos movimientos</span></div>
						<?php if ($categorias_gastos): ?>
							<div class="grafica-gastos">
								<?php foreach ($categorias_gastos as $categoria => $monto): ?><div class="barra-gasto"><div class="barra-gasto-info"><span><?= escapar($categoria) ?></span><strong>$<?= number_format($monto, 2, '.', ',') ?></strong></div><div class="barra-fondo"><span style="width: <?= min(100, max(12, ($monto / $mayor_gasto) * 100)) ?>%"></span></div></div><?php endforeach; ?>
							</div>
						<?php else: ?><p class="mensaje-vacio">Aún no hay gastos para analizar.</p><?php endif; ?>
				</section>

				<section class="seccion-panel reveal">
					<div class="encabezado-seccion"><div><p class="etiqueta">Actividad reciente</p><h2>Últimas transacciones</h2></div><div class="acciones-movimientos"><label class="buscador"><span class="icono icono-buscar"></span><input id="buscar-movimientos" type="search" placeholder="Buscar movimiento"></label><button class="boton-exportar" id="exportar-movimientos" type="button">Exportar</button></div></div>
					<?php if ($transacciones): ?>
						<div class="lista-movimientos" id="movimientos">
							<?php foreach ($transacciones as $transaccion): ?>
								<?php $tipo = strtolower((string) $transaccion['tipo']); $es_ingreso = in_array($tipo, ['deposito', 'depósito', 'ingreso', 'abono', 'transferencia_recibida']); ?>
								<article class="movimiento"><span class="movimiento-icono <?= $es_ingreso ? 'ingreso icono-movimiento-ingreso' : 'egreso icono-movimiento-egreso' ?>"></span><div class="movimiento-info"><strong><?= escapar($transaccion['descripcion'] ?: ucfirst($transaccion['tipo'])) ?></strong><span><?= escapar($transaccion['tipo']) ?> · <?= escapar(date('d/m/Y H:i', strtotime($transaccion['fecha']))) ?></span></div><strong class="movimiento-monto <?= $es_ingreso ? 'texto-ingreso' : 'texto-egreso' ?>"><?= $es_ingreso ? '+' : '-' ?>$<?= number_format(abs($transaccion['monto']), 2, '.', ',') ?></strong></article>
							<?php endforeach; ?>
						</div>
					<?php else: ?><p class="mensaje-vacio">No hay transacciones recientes para mostrar.</p><?php endif; ?>
				</section>

				<section class="panel-grid reveal">
					<div class="seccion-panel panel-utilidad">
						<div class="encabezado-seccion"><div><p class="etiqueta">Información útil</p><h2>Tasa de cambio</h2></div><span class="actualizado">Actualizado hoy</span></div>
						<div class="tasas"><div><span>USD / PAB</span><strong>1.00</strong></div><div><span>EUR / PAB</span><strong>1.08</strong></div></div>
					</div>
					<div class="seccion-panel panel-utilidad">
						<div class="encabezado-seccion"><div><p class="etiqueta">Documentos</p><h2>Estado de cuenta</h2></div><span class="icono icono-documento"></span></div>
						<p class="texto-panel">Descarga un resumen de tus movimientos.</p><button class="boton-linea" type="button" data-demo="El estado de cuenta estará disponible próximamente.">Descargar estado <span>↓</span></button>
					</div>
				</section>
			</main>
			<button class="boton-chat" id="boton-soporte" type="button" title="Abrir soporte" aria-label="Abrir soporte"><span>?</span></button>
			<dialog class="modal-soporte" id="panel-soporte" aria-labelledby="titulo-soporte">
				<div class="modal-soporte-contenido">
					<div class="encabezado-seccion"><div><p class="etiqueta">Atención personalizada</p><h2 id="titulo-soporte">Equipo de soporte</h2></div><span class="icono icono-campana"></span></div>
					<p class="texto-panel">Selecciona el área que necesitas para recibir ayuda con tu cuenta.</p>
					<div class="lista-soporte">
						<div class="soporte-area" data-categoria="Atención de cuenta" tabindex="0" role="button"><span class="soporte-icono">01</span><div><strong>Atención de cuenta</strong><span>Consultas sobre tu perfil y saldo.</span></div></div>
						<div class="soporte-area" data-categoria="Transferencias" tabindex="0" role="button"><span class="soporte-icono">02</span><div><strong>Transferencias</strong><span>Ayuda con tus operaciones bancarias.</span></div></div>
						<div class="soporte-area" data-categoria="Seguridad" tabindex="0" role="button"><span class="soporte-icono">03</span><div><strong>Seguridad</strong><span>Protección y acceso a tu cuenta.</span></div></div>
					</div>

					<form id="form-soporte" class="form-soporte">
						<input type="hidden" id="soporte-categoria" name="categoria">
						<label>
							<span>Asunto</span>
							<input type="text" id="soporte-asunto" name="asunto" maxlength="100" required>
						</label>
						<label>
							<span>Mensaje</span>
							<textarea id="soporte-mensaje" name="mensaje" rows="5" maxlength="500" required></textarea>
						</label>
						<button class="boton-principal" type="submit">Enviar solicitud</button>
					</form>

					<div id="soporte-confirmacion" class="mensaje-confirmacion" hidden></div>

					<div class="historial-soporte">
						<h3>Mis tickets</h3>
						<div id="lista-tickets" class="lista-tickets"></div>
					</div>

					<button type="button" class="boton-principal" id="cerrar-soporte">Cerrar</button>
				</div>
			</dialog>
			<nav class="navegacion-movil" aria-label="Navegación móvil"><a class="activo" href="principal.php"><span class="icono icono-casa"></span>Inicio</a><a href="transferir.php"><span class="icono icono-flecha"></span>Enviar</a><a href="pagar_servicio.php"><span class="icono icono-documento"></span>Pagos</a><a href="tarjetas.php"><span class="icono icono-tarjeta"></span>Tarjetas</a></nav>
			<footer class="pie-pagina">
				<div><strong>Banco Nacional de Changuinola</strong><span>Tu banca, con respaldo y confianza.</span></div>
				<div class="pie-contacto"><span>Soporte: (507) 700-2026</span><a href="mailto:soporte@bnchanguinola.local">soporte@bnchanguinola.local</a><span>Atención: lunes a viernes, 8:00 a.m. - 4:00 p.m.</span></div>
				<span class="pie-seguridad"><span class="seguridad-mini"></span>Conexión segura</span>
			</footer>
		</div>
	</div>
</body>
</html>
