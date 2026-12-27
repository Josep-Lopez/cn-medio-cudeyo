-- 044: Calendario de entrenos con objetivos privados del entrenador y borradores
-- - entreno_objetivos: objetivos diarios/semanales privados por entrenador (semana guardada en el lunes)
-- - entrenos.compartido_at: fecha en que el entreno dejó de ser borrador (NULL = borrador solo visible por su autor)

CREATE TABLE IF NOT EXISTS entreno_objetivos (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,                 -- entrenador dueño (privado)
    tipo ENUM('dia','semana') NOT NULL,
    fecha DATE NOT NULL,                  -- semana: siempre el lunes
    texto TEXT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_objetivo (user_id, tipo, fecha),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE entrenos ADD COLUMN compartido_at DATETIME NULL AFTER created_at;
UPDATE entrenos SET compartido_at = created_at;
