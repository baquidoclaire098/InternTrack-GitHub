SET FOREIGN_KEY_CHECKS=0;
SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;


CREATE TABLE attendance (
  attendance_id int(11) NOT NULL,
  assignment_id int(11) NOT NULL,
  attendance_date date NOT NULL,
  time_in datetime DEFAULT NULL,
  time_out datetime DEFAULT NULL,
  rendered_hours decimal(6,2) NOT NULL DEFAULT 0.00,
  status enum('pending','verified','rejected') NOT NULL DEFAULT 'pending',
  verified_by int(11) DEFAULT NULL,
  created_at timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE companies (
  company_id int(11) NOT NULL,
  company_name varchar(150) NOT NULL,
  company_address text DEFAULT NULL,
  contact_person varchar(100) DEFAULT NULL,
  contact_number varchar(20) DEFAULT NULL,
  created_at timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE coordinator_approved_emails (
  id int(11) NOT NULL,
  email varchar(150) NOT NULL,
  created_at timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE coordinator_invitations (
  invitation_id int(11) NOT NULL,
  code_hash char(64) NOT NULL,
  is_used tinyint(1) NOT NULL DEFAULT 0,
  used_by int(11) DEFAULT NULL,
  created_at timestamp NOT NULL DEFAULT current_timestamp(),
  expires_at datetime NOT NULL,
  used_at datetime DEFAULT NULL,
  invited_email varchar(150) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE email_verifications (
  verification_id int(11) NOT NULL,
  email varchar(150) NOT NULL,
  session_token_hash char(64) DEFAULT NULL,
  otp_hash varchar(255) NOT NULL,
  expires_at datetime NOT NULL,
  attempts int(10) UNSIGNED NOT NULL DEFAULT 0,
  last_sent_at datetime NOT NULL,
  verified_at datetime DEFAULT NULL,
  created_at timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE evaluations (
  evaluation_id int(11) NOT NULL,
  assignment_id int(11) NOT NULL,
  supervisor_id int(11) NOT NULL,
  work_performance int(2) NOT NULL,
  attendance_rating int(2) NOT NULL,
  professionalism int(2) NOT NULL,
  overall_rating decimal(3,2) NOT NULL,
  feedback text DEFAULT NULL,
  created_at timestamp NOT NULL DEFAULT current_timestamp(),
  is_read tinyint(1) NOT NULL DEFAULT 0,
  read_at datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE internship_assignments (
  assignment_id int(11) NOT NULL,
  student_id int(11) NOT NULL,
  company_id int(11) NOT NULL,
  supervisor_id int(11) NOT NULL,
  start_date date NOT NULL,
  end_date date DEFAULT NULL,
  required_hours int(11) NOT NULL,
  status enum('active','transferred','completed') NOT NULL DEFAULT 'active',
  transfer_reason text DEFAULT NULL,
  created_at timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE notifications (
  notification_id int(11) NOT NULL,
  user_id int(11) NOT NULL,
  notification_key varchar(191) DEFAULT NULL,
  title varchar(150) NOT NULL,
  message text NOT NULL,
  is_read tinyint(1) NOT NULL DEFAULT 0,
  created_at timestamp NOT NULL DEFAULT current_timestamp(),
  read_at timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE password_reset_tokens (
  reset_id int(11) NOT NULL,
  user_id int(11) NOT NULL,
  token_hash char(64) NOT NULL,
  expires_at datetime NOT NULL,
  used_at datetime DEFAULT NULL,
  created_at timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE students (
  student_id int(11) NOT NULL,
  user_id int(11) NOT NULL,
  school_id varchar(30) NOT NULL,
  program varchar(100) NOT NULL,
  year_level int(2) NOT NULL,
  contact_number varchar(20) DEFAULT NULL,
  address text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE student_qr_tokens (
  qr_id int(11) NOT NULL,
  student_id int(11) NOT NULL,
  token_hash char(64) NOT NULL,
  is_active tinyint(1) NOT NULL DEFAULT 1,
  created_at timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE supervisors (
  supervisor_id int(11) NOT NULL,
  user_id int(11) NOT NULL,
  company_id int(11) NOT NULL,
  position varchar(100) DEFAULT NULL,
  contact_number varchar(20) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE supervisor_assignment_views (
  view_id int(11) NOT NULL,
  assignment_id int(11) NOT NULL,
  supervisor_id int(11) NOT NULL,
  viewed_at datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE supervisor_submission_views (
  view_id int(11) NOT NULL,
  submission_id int(11) NOT NULL,
  supervisor_id int(11) NOT NULL,
  viewed_at datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE tasks (
  task_id int(11) NOT NULL,
  assignment_id int(11) NOT NULL,
  task_title varchar(150) NOT NULL,
  description_date text DEFAULT NULL,
  assigned_date date NOT NULL,
  due_date datetime DEFAULT NULL,
  status enum('pending','in_progress','submitted','completed') NOT NULL DEFAULT 'pending',
  created_at timestamp NOT NULL DEFAULT current_timestamp(),
  updated_at timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE task_submissions (
  submission_id int(11) NOT NULL,
  task_id int(11) NOT NULL,
  file_path varchar(225) DEFAULT NULL,
  original_file_name varchar(255) DEFAULT NULL,
  submission_url varchar(2048) DEFAULT NULL,
  submission_notes text DEFAULT NULL,
  submitted_at timestamp NOT NULL DEFAULT current_timestamp(),
  review_status enum('pending','approved','revision_required') NOT NULL DEFAULT 'pending',
  supervisor_feedback text DEFAULT NULL,
  reviewed_at timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE users (
  user_id int(11) NOT NULL,
  full_name varchar(100) NOT NULL,
  email varchar(150) NOT NULL,
  email_verified_at datetime DEFAULT NULL,
  password_hash varchar(255) NOT NULL,
  role enum('student','coordinator','supervisor') NOT NULL,
  account_status enum('active','inactive','pending','rejected') NOT NULL DEFAULT 'active',
  created_at timestamp NOT NULL DEFAULT current_timestamp(),
  profile_photo varchar(255) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


ALTER TABLE attendance
  ADD PRIMARY KEY (attendance_id),
  ADD KEY verified_by (verified_by),
  ADD KEY assignment_id (assignment_id);

ALTER TABLE companies
  ADD PRIMARY KEY (company_id);

ALTER TABLE coordinator_approved_emails
  ADD PRIMARY KEY (id),
  ADD UNIQUE KEY email (email);

ALTER TABLE coordinator_invitations
  ADD PRIMARY KEY (invitation_id),
  ADD UNIQUE KEY code_hash (code_hash),
  ADD KEY used_by (used_by);

ALTER TABLE email_verifications
  ADD PRIMARY KEY (verification_id),
  ADD UNIQUE KEY email (email);

ALTER TABLE evaluations
  ADD PRIMARY KEY (evaluation_id),
  ADD KEY assignment_id (assignment_id),
  ADD KEY supervisor_id (supervisor_id);

ALTER TABLE internship_assignments
  ADD PRIMARY KEY (assignment_id),
  ADD KEY student_id (student_id),
  ADD KEY company_id (company_id),
  ADD KEY supervisor_id (supervisor_id);

ALTER TABLE notifications
  ADD PRIMARY KEY (notification_id),
  ADD UNIQUE KEY unique_user_notification (user_id,notification_key),
  ADD KEY user_id (user_id);

ALTER TABLE password_reset_tokens
  ADD PRIMARY KEY (reset_id),
  ADD UNIQUE KEY token_hash (token_hash),
  ADD KEY user_id (user_id);

ALTER TABLE students
  ADD PRIMARY KEY (student_id),
  ADD UNIQUE KEY user_id (user_id),
  ADD UNIQUE KEY school_id (school_id);

ALTER TABLE student_qr_tokens
  ADD PRIMARY KEY (qr_id),
  ADD UNIQUE KEY student_id (student_id),
  ADD UNIQUE KEY token_hash (token_hash);

ALTER TABLE supervisors
  ADD PRIMARY KEY (supervisor_id),
  ADD UNIQUE KEY user_id (user_id),
  ADD KEY company_id (company_id);

ALTER TABLE supervisor_assignment_views
  ADD PRIMARY KEY (view_id),
  ADD UNIQUE KEY unique_assignment_supervisor (assignment_id,supervisor_id),
  ADD KEY supervisor_id (supervisor_id);

ALTER TABLE supervisor_submission_views
  ADD PRIMARY KEY (view_id),
  ADD UNIQUE KEY unique_submission_supervisor (submission_id,supervisor_id),
  ADD KEY supervisor_id (supervisor_id);

ALTER TABLE tasks
  ADD PRIMARY KEY (task_id),
  ADD KEY assignment_id (assignment_id);

ALTER TABLE task_submissions
  ADD PRIMARY KEY (submission_id),
  ADD KEY task_id (task_id);

ALTER TABLE users
  ADD PRIMARY KEY (user_id),
  ADD UNIQUE KEY email (email);


ALTER TABLE attendance
  MODIFY attendance_id int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE companies
  MODIFY company_id int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE coordinator_approved_emails
  MODIFY id int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE coordinator_invitations
  MODIFY invitation_id int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE email_verifications
  MODIFY verification_id int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE evaluations
  MODIFY evaluation_id int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE internship_assignments
  MODIFY assignment_id int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE notifications
  MODIFY notification_id int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE password_reset_tokens
  MODIFY reset_id int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE students
  MODIFY student_id int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE student_qr_tokens
  MODIFY qr_id int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE supervisors
  MODIFY supervisor_id int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE supervisor_assignment_views
  MODIFY view_id int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE supervisor_submission_views
  MODIFY view_id int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE tasks
  MODIFY task_id int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE task_submissions
  MODIFY submission_id int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE users
  MODIFY user_id int(11) NOT NULL AUTO_INCREMENT;


ALTER TABLE attendance
  ADD CONSTRAINT fk_attendance_assignments FOREIGN KEY (assignment_id) REFERENCES internship_assignments (assignment_id) ON UPDATE CASCADE,
  ADD CONSTRAINT fk_attendance_users FOREIGN KEY (verified_by) REFERENCES `users` (user_id) ON DELETE SET NULL ON UPDATE CASCADE;

ALTER TABLE coordinator_invitations
  ADD CONSTRAINT coordinator_invitations_ibfk_1 FOREIGN KEY (used_by) REFERENCES `users` (user_id) ON DELETE SET NULL;

ALTER TABLE evaluations
  ADD CONSTRAINT fk_evaluations_assignments FOREIGN KEY (assignment_id) REFERENCES internship_assignments (assignment_id) ON UPDATE CASCADE,
  ADD CONSTRAINT fk_evaulations_supervisors FOREIGN KEY (supervisor_id) REFERENCES supervisors (supervisor_id) ON UPDATE CASCADE;

ALTER TABLE internship_assignments
  ADD CONSTRAINT fk_assignments_companies FOREIGN KEY (company_id) REFERENCES companies (company_id) ON UPDATE CASCADE,
  ADD CONSTRAINT fk_assignments_students FOREIGN KEY (student_id) REFERENCES students (student_id) ON UPDATE CASCADE,
  ADD CONSTRAINT fk_assignments_supervisors FOREIGN KEY (supervisor_id) REFERENCES supervisors (supervisor_id) ON UPDATE CASCADE;

ALTER TABLE notifications
  ADD CONSTRAINT fk_notifications_users FOREIGN KEY (user_id) REFERENCES `users` (user_id) ON DELETE CASCADE ON UPDATE CASCADE;

ALTER TABLE password_reset_tokens
  ADD CONSTRAINT password_reset_tokens_ibfk_1 FOREIGN KEY (user_id) REFERENCES `users` (user_id) ON DELETE CASCADE;

ALTER TABLE students
  ADD CONSTRAINT fk_students_users FOREIGN KEY (user_id) REFERENCES `users` (user_id) ON UPDATE CASCADE;

ALTER TABLE student_qr_tokens
  ADD CONSTRAINT fk_student_qr_student FOREIGN KEY (student_id) REFERENCES students (student_id) ON DELETE CASCADE;

ALTER TABLE supervisors
  ADD CONSTRAINT fk_supervisors_companies FOREIGN KEY (company_id) REFERENCES companies (company_id) ON UPDATE CASCADE,
  ADD CONSTRAINT fk_supervisors_users FOREIGN KEY (user_id) REFERENCES `users` (user_id) ON UPDATE CASCADE;

ALTER TABLE supervisor_assignment_views
  ADD CONSTRAINT supervisor_assignment_views_ibfk_1 FOREIGN KEY (assignment_id) REFERENCES internship_assignments (assignment_id) ON DELETE CASCADE,
  ADD CONSTRAINT supervisor_assignment_views_ibfk_2 FOREIGN KEY (supervisor_id) REFERENCES supervisors (supervisor_id) ON DELETE CASCADE;

ALTER TABLE supervisor_submission_views
  ADD CONSTRAINT supervisor_submission_views_ibfk_1 FOREIGN KEY (submission_id) REFERENCES task_submissions (submission_id) ON DELETE CASCADE,
  ADD CONSTRAINT supervisor_submission_views_ibfk_2 FOREIGN KEY (supervisor_id) REFERENCES supervisors (supervisor_id) ON DELETE CASCADE;

ALTER TABLE tasks
  ADD CONSTRAINT fk_tasks_assignments FOREIGN KEY (assignment_id) REFERENCES internship_assignments (assignment_id) ON UPDATE CASCADE;

ALTER TABLE task_submissions
  ADD CONSTRAINT fk_submissions_tasks FOREIGN KEY (task_id) REFERENCES tasks (task_id) ON UPDATE CASCADE;
SET FOREIGN_KEY_CHECKS=1;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
