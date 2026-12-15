-- EduPulse Migration 003: Faculty/Staff Role, Course Assignment, RBAC & Daily Attendance
-- Safe, idempotent, non-destructive migration for MySQL 8.0+.

SET NAMES utf8mb4;

-- 1. Faculty / Staff accounts table
CREATE TABLE IF NOT EXISTS `faculty` (
  `faculty_id` int NOT NULL AUTO_INCREMENT,
  `employee_id` varchar(50) NOT NULL,
  `password` varchar(255) NOT NULL,
  `full_name` varchar(100) NOT NULL,
  `email` varchar(100) NOT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `department` varchar(100) DEFAULT 'Computer Science & Engineering',
  `designation` varchar(100) DEFAULT 'Assistant Professor',
  `status` enum('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`faculty_id`),
  UNIQUE KEY `uq_faculty_employee_id` (`employee_id`),
  UNIQUE KEY `uq_faculty_email` (`email`),
  KEY `idx_faculty_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Add status column to admin (idempotent)
SET @col_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin' AND COLUMN_NAME = 'status'
);
SET @sql_stmt := IF(
  @col_exists = 0,
  'ALTER TABLE `admin` ADD COLUMN `status` enum(''active'',''inactive'') NOT NULL DEFAULT ''active'' AFTER `email`',
  'SELECT "admin.status already exists" AS migration_info'
);
PREPARE s FROM @sql_stmt; EXECUTE s; DEALLOCATE PREPARE s;

-- 3. Add status column to students (idempotent)
SET @col_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'students' AND COLUMN_NAME = 'status'
);
SET @sql_stmt := IF(
  @col_exists = 0,
  'ALTER TABLE `students` ADD COLUMN `status` enum(''active'',''inactive'') NOT NULL DEFAULT ''active'' AFTER `profile_photo`, ADD KEY `idx_students_status` (`status`)',
  'SELECT "students.status already exists" AS migration_info'
);
PREPARE s FROM @sql_stmt; EXECUTE s; DEALLOCATE PREPARE s;

-- 4. Link courses to faculty via courses.faculty_id (idempotent)
SET @col_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courses' AND COLUMN_NAME = 'faculty_id'
);
SET @sql_stmt := IF(
  @col_exists = 0,
  'ALTER TABLE `courses` ADD COLUMN `faculty_id` int DEFAULT NULL AFTER `semester`, ADD KEY `idx_courses_faculty` (`faculty_id`), ADD CONSTRAINT `fk_courses_faculty` FOREIGN KEY (`faculty_id`) REFERENCES `faculty` (`faculty_id`) ON DELETE SET NULL ON UPDATE CASCADE',
  'SELECT "courses.faculty_id already exists" AS migration_info'
);
PREPARE s FROM @sql_stmt; EXECUTE s; DEALLOCATE PREPARE s;

-- 5. Daily attendance records table (prevents duplicate student+course+date entries)
CREATE TABLE IF NOT EXISTS `attendance_records` (
  `record_id` int NOT NULL AUTO_INCREMENT,
  `student_id` int NOT NULL,
  `course_id` int NOT NULL,
  `semester` int NOT NULL,
  `attendance_date` date NOT NULL,
  `status` enum('Present','Absent','Late','Excused') NOT NULL DEFAULT 'Present',
  `marked_by_faculty_id` int DEFAULT NULL,
  `remarks` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`record_id`),
  UNIQUE KEY `uq_attendance_student_course_date` (`student_id`, `course_id`, `attendance_date`),
  KEY `idx_att_rec_course_date` (`course_id`, `attendance_date`),
  KEY `idx_att_rec_faculty` (`marked_by_faculty_id`),
  CONSTRAINT `fk_att_rec_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_att_rec_course` FOREIGN KEY (`course_id`) REFERENCES `courses` (`course_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_att_rec_faculty` FOREIGN KEY (`marked_by_faculty_id`) REFERENCES `faculty` (`faculty_id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Audit column on grades for faculty marks updates (idempotent)
SET @col_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'grades' AND COLUMN_NAME = 'updated_by_faculty_id'
);
SET @sql_stmt := IF(
  @col_exists = 0,
  'ALTER TABLE `grades` ADD COLUMN `updated_by_faculty_id` int DEFAULT NULL, ADD COLUMN `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, ADD KEY `idx_grades_faculty` (`updated_by_faculty_id`), ADD CONSTRAINT `fk_grades_faculty` FOREIGN KEY (`updated_by_faculty_id`) REFERENCES `faculty` (`faculty_id`) ON DELETE SET NULL ON UPDATE CASCADE',
  'SELECT "grades.updated_by_faculty_id already exists" AS migration_info'
);
PREPARE s FROM @sql_stmt; EXECUTE s; DEALLOCATE PREPARE s;

-- 7. Faculty ownership, attachment, and publish status on assignments (idempotent)
SET @col_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'assignments' AND COLUMN_NAME = 'created_by_faculty_id'
);
SET @sql_stmt := IF(
  @col_exists = 0,
  'ALTER TABLE `assignments` ADD COLUMN `created_by_faculty_id` int DEFAULT NULL AFTER `created_by_admin_id`, ADD COLUMN `attachment_path` varchar(255) DEFAULT NULL AFTER `description`, ADD COLUMN `status` enum(''draft'',''published'') NOT NULL DEFAULT ''published'' AFTER `priority`, ADD KEY `idx_assignments_faculty` (`created_by_faculty_id`), ADD CONSTRAINT `fk_assignments_faculty` FOREIGN KEY (`created_by_faculty_id`) REFERENCES `faculty` (`faculty_id`) ON DELETE SET NULL ON UPDATE CASCADE',
  'SELECT "assignments faculty columns already exist" AS migration_info'
);
PREPARE s FROM @sql_stmt; EXECUTE s; DEALLOCATE PREPARE s;

-- 8. Faculty grader tracking on assignment_submissions (idempotent)
SET @col_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'assignment_submissions' AND COLUMN_NAME = 'graded_by_faculty_id'
);
SET @sql_stmt := IF(
  @col_exists = 0,
  'ALTER TABLE `assignment_submissions` ADD COLUMN `graded_by_faculty_id` int DEFAULT NULL AFTER `graded_by_admin_id`, ADD KEY `idx_submissions_faculty` (`graded_by_faculty_id`), ADD CONSTRAINT `fk_submissions_faculty` FOREIGN KEY (`graded_by_faculty_id`) REFERENCES `faculty` (`faculty_id`) ON DELETE SET NULL ON UPDATE CASCADE',
  'SELECT "assignment_submissions.graded_by_faculty_id already exists" AS migration_info'
);
PREPARE s FROM @sql_stmt; EXECUTE s; DEALLOCATE PREPARE s;

-- 9. Faculty management tracking on extracurricular_activities (idempotent)
SET @col_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'extracurricular_activities' AND COLUMN_NAME = 'managed_by_faculty_id'
);
SET @sql_stmt := IF(
  @col_exists = 0,
  'ALTER TABLE `extracurricular_activities` ADD COLUMN `managed_by_faculty_id` int DEFAULT NULL, ADD KEY `idx_activities_faculty` (`managed_by_faculty_id`), ADD CONSTRAINT `fk_activities_faculty` FOREIGN KEY (`managed_by_faculty_id`) REFERENCES `faculty` (`faculty_id`) ON DELETE SET NULL ON UPDATE CASCADE',
  'SELECT "extracurricular_activities.managed_by_faculty_id already exists" AS migration_info'
);
PREPARE s FROM @sql_stmt; EXECUTE s; DEALLOCATE PREPARE s;

-- 10. Seed default faculty accounts matching existing courses (safe INSERT IGNORE)
-- Demo password for seeded faculty accounts: Faculty@123
INSERT IGNORE INTO `faculty` (`employee_id`, `password`, `full_name`, `email`, `phone`, `department`, `designation`, `status`) VALUES
('FAC001', '$2y$10$tyV02f22r30iWcfYYoxWkewojMP4xJvX7F1x17WitBNlNfUuxtR6K', 'Dr. Sarah Connor', 'sconnor@edutrack.com', '9876511001', 'Computer Science & Engineering', 'Associate Professor', 'active'),
('FAC002', '$2y$10$tyV02f22r30iWcfYYoxWkewojMP4xJvX7F1x17WitBNlNfUuxtR6K', 'Prof. Charles Xavier', 'cxavier@edutrack.com', '9876511002', 'Computer Science & Engineering', 'Professor', 'active'),
('FAC003', '$2y$10$tyV02f22r30iWcfYYoxWkewojMP4xJvX7F1x17WitBNlNfUuxtR6K', 'Dr. Alan Turing', 'aturing@edutrack.com', '9876511003', 'Computer Science & Engineering', 'Professor', 'active'),
('FAC004', '$2y$10$tyV02f22r30iWcfYYoxWkewojMP4xJvX7F1x17WitBNlNfUuxtR6K', 'Prof. Grace Hopper', 'ghopper@edutrack.com', '9876511004', 'Computer Science & Engineering', 'Associate Professor', 'active'),
('FAC005', '$2y$10$tyV02f22r30iWcfYYoxWkewojMP4xJvX7F1x17WitBNlNfUuxtR6K', 'Mr. Tim Berners-Lee', 'timbl@edutrack.com', '9876511005', 'Computer Science & Engineering', 'Assistant Professor', 'active');

-- Link existing courses to seeded faculty where faculty_id is not yet assigned
UPDATE `courses` c
JOIN `faculty` f ON LOWER(c.faculty_email) = LOWER(f.email)
SET c.faculty_id = f.faculty_id
WHERE c.faculty_id IS NULL;
