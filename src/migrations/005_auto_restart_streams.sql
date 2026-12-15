ALTER TABLE `settings` ADD COLUMN IF NOT EXISTS `auto_restart_streams` INT(11) DEFAULT 1 AFTER `line_copy_template`;
ALTER TABLE `settings` ADD COLUMN IF NOT EXISTS `auto_restart_streams_hours` INT(11) DEFAULT 12 AFTER `auto_restart_streams`;
