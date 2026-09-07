<?php
// Por ahora solo visual, sin lógica todavía
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Login - Banco Nacional</title>
    <link rel="stylesheet" href="loing.css">
</head>
<body>
    <div class="brand-corner">
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="28" height="28" fill="white">
            <path d="M12 2L2 8v2h20V8L12 2zm-8 9v8h3v-8H4zm5 0v8h3v-8H9zm5 0v8h3v-8h-3zm5 0v8h3v-8h-3zM2 21h20v-2H2v2z"/>
        </svg>
        <span>BANCO<br>NACIONAL</span>
    </div>

    <div class="login-container">
        <div class="bank-icon">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="40" height="40" fill="white">
                <path d="M12 2L2 8v2h20V8L12 2zm-8 9v8h3v-8H4zm5 0v8h3v-8H9zm5 0v8h3v-8h-3zm5 0v8h3v-8h-3zM2 21h20v-2H2v2z"/>
            </svg>
        </div>
        <h2>BANCO NACIONAL</h2>
        <div class="underline"></div>
        <p class="subtitle">BIENVENIDO</p>

        <form id="loginForm">
            <label class="field-label" for="usuario">Usuario</label>
            <div class="input-group">
                <span class="icon">👤</span>
                <input type="text" name="usuario" id="usuario" placeholder="Ingresa tu usuario">
            </div>

            <label class="field-label" for="passwordInput">Contraseña</label>
            <div class="input-group">
                <span class="icon">🔒</span>
                <input type="password" name="contrasena" id="passwordInput" placeholder="Ingresa tu contraseña">
                <span class="toggle-password" id="togglePassword">👁️</span>
            </div>

            <div class="row-options">
                <label class="checkbox-label">
                    <input type="checkbox" id="recordar">
                    Recordar usuario
                </label>
                <a href="#" class="forgot-link" id="forgotLink">¿Olvidaste tu contraseña?</a>
            </div>

            <button type="submit" class="btn-primary">
                🔒 Iniciar sesión
            </button>

            <div class="divider">
                <span>o</span>
            </div>

            <button type="button" class="btn-secondary" id="securityBtn">
                🛡️ Aviso de seguridad
            </button>

            <p class="footer-note">🔒 Tu información está protegida con altos estándares de seguridad.</p>
        </form>
    </div>

    <!-- Modal de recuperar contraseña -->
    <div class="modal-overlay" id="modalOverlay">
        <div class="modal-box">
            <button class="modal-close" id="modalClose">✕</button>

            <div id="stepEmail">
                <div class="modal-icon">🔑</div>
                <h3>Recuperar contraseña</h3>
                <p class="modal-text">Ingresa tu usuario o correo electrónico y te enviaremos un enlace para restablecer tu contraseña.</p>

                <label class="field-label" for="recoveryInput">Usuario o correo electrónico</label>
                <div class="input-group">
                    <span class="icon">✉️</span>
                    <input type="text" id="recoveryInput" placeholder="Ingresa tu usuario o correo">
                </div>

                <button type="button" class="btn-primary" id="sendRecoveryBtn">Enviar enlace de recuperación</button>
                <button type="button" class="btn-secondary" id="backToLoginBtn">Volver a inicio de sesión</button>
            </div>

            <div id="stepSent" style="display: none;">
                <div class="modal-icon">✅</div>
                <h3>Revisa tu correo</h3>
                <p class="modal-text">Si el usuario o correo existe en nuestro sistema, te hemos enviado un enlace para restablecer tu contraseña. Revisa también la carpeta de spam.</p>
                <button type="button" class="btn-primary" id="closeAfterSentBtn">Entendido</button>
            </div>
        </div>
    </div>

    <!-- Modal de aviso de seguridad -->
    <div class="modal-overlay" id="securityModalOverlay">
        <div class="modal-box">
            <button class="modal-close" id="securityModalClose">✕</button>
            <div class="modal-icon">🛡️</div>
            <h3>Aviso de seguridad</h3>
            <p class="modal-text" style="text-align: left;">
                Banco Nacional nunca te pedirá tu contraseña completa por teléfono, correo o mensaje.<br><br>
                • Verifica siempre que estés en el sitio oficial antes de ingresar tus datos.<br><br>
                • No compartas tus códigos de verificación con nadie, ni siquiera con personal del banco.<br><br>
                • Si sospechas de un fraude, contacta a nuestra línea de atención inmediatamente.
            </p>
            </p>
            <button type="button" class="btn-primary" id="closeSecurityBtn">Entendido</button>
        </div>
    </div>

    <script src="loing.js"></script>
</body>
</html>