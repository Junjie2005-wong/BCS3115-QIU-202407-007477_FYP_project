CREATE DATABASE IF NOT EXISTS taekwondo_management
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE taekwondo_management;

CREATE TABLE IF NOT EXISTS students (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  full_name VARCHAR(150) NOT NULL,
  student_code VARCHAR(50) NOT NULL UNIQUE,
  email VARCHAR(150) NULL,
  phone VARCHAR(40) NULL,
  emergency_contact VARCHAR(80) NULL,
  account_status ENUM('pending', 'active', 'inactive') NOT NULL DEFAULT 'active',
  belt_level VARCHAR(50) NULL,
  date_of_birth DATE NULL,
  qr_token VARCHAR(64) NOT NULL UNIQUE,
  id_photo_path VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS app_users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(150) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('admin', 'coach', 'student') NOT NULL DEFAULT 'student',
  student_id INT UNSIGNED NULL UNIQUE,
  status ENUM('pending', 'active', 'inactive') NOT NULL DEFAULT 'active',
  id_photo_path VARCHAR(255) NULL,
  failed_login_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  locked_at DATETIME NULL,
  last_failed_login_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_app_users_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS password_reset_otps (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  email VARCHAR(150) NOT NULL,
  otp_hash VARCHAR(255) NOT NULL,
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_password_reset_user_expires (user_id, expires_at),
  CONSTRAINT fk_password_reset_user FOREIGN KEY (user_id) REFERENCES app_users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS app_secrets (
  secret_name VARCHAR(80) PRIMARY KEY,
  secret_value CHAR(64) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS app_settings (
  setting_key VARCHAR(80) PRIMARY KEY,
  setting_value TEXT NOT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS attendance (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  student_id INT UNSIGNED NOT NULL,
  activity VARCHAR(80) NOT NULL,
  attended_on DATE NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_attendance_student_activity_date (student_id, activity, attended_on),
  CONSTRAINT fk_attendance_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS training_sessions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  session_date DATE NOT NULL UNIQUE,
  training_type ENUM('Regular', 'Online', 'Special') NOT NULL DEFAULT 'Regular',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS class_qr_sessions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  session_token CHAR(32) NOT NULL UNIQUE,
  activity VARCHAR(80) NOT NULL DEFAULT 'Training',
  session_date DATE NOT NULL,
  training_type ENUM('Regular', 'Online', 'Special') NOT NULL DEFAULT 'Regular',
  created_by INT UNSIGNED NULL,
  expires_at DATETIME NOT NULL,
  revoked_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_class_qr_active (session_date, revoked_at, expires_at)
);

CREATE TABLE IF NOT EXISTS competitions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(150) NOT NULL,
  event_date DATE NULL,
  end_date DATE NULL,
  location VARCHAR(150) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS competition_records (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  student_id INT UNSIGNED NOT NULL,
  competition_id INT UNSIGNED NULL,
  source_key VARCHAR(120) NOT NULL UNIQUE,
  competition_name VARCHAR(150) NOT NULL,
  competition_day ENUM('Friday', 'Saturday', 'Sunday') NOT NULL,
  event_date DATE NOT NULL,
  age_group VARCHAR(40) NOT NULL,
  belt_grade VARCHAR(50) NOT NULL,
  event_format ENUM('IND', 'Team') NOT NULL,
  discipline VARCHAR(40) NOT NULL,
  medal ENUM('Gold', 'Silver', 'Bronze', 'None') NOT NULL DEFAULT 'None',
  outcome ENUM('Win', 'Lose') NOT NULL DEFAULT 'Lose',
  result_score TINYINT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_competition_records_student_date (student_id, event_date),
  KEY idx_competition_records_format_outcome (event_format, outcome),
  CONSTRAINT fk_competition_records_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
  CONSTRAINT fk_competition_records_competition FOREIGN KEY (competition_id) REFERENCES competitions(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS achievements (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  student_id INT UNSIGNED NOT NULL,
  title VARCHAR(150) NOT NULL,
  achievement_type VARCHAR(50) NOT NULL DEFAULT 'General',
  achieved_on DATE NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_achievement_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS belt_gradings (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  student_id INT UNSIGNED NOT NULL,
  previous_belt VARCHAR(50) NULL,
  belt_level VARCHAR(50) NOT NULL,
  grading_date DATE NULL,
  result VARCHAR(50) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_grading_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS performance_assessments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  student_id INT UNSIGNED NOT NULL,
  assessed_on DATE NOT NULL,
  period_length INT UNSIGNED NULL,
  training_type VARCHAR(20) NULL,
  attended_sessions INT UNSIGNED NOT NULL DEFAULT 0,
  eligible_sessions INT UNSIGNED NOT NULL DEFAULT 0,
  attendance_rate DECIMAL(5,2) NOT NULL,
  recent_30d_attendance_rate DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  max_consecutive_absences INT UNSIGNED NOT NULL DEFAULT 0,
  competition_count INT UNSIGNED NOT NULL,
  competition_wins INT UNSIGNED NOT NULL DEFAULT 0,
  competition_losses INT UNSIGNED NOT NULL DEFAULT 0,
  competition_win_rate DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  competition_outcome TINYINT UNSIGNED NOT NULL DEFAULT 0,
  competition_result_score INT UNSIGNED NOT NULL DEFAULT 0,
  achievement_count INT UNSIGNED NOT NULL,
  achievement_type_code TINYINT UNSIGNED NOT NULL DEFAULT 0,
  gold_count INT UNSIGNED NOT NULL DEFAULT 0,
  silver_count INT UNSIGNED NOT NULL DEFAULT 0,
  bronze_count INT UNSIGNED NOT NULL DEFAULT 0,
  general_achievement_count INT UNSIGNED NOT NULL DEFAULT 0,
  current_belt VARCHAR(50) NULL,
  previous_belt VARCHAR(50) NULL,
  current_belt_rank TINYINT UNSIGNED NOT NULL DEFAULT 0,
  previous_belt_rank TINYINT UNSIGNED NOT NULL DEFAULT 0,
  belt_change TINYINT UNSIGNED NOT NULL DEFAULT 0,
  belt_progression INT UNSIGNED NOT NULL,
  grading_attempts INT UNSIGNED NOT NULL DEFAULT 0,
  grading_pass_rate DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  actual_level ENUM('Low', 'Medium', 'High') NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_assessment_student_date (student_id, assessed_on),
  CONSTRAINT fk_assessment_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS student_dataset_features (
  student_id INT UNSIGNED PRIMARY KEY,
  age TINYINT UNSIGNED NULL,
  gender VARCHAR(20) NULL,
  training_duration_months DECIMAL(7,2) NOT NULL,
  total_sessions_scheduled INT UNSIGNED NOT NULL,
  total_sessions_attended INT UNSIGNED NOT NULL,
  attendance_rate DECIMAL(6,4) NOT NULL,
  recent_30d_attendance_rate DECIMAL(6,4) NOT NULL,
  late_count INT UNSIGNED NOT NULL,
  unexcused_absence_count INT UNSIGNED NOT NULL,
  consecutive_absence_max INT UNSIGNED NOT NULL,
  first_observed_session_date DATE NULL,
  last_observed_session_date DATE NULL,
  observed_session_mark_count INT UNSIGNED NOT NULL,
  observed_unique_session_dates INT UNSIGNED NOT NULL,
  CONSTRAINT fk_dataset_features_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS attendance_history (
  student_id INT UNSIGNED NOT NULL,
  session_date DATE NOT NULL,
  status ENUM('Present', 'Absent', 'Holiday') NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (student_id, session_date),
  KEY idx_attendance_history_date_status (session_date, status),
  CONSTRAINT fk_attendance_history_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS attendance_predictions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  student_id INT UNSIGNED NOT NULL,
  forecast_date DATE NOT NULL,
  predicted_status ENUM('Present', 'Absent') NOT NULL,
  vote_share DECIMAL(5,2) NOT NULL,
  training_sample_count INT UNSIGNED NOT NULL,
  validation_sample_count INT UNSIGNED NOT NULL,
  validation_accuracy DECIMAL(5,2) NOT NULL,
  baseline_accuracy DECIMAL(5,2) NOT NULL,
  generated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_attendance_prediction_student_date (student_id, forecast_date),
  CONSTRAINT fk_attendance_prediction_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS model_predictions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  student_id INT UNSIGNED NOT NULL,
  period_length INT UNSIGNED NULL,
  training_type VARCHAR(20) NULL,
  attended_sessions INT UNSIGNED NOT NULL DEFAULT 0,
  eligible_sessions INT UNSIGNED NOT NULL DEFAULT 0,
  attendance_rate DECIMAL(5,2) NOT NULL,
  recent_30d_attendance_rate DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  max_consecutive_absences INT UNSIGNED NOT NULL DEFAULT 0,
  competition_count INT UNSIGNED NOT NULL,
  competition_wins INT UNSIGNED NOT NULL DEFAULT 0,
  competition_losses INT UNSIGNED NOT NULL DEFAULT 0,
  competition_win_rate DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  competition_outcome TINYINT UNSIGNED NOT NULL DEFAULT 0,
  competition_result_score INT UNSIGNED NOT NULL DEFAULT 0,
  achievement_count INT UNSIGNED NOT NULL,
  achievement_type_code TINYINT UNSIGNED NOT NULL DEFAULT 0,
  gold_count INT UNSIGNED NOT NULL DEFAULT 0,
  silver_count INT UNSIGNED NOT NULL DEFAULT 0,
  bronze_count INT UNSIGNED NOT NULL DEFAULT 0,
  general_achievement_count INT UNSIGNED NOT NULL DEFAULT 0,
  current_belt VARCHAR(50) NULL,
  previous_belt VARCHAR(50) NULL,
  current_belt_rank TINYINT UNSIGNED NOT NULL DEFAULT 0,
  previous_belt_rank TINYINT UNSIGNED NOT NULL DEFAULT 0,
  belt_change TINYINT UNSIGNED NOT NULL DEFAULT 0,
  belt_progression INT UNSIGNED NOT NULL,
  grading_attempts INT UNSIGNED NOT NULL DEFAULT 0,
  grading_pass_rate DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  attendance_dt_level ENUM('Low', 'Medium', 'High') NULL,
  competition_dt_level ENUM('Low', 'Medium', 'High') NULL,
  achievement_dt_level ENUM('Low', 'Medium', 'High') NULL,
  belt_dt_level ENUM('Low', 'Medium', 'High') NULL,
  predicted_level ENUM('Low', 'Medium', 'High') NOT NULL,
  vote_share DECIMAL(5,2) NOT NULL,
  vote_high_pct DECIMAL(5,2) NULL,
  vote_medium_pct DECIMAL(5,2) NULL,
  vote_low_pct DECIMAL(5,2) NULL,
  performance_score DECIMAL(5,2) NULL,
  attendance_score DECIMAL(5,2) NULL,
  competition_score DECIMAL(5,2) NULL,
  achievement_score DECIMAL(5,2) NULL,
  belt_score DECIMAL(5,2) NULL,
  risk_level VARCHAR(30) NULL,
  grading_readiness VARCHAR(40) NULL,
  competition_readiness VARCHAR(40) NULL,
  analysis_summary TEXT NULL,
  training_sample_count INT UNSIGNED NOT NULL,
  generated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_model_prediction_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS reports (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(150) NOT NULL,
  report_date DATE NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);
