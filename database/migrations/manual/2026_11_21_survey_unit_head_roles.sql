-- Survey unit heads (user, 2026-11-21): Checking & Passing (Survey Plan) moves under "Head of GKN Unit" (GKN) and
-- "Head of Examination/Verification" (Examination/Verification); only the head of each unit sees it.
-- Target: sqlsrv (klas @ 10.50.1.1). Idempotent: inserts only when missing. Department 4 = Survey.
-- Grant per user by adding the name to users.assign_role (User Account screen). Nobody holds them at creation.
-- Undo: DELETE FROM user_roles WHERE department_id = 4 AND name IN (the two names below)
--       after removing them from every users.assign_role.

INSERT INTO user_roles (name, guard_name, description, department_id, level, user_type, is_active, created_at, updated_at)
SELECT 'Survey - Head of GKN Unit', 'web', 'Survey: Head of GKN Unit, Checking & Passing (Survey Plan) of public plans', 4, 'High', 'Operations', 1, GETDATE(), GETDATE()
WHERE NOT EXISTS (SELECT 1 FROM user_roles u WHERE u.name = 'Survey - Head of GKN Unit');

INSERT INTO user_roles (name, guard_name, description, department_id, level, user_type, is_active, created_at, updated_at)
SELECT 'Survey - Head of Examination/Verification', 'web', 'Survey: Head of Examination/Verification, Checking & Passing (Survey Plan) of private plans', 4, 'High', 'Operations', 1, GETDATE(), GETDATE()
WHERE NOT EXISTS (SELECT 1 FROM user_roles u WHERE u.name = 'Survey - Head of Examination/Verification');
