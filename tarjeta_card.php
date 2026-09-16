<?php
// Componente visual de tarjeta bancaria reutilizado en el panel del cliente
// (tarjetas.php) y en el detalle de cliente del administrador (usuarios_admin.php).
// Mismos colores/gradiente (.tarjeta-ppal de principal.css), últimos 4 dígitos,
// estado de activación y lista de requisitos con su cumplimiento.

if (!function_exists('esc_tj')) {
    function esc_tj($valor): string
    {
        return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
    }
}

// $t debe traer: numero_tarjeta, tipo, tipo_nombre?, numero_cuenta?, fecha_vencimiento,
// estado_activacion, activa, fecha_activacion_programada?, requisitos? ([nombre, cumplido]).
// $extra: HTML adicional (ej. formulario de bloquear en la vista del cliente).
function tarjeta_card_html(array $t, string $extra = ''): string
{
    $numero = preg_replace('/\D+/', '', (string) ($t['numero_tarjeta'] ?? ''));
    $nombre_tipo = $t['tipo_nombre'] ?? ucfirst((string) ($t['tipo'] ?? ''));
    $cuenta = isset($t['numero_cuenta']) ? '•••• ' . substr((string) $t['numero_cuenta'], -4) : 'Sin cuenta asociada';
    $es_activa = ($t['estado_activacion'] ?? '') === 'activa' && (int) ($t['activa'] ?? 0) === 1;
    $es_pendiente = ($t['estado_activacion'] ?? '') === 'pendiente';

    if ($es_activa) {
        $badge_clase = 'mini-estado-verde';
        $badge_texto = 'Activa';
    } elseif ($es_pendiente) {
        $badge_clase = 'mini-estado-rojo';
        $badge_texto = 'Pendiente de activación';
    } else {
        $badge_clase = 'mini-estado-rojo';
        $badge_texto = 'Bloqueada';
    }

    $html = '<article class="tarjeta-item">';
    $html .= '<div class="tarjeta-ppal">';
    $html .= '<div class="card-top"><span class="card-banco">Banco Nacional · ' . esc_tj($nombre_tipo) . '</span><span class="card-chip"></span></div>';
    $html .= '<div class="card-number">•••• ' . esc_tj(substr($numero, -4)) . '</div>';
    $html .= '<div class="card-bottom"><div><span>Cuenta</span><strong>' . esc_tj($cuenta) . '</strong></div>';
    $html .= '<span class="card-validity">' . esc_tj($t['fecha_vencimiento'] ?? '') . '</span></div>';
    $html .= '</div>';
    $html .= '<div class="tarjeta-controles">';
    $html .= '<span class="mini-estado ' . $badge_clase . '">' . $badge_texto . '</span>';

    if ($es_pendiente && !empty($t['fecha_activacion_programada'])) {
        $html .= '<small style="color:var(--muted);">Se activa: ' . esc_tj(date('d/m/Y H:i', strtotime($t['fecha_activacion_programada']))) . '</small>';
    }

    if (!empty($t['requisitos'])) {
        $html .= '<small style="color:var(--muted);">Requisitos:</small>';
        foreach ($t['requisitos'] as $rq) {
            $ok = (int) ($rq['cumplido'] ?? 0) === 1;
            $html .= '<small style="color:' . ($ok ? 'var(--verde)' : 'var(--muted)') . ';">' . ($ok ? '✓' : '○') . ' ' . esc_tj($rq['nombre']) . '</small>';
        }
    }

    $html .= $extra;
    $html .= '</div>';
    $html .= '</article>';

    return $html;
}

// Placeholder con el mismo marco visual cuando el cliente no tiene tarjeta.
function tarjeta_vacia_html(string $accion_url, string $accion_texto = 'Asignar tarjeta'): string
{
    $html = '<article class="tarjeta-item">';
    $html .= '<div class="tarjeta-ppal" style="background:transparent;border:2px dashed var(--linea);box-shadow:none;">';
    $html .= '<div class="card-top"><span class="card-banco" style="color:var(--muted);">Banco Nacional</span><span class="card-chip" style="opacity:.35;"></span></div>';
    $html .= '<div class="card-number" style="color:var(--muted);">Sin tarjeta asignada</div>';
    $html .= '<div class="card-bottom"><div><span>Cuenta</span><strong style="color:var(--muted);">—</strong></div></div>';
    $html .= '</div>';
    $html .= '<div class="tarjeta-controles">';
    $html .= '<span class="mini-estado mini-estado-rojo">Sin tarjeta</span>';
    $html .= '<a class="boton-linea" href="' . esc_tj($accion_url) . '" style="text-decoration:none;">' . esc_tj($accion_texto) . '</a>';
    $html .= '</div>';
    $html .= '</article>';

    return $html;
}
