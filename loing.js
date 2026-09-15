const togglePassword = document.getElementById('togglePassword');
const passwordInput = document.getElementById('passwordInput');

togglePassword.addEventListener('click', function() {
    if (passwordInput.type === 'password') {
        passwordInput.type = 'text';
        togglePassword.textContent = '🙈';
    } else {
        passwordInput.type = 'password';
        togglePassword.textContent = '👁️';
    }
});

document.getElementById('loginForm').addEventListener('submit', function(e) {
    const usuario = document.querySelector('input[name="usuario"]').value.trim();
    const contrasena = passwordInput.value.trim();

    if (usuario === "" || contrasena === "") {
        e.preventDefault();
        alert("Por favor llena todos los campos");
    }
});

// Modal de recuperar contraseña
const modalOverlay = document.getElementById('modalOverlay');
const forgotLink = document.getElementById('forgotLink');
const modalClose = document.getElementById('modalClose');
const backToLoginBtn = document.getElementById('backToLoginBtn');
const sendRecoveryBtn = document.getElementById('sendRecoveryBtn');
const closeAfterSentBtn = document.getElementById('closeAfterSentBtn');
const stepEmail = document.getElementById('stepEmail');
const stepSent = document.getElementById('stepSent');
const recoveryInput = document.getElementById('recoveryInput');
const recoveryUser = document.getElementById('recoveryUser');
const recoveryCode = document.getElementById('recoveryCode');
const newRecoveryPassword = document.getElementById('newRecoveryPassword');
const verifyCodeBtn = document.getElementById('verifyCodeBtn');
const passwordStep = document.getElementById('passwordStep');
const resetPasswordBtn = document.getElementById('resetPasswordBtn');

const requisitosContrasena = [
    ['Mínimo 8 caracteres', valor => valor.length >= 8],
    ['Una letra mayúscula', valor => /[A-Z]/.test(valor)],
    ['Una letra minúscula', valor => /[a-z]/.test(valor)],
    ['Un número', valor => /\d/.test(valor)]
];

document.querySelectorAll('.password-strength-input').forEach((campo) => {
    const lista = campo.parentElement.querySelector('.password-requirements');
    const actualizarRequisitos = () => {
        lista.innerHTML = requisitosContrasena.map(([texto, cumple]) =>
            `<span class="password-requirement ${cumple(campo.value) ? 'cumplido' : 'pendiente'}">${cumple(campo.value) ? '✓' : '✕'} ${texto}</span>`
        ).join('');
    };
    campo.addEventListener('input', actualizarRequisitos);
    actualizarRequisitos();
});

function openModal() {
    modalOverlay.classList.add('active');
    stepEmail.style.display = 'block';
    stepSent.style.display = 'none';
    recoveryInput.value = '';
    recoveryCode.value = '';
    newRecoveryPassword.value = '';
    passwordStep.style.display = 'none';
    verifyCodeBtn.style.display = 'block';
}

function closeModal() {
    modalOverlay.classList.remove('active');
}

forgotLink.addEventListener('click', function(e) {
    e.preventDefault();
    openModal();
});

modalClose.addEventListener('click', closeModal);
backToLoginBtn.addEventListener('click', closeModal);
closeAfterSentBtn.addEventListener('click', closeModal);

modalOverlay.addEventListener('click', function(e) {
    if (e.target === modalOverlay) {
        closeModal();
    }
});

sendRecoveryBtn.addEventListener('click', async function() {
    const usuario = recoveryInput.value.trim();
    if (usuario === '') {
        alert('Por favor ingresa tu correo electrónico');
        return;
    }

    const datos = new FormData();
    datos.append('accion', 'enviar_codigo');
    datos.append('correo_recuperacion', usuario);
    const respuesta = await fetch('loing.php', { method: 'POST', body: datos });
    const contenido = await respuesta.text();
    if (contenido.includes('No se pudo enviar el correo')) {
        alert('No se pudo enviar el código. El servidor de correo aún no está configurado.');
        return;
    }
    recoveryUser.value = usuario;
    stepEmail.style.display = 'none';
    stepSent.style.display = 'block';
});

verifyCodeBtn.addEventListener('click', async function() {
    const codigo = recoveryCode.value.trim();
    if (!/^\d{6}$/.test(codigo)) {
        alert('Escribe el código de 6 dígitos');
        return;
    }

    const datos = new FormData();
    datos.append('accion', 'verificar_codigo');
    datos.append('correo_recuperacion', recoveryUser.value);
    datos.append('codigo_recuperacion', codigo);
    const respuesta = await fetch('loing.php', { method: 'POST', body: datos });
    const contenido = await respuesta.text();
    if (contenido.includes('Codigo validado')) {
        verifyCodeBtn.style.display = 'none';
        passwordStep.style.display = 'block';
    } else {
        alert('El código no es válido o ya venció.');
    }
});

resetPasswordBtn.addEventListener('click', async function() {
    const contrasena = newRecoveryPassword.value;
    if (!/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d).{8,}$/.test(contrasena)) {
        alert('La contraseña debe tener mínimo 8 caracteres, una mayúscula, una minúscula y un número');
        return;
    }

    const datos = new FormData();
    datos.append('accion', 'cambiar_contrasena');
    datos.append('nueva_contrasena', contrasena);
    const respuesta = await fetch('loing.php', { method: 'POST', body: datos });
    const contenido = await respuesta.text();
    if (contenido.includes('Contraseña actualizada')) {
        alert('Contraseña actualizada. Ya puedes iniciar sesión.');
        closeModal();
    } else {
        alert('No se pudo cambiar la contraseña. Solicita un nuevo código.');
    }
});

// Modal de aviso de seguridad
const securityBtn = document.getElementById('securityBtn');
const securityModalOverlay = document.getElementById('securityModalOverlay');
const securityModalClose = document.getElementById('securityModalClose');
const closeSecurityBtn = document.getElementById('closeSecurityBtn');

securityBtn.addEventListener('click', function() {
    securityModalOverlay.classList.add('active');
});

function closeSecurityModal() {
    securityModalOverlay.classList.remove('active');
}

securityModalClose.addEventListener('click', closeSecurityModal);
closeSecurityBtn.addEventListener('click', closeSecurityModal);

securityModalOverlay.addEventListener('click', function(e) {
    if (e.target === securityModalOverlay) {
        closeSecurityModal();
    }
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