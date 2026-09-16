document.addEventListener('DOMContentLoaded', () => {
	// Si el enlace activo del menú quedó fuera de la vista en el sidebar, lo trae a la vista.
	document.querySelectorAll('.navegacion .nav-enlace.activo').forEach((enlace) => {
		const menu = enlace.closest('.navegacion');
		if (menu && enlace.offsetTop > menu.clientHeight) {
			menu.scrollTop = enlace.offsetTop - 24;
		}
	});

	const requisitosContrasena = [
		['longitud', 'Mínimo 8 caracteres', valor => valor.length >= 8],
		['mayuscula', 'Una letra mayúscula', valor => /[A-Z]/.test(valor)],
		['minuscula', 'Una letra minúscula', valor => /[a-z]/.test(valor)],
		['numero', 'Un número', valor => /\d/.test(valor)]
	];

	document.querySelectorAll('.password-strength-input').forEach((campo) => {
		const lista = campo.parentElement.querySelector('.password-requirements');
		const actualizarRequisitos = () => {
			lista.innerHTML = requisitosContrasena.map(([, texto, cumple]) =>
				`<span class="password-requirement ${cumple(campo.value) ? 'cumplido' : 'pendiente'}">${cumple(campo.value) ? '✓' : '✕'} ${texto}</span>`
			).join('');
		};
		campo.addEventListener('input', actualizarRequisitos);
		actualizarRequisitos();
	});

	document.querySelectorAll('.password-panel-toggle').forEach((boton) => {
		boton.addEventListener('click', () => {
			const panel = boton.parentElement.querySelector('.password-panel');
			panel.hidden = !panel.hidden;
			boton.textContent = panel.hidden ? 'Cambiar contraseña' : 'Ocultar cambio de contraseña';
		});
	});

	document.querySelectorAll('.password-visibility-toggle').forEach((boton) => {
		boton.addEventListener('click', () => {
			const campo = document.getElementById(boton.dataset.target);
			const visible = campo.type === 'text';
			campo.type = visible ? 'password' : 'text';
			boton.textContent = visible ? 'Mostrar contraseña' : 'Ocultar contraseña';
		});
	});

	// Reutiliza el mismo modo oscuro guardado desde principal.js.
	if (localStorage.getItem('banco-tema') === 'oscuro') {
		document.body.classList.add('modo-oscuro');
	}

	// Confirmación antes de bloquear/activar una cuenta.
	document.querySelectorAll('form').forEach((form) => {
		const accion = form.querySelector('input[name="accion"]')?.value;

		if (accion === 'cambiar_estado_cuenta') {
			form.addEventListener('submit', (evento) => {
				const nuevoEstado = form.querySelector('input[name="nuevo_estado"]')?.value;
				const texto = nuevoEstado === 'bloqueada'
					? '¿Seguro que quieres bloquear esta cuenta? El cliente no podrá usarla hasta que la actives de nuevo.'
					: '¿Seguro que quieres activar esta cuenta de nuevo?';
				if (!window.confirm(texto)) {
					evento.preventDefault();
				}
			});
		}

		if (accion === 'ajustar_saldo') {
			form.addEventListener('submit', (evento) => {
				const campoSaldo = form.querySelector('input[name="nuevo_saldo"]');
				const valor = campoSaldo?.value.trim();
				const saldo = Number(valor);
				if (!valor || !Number.isFinite(saldo) || saldo < 0) {
					evento.preventDefault();
					window.alert('Ingresa un saldo válido mayor o igual a cero.');
					return;
				}
				if (!window.confirm(`¿Confirmas que el nuevo saldo de esta cuenta será $${saldo.toFixed(2)}? Esto queda registrado en auditoría.`)) {
					evento.preventDefault();
				}
			});
		}

		if (accion === 'crear_usuario') {
			form.addEventListener('submit', (evento) => {
				const cedula = form.querySelector('input[name="cedula"]')?.value.trim();
				const correo = form.querySelector('input[name="correo"]')?.value.trim();
				if (!cedula || !correo) {
					evento.preventDefault();
					window.alert('La cédula y el correo son obligatorios para crear el usuario.');
				}
			});
		}
	});

	// Buscador en vivo dentro de la lista de usuarios y cuentas.
	const buscadorUsuarios = document.querySelector('#buscar-usuarios');
	if (buscadorUsuarios) {
		buscadorUsuarios.addEventListener('input', () => {
			const termino = buscadorUsuarios.value.toLowerCase().trim();
			document.querySelectorAll('.admin-usuario-card').forEach((tarjeta) => {
				tarjeta.hidden = termino !== '' && !tarjeta.textContent.toLowerCase().includes(termino);
			});
		});
	}

	document.querySelectorAll('.admin-buscador-grupo').forEach((buscador) => {
		buscador.addEventListener('input', () => {
			const termino = buscador.value.toLowerCase().trim();
			const grupo = buscador.closest('.admin-grupo-usuarios');
			grupo.querySelectorAll('.admin-usuario-gestion').forEach((tarjeta) => {
				tarjeta.hidden = termino !== '' && !tarjeta.dataset.busqueda.toLowerCase().includes(termino);
			});
		});
	});

	// Filtro opcional para la vista de alertas.
	const filtroAlertas = document.querySelector('#filtro-alertas');
	if (filtroAlertas) {
		filtroAlertas.addEventListener('change', () => {
			const valor = filtroAlertas.value;
			document.querySelectorAll('.admin-fila-alerta').forEach((fila) => {
				fila.hidden = valor !== '' && !fila.dataset.estado.includes(valor);
			});
		});
	}
});
