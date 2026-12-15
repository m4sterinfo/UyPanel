ALTER TABLE `settings` ADD COLUMN IF NOT EXISTS `line_copy_template` MEDIUMTEXT NULL AFTER `message_of_day`;
