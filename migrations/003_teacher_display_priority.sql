ALTER TABLE `teachers`
  ADD COLUMN `display_priority` INT NOT NULL DEFAULT 0 AFTER `academic_title`;
