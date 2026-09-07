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
    e.preventDefault();
    const usuario = document.querySelector('input[name="usuario"]').value.trim();
    const contrasena = passwordInput.value.trim();

    if (usuario === "" || contrasena === "") {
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

function openModal() {
    modalOverlay.classList.add('active');
    stepEmail.style.display = 'block';
    stepSent.style.display = 'none';
    recoveryInput.value = '';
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

sendRecoveryBtn.addEventListener('click', function() {
    if (recoveryInput.value.trim() === '') {
        alert('Por favor ingresa tu usuario o correo electrónico');
        return;
    }
    stepEmail.style.display = 'none';
    stepSent.style.display = 'block';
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