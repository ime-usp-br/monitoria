-- Diagnóstico prévio à migration HardenReferentialIntegrity (P0-C05).
-- Rode cada consulta antes de aplicar as novas FKs `restrict` em produção.
-- Qualquer linha retornada precisa ser corrigida (vínculo restaurado) ou
-- removida manualmente com autorização, pois a migration interrompe quando
-- encontra órfãos ou duplicatas.

-- school_classes
SELECT sc.id, sc.school_term_id FROM school_classes sc LEFT JOIN school_terms st ON st.id = sc.school_term_id WHERE st.id IS NULL;
SELECT sc.id, sc.department_id FROM school_classes sc LEFT JOIN departments d ON d.id = sc.department_id WHERE d.id IS NULL;
SELECT sc.codtur, sc.coddis, COUNT(*) FROM school_classes sc GROUP BY sc.codtur, sc.coddis HAVING COUNT(*) > 1;

-- instructors
SELECT i.id, i.department_id FROM instructors i LEFT JOIN departments d ON d.id = i.department_id WHERE d.id IS NULL;

-- requisitions
SELECT r.id, r.instructor_id FROM requisitions r LEFT JOIN instructors i ON i.id = r.instructor_id WHERE i.id IS NULL;
SELECT r.id, r.school_class_id FROM requisitions r LEFT JOIN school_classes sc ON sc.id = r.school_class_id WHERE sc.id IS NULL;

-- enrollments
SELECT e.id, e.student_id FROM enrollments e LEFT JOIN students s ON s.id = e.student_id WHERE s.id IS NULL;
SELECT e.id, e.school_class_id FROM enrollments e LEFT JOIN school_classes sc ON sc.id = e.school_class_id WHERE sc.id IS NULL;

-- school_records
SELECT sr.id, sr.student_id FROM school_records sr LEFT JOIN students s ON s.id = sr.student_id WHERE s.id IS NULL;
SELECT sr.id, sr.schoolterm_id FROM school_records sr LEFT JOIN school_terms st ON st.id = sr.schoolterm_id WHERE st.id IS NULL;

-- selections
SELECT sel.id, sel.student_id FROM selections sel LEFT JOIN students s ON s.id = sel.student_id WHERE s.id IS NULL;
SELECT sel.id, sel.school_class_id FROM selections sel LEFT JOIN school_classes sc ON sc.id = sel.school_class_id WHERE sc.id IS NULL;
SELECT sel.id, sel.enrollment_id FROM selections sel LEFT JOIN enrollments e ON e.id = sel.enrollment_id WHERE e.id IS NULL;
SELECT sel.id, sel.requisition_id FROM selections sel LEFT JOIN requisitions r ON r.id = sel.requisition_id WHERE r.id IS NULL;

-- frequencies
SELECT f.id, f.student_id FROM frequencies f LEFT JOIN students s ON s.id = f.student_id WHERE s.id IS NULL;
SELECT f.id, f.school_class_id FROM frequencies f LEFT JOIN school_classes sc ON sc.id = f.school_class_id WHERE sc.id IS NULL;

-- avaliações (novas FKs/uniques)
SELECT se.selection_id, COUNT(*) FROM self_evaluations se LEFT JOIN selections sel ON sel.id = se.selection_id WHERE sel.id IS NULL OR se.selection_id IS NULL GROUP BY se.selection_id;
SELECT se.selection_id, COUNT(*) FROM self_evaluations se GROUP BY se.selection_id HAVING COUNT(*) > 1;
SELECT ie.selection_id, COUNT(*) FROM instructor_evaluations ie LEFT JOIN selections sel ON sel.id = ie.selection_id WHERE sel.id IS NULL OR ie.selection_id IS NULL GROUP BY ie.selection_id;
SELECT ie.selection_id, COUNT(*) FROM instructor_evaluations ie GROUP BY ie.selection_id HAVING COUNT(*) > 1;

-- cursos (novas FKs/unique)
SELECT c.id, c.student_id FROM courses c LEFT JOIN students s ON s.id = c.student_id WHERE s.id IS NULL;
SELECT c.id, c.schoolterm_id FROM courses c LEFT JOIN school_terms st ON st.id = c.schoolterm_id WHERE st.id IS NULL;
SELECT c.student_id, c.schoolterm_id, COUNT(*) FROM courses c GROUP BY c.student_id, c.schoolterm_id HAVING COUNT(*) > 1;
