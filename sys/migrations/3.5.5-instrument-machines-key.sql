-- A laboratory numbers its machines per instrument, so one config_machine_id
-- names a different machine in each instrument that uses it. Keyed by
-- config_machine_id alone, the dashboard kept one of them and the reference
-- sync overwrote it with the next. The key is now (instrument_id,
-- config_machine_id), as in the LIS.
--
-- config_machine_id is AUTO_INCREMENT, so it must lead an index. The first
-- statement adds that index in the same statement that drops the old key.
-- As a statement of its own, bin/migrate would skip the index, because the
-- old key already covers the column, and dropping the key would then fail.
--
-- If the index exists already, the first statement fails with 1061, which
-- bin/migrate reports as a warning, and the second changes the key alone.
-- Otherwise the second rebuilds the key the first made.
ALTER TABLE `instrument_machines` DROP PRIMARY KEY, ADD PRIMARY KEY (`instrument_id`, `config_machine_id`), ADD INDEX `idx_instrument_machines_config_machine_id` (`config_machine_id`);
ALTER TABLE `instrument_machines` DROP PRIMARY KEY, ADD PRIMARY KEY (`instrument_id`, `config_machine_id`);
