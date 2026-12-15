ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `block_message` TEXT NULL AFTER `status`;
