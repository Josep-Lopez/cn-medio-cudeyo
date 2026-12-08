-- 038: La convocatoria no la ven los nadadores hasta que se publica
ALTER TABLE competicion_entrenador ADD COLUMN convocatoria_publicada_at DATETIME NULL DEFAULT NULL;
-- Las competiciones existentes ya eran visibles: se quedan publicadas
UPDATE competicion_entrenador SET convocatoria_publicada_at = NOW();
