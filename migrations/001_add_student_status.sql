-- Migration: Add status column to students table
-- Adds a lifecycle status for tracking graduated/withdrawn students

ALTER TABLE `students`
  ADD COLUMN `status` enum('active','graduated','withdrawn') NOT NULL DEFAULT 'active'
  AFTER `stage`;

-- Update existing students to 'active' (they already are, but be explicit)
UPDATE `students` SET `status` = 'active' WHERE `status` IS NULL OR `status` = '';
