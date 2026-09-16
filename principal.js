document.addEventListener('DOMContentLoaded', () => {
	const saldo = document.querySelector('.saldo-valor');
	const fecha = document.querySelector('#fecha-hoy');

	if (fecha) {
		fecha.textContent = new Intl.DateTimeFormat('es-PA', {
			weekday: 'long',
			day: 'numeric',
			month: 'long',
			year: 'numeric'
		}).format(new Date());
	}

	if (saldo) {
		const valorFinal = Number.parseFloat(saldo.dataset.saldo || '0');
		const duracion = 1100;
		const inicio = performance.now();

		const actualizarSaldo = (ahora) => {
			const progreso = Math.min((ahora - inicio) / duracion, 1);
			const suavizado = 1 - Math.pow(1 - progreso, 3);
			saldo.textContent = `$${(valorFinal * suavizado).toLocaleString('en-US', {
				minimumFractionDigits: 2,
				maximumFractionDigits: 2
			})}`;

			if (progreso < 1) {
				window.requestAnimationFrame(actualizarSaldo);
			}
		};

		window.requestAnimationFrame(actualizarSaldo);
	}

	// Animar las imágenes de fondo de la bienvenida.
	const fondosHero = [...document.querySelectorAll('.hero-fondo')];
	if (fondosHero.length > 1) {
		let heroActual = 0;
		window.setInterval(() => {
			fondosHero[heroActual].classList.remove('activo');
			heroActual = (heroActual + 1) % fondosHero.length;
			fondosHero[heroActual].classList.add('activo');
		}, 5000);
	}

	// Mostrar/ocultar el número completo de cuenta al hacer clic en "Ver número".
	document.querySelectorAll('.numero-toggle').forEach((boton) => {
		const numeroSpan = boton.closest('.cuenta-info')?.querySelector('.numero-cuenta');
		if (!numeroSpan) return;

		const numeroCompleto = numeroSpan.dataset.completo || '';
		const numeroEnmascarado = numeroSpan.textContent.trim();
		let mostrandoCompleto = false;

		boton.addEventListener('click', () => {
			mostrandoCompleto = !mostrandoCompleto;
			numeroSpan.textContent = mostrandoCompleto ? numeroCompleto : numeroEnmascarado;
			boton.textContent = mostrandoCompleto
				? (boton.dataset.ocultar || 'Ocultar')
				: (boton.dataset.mostrar || 'Ver número');
		});
	});

	// Cambiar entre cuentas sin recargar la página.
	document.querySelectorAll('[data-cuenta-tab]').forEach((tab) => {
		tab.addEventListener('click', () => {
			const indice = tab.dataset.cuentaTab;
			document.querySelectorAll('[data-cuenta-tab]').forEach((elemento) => {
				elemento.classList.toggle('activo', elemento === tab);
				elemento.setAttribute('aria-selected', elemento === tab ? 'true' : 'false');
			});
			document.querySelectorAll('[data-cuenta-panel]').forEach((panel) => {
				panel.classList.toggle('cuenta-seleccionada', panel.dataset.cuentaPanel === indice);
			});
		});
	});

	// Mostrar y ocultar la bandeja de notificaciones.
	const botonNotificaciones = document.querySelector('#boton-notificaciones');
	const panelNotificaciones = document.querySelector('#panel-notificaciones');
	if (botonNotificaciones && panelNotificaciones) {
		botonNotificaciones.addEventListener('click', () => {
			const estaOculto = panelNotificaciones.hasAttribute('hidden');
			panelNotificaciones.toggleAttribute('hidden', !estaOculto);
			botonNotificaciones.setAttribute('aria-expanded', estaOculto ? 'true' : 'false');
		});
		document.addEventListener('click', (evento) => {
			if (!evento.target.closest('.notificaciones-wrap')) {
				panelNotificaciones.setAttribute('hidden', '');
				botonNotificaciones.setAttribute('aria-expanded', 'false');
			}
		});
	}

	// Persistir el modo claro/oscuro en el navegador del cliente.
	const botonTema = document.querySelector('#boton-tema');
	if (localStorage.getItem('banco-tema') === 'oscuro') {
		document.body.classList.add('modo-oscuro');
	}
	botonTema?.addEventListener('click', () => {
		const oscuro = document.body.classList.toggle('modo-oscuro');
		localStorage.setItem('banco-tema', oscuro ? 'oscuro' : 'claro');
	});

	// Abrir y cerrar la ventana de soporte con formulario y AJAX.
	const botonSoporte = document.querySelector('#boton-soporte');
	const panelSoporte = document.querySelector('#panel-soporte');
	const formSoporte = document.querySelector('#form-soporte');
	const categoriaInput = document.querySelector('#soporte-categoria');
	const asuntoInput = document.querySelector('#soporte-asunto');
	const mensajeInput = document.querySelector('#soporte-mensaje');
	const confirmacion = document.querySelector('#soporte-confirmacion');
	const listaTickets = document.querySelector('#lista-tickets');
	const botonCerrarSoporte = document.querySelector('#cerrar-soporte');

	function abrirModalSoporte(categoria = '') {
		if (!panelSoporte) return;
		if (categoria) categoriaInput.value = categoria;

		formSoporte?.reset();
		if (confirmacion) {
			confirmacion.hidden = true;
			confirmacion.textContent = '';
			confirmacion.classList.remove('error');
		}

		if (typeof panelSoporte.showModal === 'function') {
			panelSoporte.showModal();
		} else {
			panelSoporte.setAttribute('open', 'open');
		}
		cargarTicketsSoporte();
	}

	function cerrarModalSoporte() {
		if (!panelSoporte) return;
		if (typeof panelSoporte.close === 'function') {
			panelSoporte.close();
		} else {
			panelSoporte.removeAttribute('open');
		}
	}

	botonSoporte?.addEventListener('click', () => abrirModalSoporte());

	document.querySelectorAll('.soporte-area').forEach((area) => {
		area.addEventListener('click', () => abrirModalSoporte(area.dataset.categoria || ''));
		area.addEventListener('keydown', (event) => {
			if (event.key === 'Enter' || event.key === ' ') {
				event.preventDefault();
				area.click();
			}
		});
	});

	botonCerrarSoporte?.addEventListener('click', cerrarModalSoporte);

	panelSoporte?.addEventListener('click', (event) => {
		const rect = panelSoporte.getBoundingClientRect();
		const clickFuera =
			event.clientX < rect.left ||
			event.clientX > rect.right ||
			event.clientY < rect.top ||
			event.clientY > rect.bottom;
		if (clickFuera) cerrarModalSoporte();
	});

	async function cargarTicketsSoporte() {
		if (!listaTickets) return;
		try {
			const respuesta = await fetch('soporte.php', {
				method: 'GET',
				headers: { Accept: 'application/json' }
			});
			const data = await respuesta.json();
			if (!data.ok || !Array.isArray(data.datos?.tickets)) {
				listaTickets.innerHTML = '<p class="mensaje-vacio">No se pudieron cargar tus tickets.</p>';
				return;
			}
			const tickets = data.datos.tickets;
			if (!tickets.length) {
				listaTickets.innerHTML = '<p class="mensaje-vacio">Aún no tienes tickets de soporte.</p>';
				return;
			}
			listaTickets.innerHTML = tickets.map((ticket) => `
				<article class="ticket-soporte">
					<div class="ticket-header">
						<strong>${ticket.categoria}</strong>
						<span class="estado-ticket estado-${ticket.estado.toLowerCase().replace(/\s+/g, '-')}">${ticket.estado}</span>
					</div>
					<h4>${ticket.asunto}</h4>
					<p>${ticket.mensaje}</p>
					<small>${ticket.fecha_creacion}</small>
				</article>
			`).join('');
		} catch (error) {
			listaTickets.innerHTML = '<p class="mensaje-vacio">Ocurrió un error al cargar tus tickets.</p>';
		}
	}

	formSoporte?.addEventListener('submit', async (event) => {
		event.preventDefault();
		const categoria = (categoriaInput?.value || '').trim();
		const asunto = (asuntoInput?.value || '').trim();
		const mensaje = (mensajeInput?.value || '').trim();

		if (!categoria || !asunto || !mensaje) {
			if (confirmacion) {
				confirmacion.hidden = false;
				confirmacion.textContent = 'Completa asunto y mensaje antes de enviar.';
				confirmacion.classList.add('error');
			}
			return;
		}

		try {
			const respuesta = await fetch('soporte.php', {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					'Accept': 'application/json'
				},
				body: JSON.stringify({ categoria, asunto, mensaje })
			});
			const data = await respuesta.json();
			if (confirmacion) {
				confirmacion.hidden = false;
				confirmacion.classList.remove('error');
				confirmacion.textContent = data.mensaje || 'Tu solicitud fue enviada, te responderemos pronto.';
			}
			if (!data.ok) {
				if (confirmacion) {
					confirmacion.classList.add('error');
					confirmacion.textContent = data.mensaje || 'No se pudo enviar la solicitud.';
				}
				return;
			}

			formSoporte.reset();
			await cargarTicketsSoporte();
			setTimeout(() => {
				if (confirmacion) {
					confirmacion.hidden = true;
				}
				cerrarModalSoporte();
			}, 1800);
		} catch (error) {
			if (confirmacion) {
				confirmacion.hidden = false;
				confirmacion.classList.add('error');
				confirmacion.textContent = 'No se pudo enviar la solicitud. Inténtalo de nuevo.';
			}
		}
	});

	cargarTicketsSoporte();

	// Abrir y cerrar el panel de edición de perfil.
	const botonPerfil = document.querySelector('#boton-perfil');
	const panelPerfil = document.querySelector('#panel-perfil');
	botonPerfil?.addEventListener('click', () => {
		if (panelPerfil) {
			panelPerfil.hidden = !panelPerfil.hidden;
			if (!panelPerfil.hidden) panelPerfil.scrollIntoView({ behavior: 'smooth', block: 'center' });
		}
	});
	document.querySelectorAll('[data-close-panel]').forEach((boton) => {
		boton.addEventListener('click', () => {
			const panel = document.getElementById(boton.dataset.closePanel);
			if (panel) panel.hidden = true;
		});
	});

	// Filtrar los cinco movimientos visibles por descripción o tipo.
	const buscador = document.querySelector('#buscar-movimientos');
	buscador?.addEventListener('input', () => {
		const termino = buscador.value.toLowerCase().trim();
		document.querySelectorAll('.movimiento').forEach((movimiento) => {
			movimiento.hidden = termino !== '' && !movimiento.textContent.toLowerCase().includes(termino);
		});
	});

	// Exportación local de los movimientos visibles en formato CSV.
	document.querySelector('#exportar-movimientos')?.addEventListener('click', () => {
		const filas = [['Descripción', 'Tipo', 'Monto']];
		document.querySelectorAll('.movimiento:not([hidden])').forEach((movimiento) => {
			const datos = movimiento.querySelectorAll('.movimiento-info span, .movimiento-info strong, .movimiento-monto');
			filas.push([datos[0]?.textContent.trim() || '', datos[1]?.textContent.trim() || '', datos[2]?.textContent.trim() || '']);
		});
		const contenido = filas.map((fila) => fila.map((valor) => `"${valor.replaceAll('"', '""')}"`).join(',')).join('\n');
		const enlace = document.createElement('a');
		enlace.href = URL.createObjectURL(new Blob([contenido], { type: 'text/csv;charset=utf-8;' }));
		enlace.download = 'movimientos-banco.csv';
		enlace.click();
		URL.revokeObjectURL(enlace.href);
	});

	// Acciones todavía demostrativas muestran una respuesta clara al cliente.
	document.querySelectorAll('[data-demo]').forEach((boton) => {
		boton.addEventListener('click', () => window.alert(boton.dataset.demo));
	});
});