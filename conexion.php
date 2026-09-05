<?php
$servidor = "localhost";
$usuario = "root";
$contraseña = "";
$base_datos = "banco_nacional_changuinola";

$conexion = new mysqli($servidor, $usuario, $contraseña, $base_datos);

if ($conexion->connect_error) {
    die("Error de conexión: " . $conexion->connect_error);
}

echo "Conexión exitosa a banco_nacional_changuinola";
?>