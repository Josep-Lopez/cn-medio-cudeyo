-- 040: Prueba popular (50 Libre Popular) con participantes escritos a mano
ALTER TABLE competicion_entrenador_programa MODIFY sexo ENUM('M','F','X') NOT NULL;

CREATE TABLE IF NOT EXISTS competicion_entrenador_populares (
    id INT AUTO_INCREMENT PRIMARY KEY,
    programa_id INT NOT NULL,
    nombre VARCHAR(100) NOT NULL,
    tiempo VARCHAR(20) DEFAULT NULL,
    tiempo_seg FLOAT DEFAULT NULL,
    FOREIGN KEY (programa_id) REFERENCES competicion_entrenador_programa(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE competicion_entrenador_series
    MODIFY user_id INT NULL,
    ADD COLUMN popular_id INT NULL AFTER user_id,
    ADD CONSTRAINT fk_series_popular FOREIGN KEY (popular_id) REFERENCES competicion_entrenador_populares(id) ON DELETE CASCADE;
