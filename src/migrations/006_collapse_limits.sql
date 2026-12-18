ALTER TABLE `settings` ADD COLUMN IF NOT EXISTS `overload_protection` INT(11) DEFAULT 1 AFTER `mysql_sleep_kill`;
ALTER TABLE `settings` ADD COLUMN IF NOT EXISTS `overload_load_threshold` INT(11) DEFAULT 24 AFTER `overload_protection`;
ALTER TABLE `settings` ADD COLUMN IF NOT EXISTS `overload_mem_threshold` INT(11) DEFAULT 2048 AFTER `overload_load_threshold`;
ALTER TABLE `settings` ADD COLUMN IF NOT EXISTS `mysql_query_kill` INT(11) DEFAULT 120 AFTER `overload_mem_threshold`;
UPDATE `settings` SET `mysql_sleep_kill` = 3600 WHERE `mysql_sleep_kill` = 21600
