-- 039: Series de salida: programa de pruebas (orden + sexo) y series generadas guardadas
ALTER TABLE competicion_entrenador ADD COLUMN series_generadas_at DATETIME NULL DEFAULT NULL;

CREATE TABLE IF NOT EXISTS competicion_entrenador_programa (
    id INT AUTO_INCREMENT PRIMARY KEY,
    competicion_id INT NOT NULL,
    orden INT NOT NULL,
    prueba VARCHAR(10) NOT NULL,
    sexo ENUM('M','F') NOT NULL,
    UNIQUE KEY uq_programa (competicion_id, prueba, sexo),
    FOREIGN KEY (competicion_id) REFERENCES competicion_entrenador(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS competicion_entrenador_series (
    id INT AUTO_INCREMENT PRIMARY KEY,
    programa_id INT NOT NULL,
    serie INT NOT NULL,
    calle INT NOT NULL,
    user_id INT NOT NULL,
    marca_tiempo VARCHAR(20) DEFAULT NULL,
    marca_seg FLOAT DEFAULT NULL,
    UNIQUE KEY uq_serie_calle (programa_id, serie, calle),
    FOREIGN KEY (programa_id) REFERENCES competicion_entrenador_programa(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
