<?php
$servidor = "localhost";
$usuario = "root";
$contraseña = "";
$base_datos = "banco_nacional";

$conexion = new mysqli($servidor, $usuario, $contraseña, $base_datos);

if ($conexion->connect_error) {
    die("Error de conexión: " . $conexion->connect_error);
}

echo "Conexión exitosa a la base de datos";
?>