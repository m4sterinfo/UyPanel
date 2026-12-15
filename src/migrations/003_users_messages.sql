CREATE TABLE IF NOT EXISTS `users_messages` (
	`id` INT(11) NOT NULL AUTO_INCREMENT,
	`user_id` INT(11) NOT NULL,
	`admin_id` INT(11) DEFAULT NULL,
	`message` MEDIUMTEXT NOT NULL,
	`created_at` INT(11) NOT NULL,
	`read_at` INT(11) DEFAULT NULL,
	PRIMARY KEY (`id`),
	KEY `user_read` (`user_id`, `read_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
