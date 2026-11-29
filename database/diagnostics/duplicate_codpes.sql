-- Diagnóstico prévio à migration 2026_11_29_000011 (codpes único).
-- Execute em homologação e confira antes de migrar produção.
SELECT 'users' AS tabela, codpes, COUNT(*) AS total, MAX(id) AS manter_id
FROM users WHERE codpes IS NOT NULL GROUP BY codpes HAVING COUNT(*) > 1
UNION ALL
SELECT 'students', codpes, COUNT(*), MAX(id)
FROM students WHERE codpes IS NOT NULL GROUP BY codpes HAVING COUNT(*) > 1
UNION ALL
SELECT 'instructors', codpes, COUNT(*), MAX(id)
FROM instructors WHERE codpes IS NOT NULL GROUP BY codpes HAVING COUNT(*) > 1;
