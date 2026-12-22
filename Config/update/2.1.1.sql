# The profile of a supplier of thousands of references does not fit 64 KB. Every statement can be replayed.

SET @statement := (SELECT IF(
    (SELECT `DATA_TYPE` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'csv_importer_profile' AND `COLUMN_NAME` = 'mapping') = 'text',
    'ALTER TABLE `csv_importer_profile` MODIFY `mapping` MEDIUMTEXT NOT NULL',
    'DO 0'
));
PREPARE statement FROM @statement;
EXECUTE statement;
DEALLOCATE PREPARE statement;
