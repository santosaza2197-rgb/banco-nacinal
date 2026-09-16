-- Solicitud y Asignación de Tarjetas.
-- Ejecutar en phpMyAdmin (o con el job activar_tarjetas.php ya creado).
-- Base: banco_nacional_changuinola.sql | Requiere tablas existentes: usuarios, cuentas, tarjetas.

-- 1) Catálogo de tipos de tarjeta (editable sin tocar código).
CREATE TABLE IF NOT EXISTS `tipos_tarjeta` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `codigo` VARCHAR(40) NOT NULL,
  `nombre` VARCHAR(100) NOT NULL,
  `categoria` ENUM('debito','credito') NOT NULL,
  `requiere_cuenta` TINYINT(1) NOT NULL DEFAULT 1,
  `requiere_ingresos` TINYINT(1) NOT NULL DEFAULT 0,
  `descripcion` VARCHAR(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_tipo_codigo` (`codigo`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 2) Requisitos por tipo de tarjeta (catálogo editable).
CREATE TABLE IF NOT EXISTS `requisitos_tarjeta` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `tipo_id` INT(11) NOT NULL,
  `nombre` VARCHAR(150) NOT NULL,
  `descripcion` VARCHAR(255) DEFAULT NULL,
  `obligatorio` TINYINT(1) NOT NULL DEFAULT 1,
  `orden` INT(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_req_tipo` (`tipo_id`),
  CONSTRAINT `fk_req_tipo` FOREIGN KEY (`tipo_id`) REFERENCES `tipos_tarjeta` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 3) Solicitudes del cliente.
CREATE TABLE IF NOT EXISTS `solicitudes_tarjeta` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `usuario_id` INT(11) NOT NULL,
  `cuenta_id` INT(11) DEFAULT NULL,
  `tipo_id` INT(11) NOT NULL,
  `nombre_completo` VARCHAR(150) NOT NULL,
  `cedula` VARCHAR(20) NOT NULL,
  `ingresos_mensuales` DECIMAL(12,2) DEFAULT NULL,
  `estado` ENUM('pendiente','aprobada','rechazada') NOT NULL DEFAULT 'pendiente',
  `fecha_solicitud` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `fecha_resolucion` DATETIME DEFAULT NULL,
  `resuelto_por` INT(11) DEFAULT NULL,
  `motivo` VARCHAR(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_sol_usuario` (`usuario_id`),
  KEY `idx_sol_estado` (`estado`),
  CONSTRAINT `fk_sol_usuario` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_sol_cuenta` FOREIGN KEY (`cuenta_id`) REFERENCES `cuentas` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_sol_tipo` FOREIGN KEY (`tipo_id`) REFERENCES `tipos_tarjeta` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_sol_admin` FOREIGN KEY (`resuelto_por`) REFERENCES `usuarios` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 4) Documentos cargados por solicitud (rutas en carpeta documentos_tarjetas/).
CREATE TABLE IF NOT EXISTS `solicitud_documentos` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `solicitud_id` INT(11) NOT NULL,
  `tipo_doc` ENUM('cedula','ingresos','actividad_agropecuaria','otro') NOT NULL,
  `ruta_archivo` VARCHAR(255) NOT NULL,
  `fecha_carga` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_doc_sol` (`solicitud_id`),
  CONSTRAINT `fk_doc_sol` FOREIGN KEY (`solicitud_id`) REFERENCES `solicitudes_tarjeta` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 5) La tarjeta asignada: estado de activación + trazabilidad.
ALTER TABLE `tarjetas`
  ADD COLUMN IF NOT EXISTS `tipo_id` INT(11) DEFAULT NULL AFTER `tipo`,
  ADD COLUMN IF NOT EXISTS `solicitud_id` INT(11) DEFAULT NULL AFTER `tipo_id`,
  ADD COLUMN IF NOT EXISTS `estado_activacion` ENUM('pendiente','activa') NOT NULL DEFAULT 'activa' AFTER `activa`,
  ADD COLUMN IF NOT EXISTS `fecha_asignacion` DATETIME DEFAULT NULL AFTER `estado_activacion`,
  ADD COLUMN IF NOT EXISTS `fecha_activacion_programada` DATETIME DEFAULT NULL AFTER `fecha_asignacion`,
  ADD COLUMN IF NOT EXISTS `fecha_activacion` DATETIME DEFAULT NULL AFTER `fecha_activacion_programada`,
  ADD COLUMN IF NOT EXISTS `asignado_por` INT(11) DEFAULT NULL AFTER `fecha_activacion`,
  ADD KEY `idx_tar_estado` (`estado_activacion`),
  ADD CONSTRAINT `fk_tar_tipo` FOREIGN KEY (`tipo_id`) REFERENCES `tipos_tarjeta` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_tar_sol` FOREIGN KEY (`solicitud_id`) REFERENCES `solicitudes_tarjeta` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_tar_admin` FOREIGN KEY (`asignado_por`) REFERENCES `usuarios` (`id`) ON DELETE SET NULL ON UPDATE CASCADE;

-- Las tarjetas viejas (sin tipo) quedan como debito_clave si existe el catálogo.
-- (Se ejecuta después de sembrar el catálogo; es seguro repetirlo.)

-- 6) Estado de requisitos por tarjeta asignada.
CREATE TABLE IF NOT EXISTS `tarjeta_requisitos` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `tarjeta_id` INT(11) NOT NULL,
  `requisito_id` INT(11) NOT NULL,
  `cumplido` TINYINT(1) NOT NULL DEFAULT 0,
  `verificado_por` INT(11) DEFAULT NULL,
  `fecha_verificacion` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_tar_req` (`tarjeta_id`, `requisito_id`),
  KEY `idx_tr_tarjeta` (`tarjeta_id`),
  CONSTRAINT `fk_tr_tarjeta` FOREIGN KEY (`tarjeta_id`) REFERENCES `tarjetas` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_tr_requisito` FOREIGN KEY (`requisito_id`) REFERENCES `requisitos_tarjeta` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_tr_admin` FOREIGN KEY (`verificado_por`) REFERENCES `usuarios` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 7) Historial de estados por tarjeta (auditoría).
CREATE TABLE IF NOT EXISTS `tarjeta_historial` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `tarjeta_id` INT(11) NOT NULL,
  `estado_anterior` VARCHAR(40) DEFAULT NULL,
  `estado_nuevo` VARCHAR(40) NOT NULL,
  `cambiado_por` INT(11) DEFAULT NULL,
  `detalle` VARCHAR(255) DEFAULT NULL,
  `fecha` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_th_tarjeta` (`tarjeta_id`),
  CONSTRAINT `fk_th_tarjeta` FOREIGN KEY (`tarjeta_id`) REFERENCES `tarjetas` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_th_admin` FOREIGN KEY (`cambiado_por`) REFERENCES `usuarios` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 8) Catálogo inicial de tipos.
INSERT IGNORE INTO `tipos_tarjeta` (`codigo`, `nombre`, `categoria`, `requiere_cuenta`, `requiere_ingresos`, `descripcion`) VALUES
('debito_clave', 'Tarjeta Débito Clave', 'debito', 1, 0, 'Débito para persona natural con cuenta de ahorro o corriente.'),
('visa_debito_ben', 'Tarjeta Visa Débito BEN', 'debito', 0, 0, 'Débito con número de celular activo; no requiere cuenta bancaria.'),
('visa_clasica', 'Visa Clásica', 'credito', 1, 1, 'Crédito con copia de cédula y evidencia de ingresos.'),
('visa_dorada', 'Visa Dorada', 'credito', 1, 1, 'Crédito con copia de cédula y evidencia de ingresos.'),
('visa_vive_panama', 'Visa Vive Panamá', 'credito', 1, 1, 'Crédito con copia de cédula y evidencia de ingresos.'),
('visa_agropecuaria', 'Visa Agropecuaria', 'credito', 1, 1, 'Crédito para actividad agropecuaria con evidencia del rubro.');

-- 9) Requisitos por tipo (usando los ids del catálogo).
INSERT INTO `requisitos_tarjeta` (`tipo_id`, `nombre`, `descripcion`, `obligatorio`, `orden`)
SELECT t.id, r.nombre, r.descripcion, r.obligatorio, r.orden FROM `tipos_tarjeta` AS t
INNER JOIN (
  SELECT 'debito_clave' AS codigo, 'Persona natural' AS nombre, 'El solicitante debe ser persona natural.' AS descripcion, 1 AS obligatorio, 1 AS orden UNION ALL
  SELECT 'debito_clave', 'Cuenta de ahorro o corriente', 'Debe tener una cuenta activa a su nombre.', 1, 2 UNION ALL
  SELECT 'debito_clave', 'Cédula vigente', 'Copia de cédula vigente cargada en la solicitud.', 1, 3 UNION ALL
  SELECT 'visa_debito_ben', 'Número de celular activo', 'Línea celular activa a nombre del solicitante.', 1, 1 UNION ALL
  SELECT 'visa_clasica', 'Copia de cédula', 'Copia legible de la cédula vigente.', 1, 1 UNION ALL
  SELECT 'visa_clasica', 'Evidencia de ingresos', 'Constancia de ingresos o talonario reciente.', 1, 2 UNION ALL
  SELECT 'visa_clasica', 'Solicitud de crédito', 'Formulario de solicitud firmado.', 1, 3 UNION ALL
  SELECT 'visa_dorada', 'Copia de cédula', 'Copia legible de la cédula vigente.', 1, 1 UNION ALL
  SELECT 'visa_dorada', 'Evidencia de ingresos', 'Constancia de ingresos o talonario reciente.', 1, 2 UNION ALL
  SELECT 'visa_dorada', 'Solicitud de crédito', 'Formulario de solicitud firmado.', 1, 3 UNION ALL
  SELECT 'visa_vive_panama', 'Copia de cédula', 'Copia legible de la cédula vigente.', 1, 1 UNION ALL
  SELECT 'visa_vive_panama', 'Evidencia de ingresos', 'Constancia de ingresos o talonario reciente.', 1, 2 UNION ALL
  SELECT 'visa_vive_panama', 'Solicitud de crédito', 'Formulario de solicitud firmado.', 1, 3 UNION ALL
  SELECT 'visa_agropecuaria', 'Copia de cédula', 'Copia legible de la cédula vigente.', 1, 1 UNION ALL
  SELECT 'visa_agropecuaria', 'Evidencia de ingresos', 'Constancia de ingresos o talonario reciente.', 1, 2 UNION ALL
  SELECT 'visa_agropecuaria', 'Solicitud de crédito', 'Formulario de solicitud firmado.', 1, 3 UNION ALL
  SELECT 'visa_agropecuaria', 'Evidencia de actividad agropecuaria', 'Prueba del rubro agropecuario (finca, registro o certificación).', 1, 4
) AS r ON r.codigo = t.codigo
WHERE NOT EXISTS (SELECT 1 FROM `requisitos_tarjeta` AS x WHERE x.tipo_id = t.id AND x.nombre = r.nombre);
