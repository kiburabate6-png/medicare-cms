USE `CMS_db`;

SET @column_exists = (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'users'
    AND COLUMN_NAME = 'emergency_priority'
);

SET @migration = IF(
  @column_exists = 0,
  'ALTER TABLE `users` ADD COLUMN `emergency_priority` TINYINT(1) NOT NULL DEFAULT 0 AFTER `emergency_contact`',
  'SELECT ''emergency_priority already exists'''
);

PREPARE migration_statement FROM @migration;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;
