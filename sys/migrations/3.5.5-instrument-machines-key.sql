-- A laboratory numbers its machines per instrument, so one config_machine_id
-- names a different machine in each instrument that uses it. Keyed by
-- config_machine_id alone, the dashboard kept one of them and the reference
-- sync overwrote it with the next. The key is now (instrument_id,
-- config_machine_id), as in the LIS. config_machine_id keeps its own index,
-- which its AUTO_INCREMENT needs once it is no longer the first key column.
ALTER TABLE `instrument_machines` ADD INDEX `idx_instrument_machines_config_machine_id` (`config_machine_id`);
ALTER TABLE `instrument_machines` DROP PRIMARY KEY, ADD PRIMARY KEY (`instrument_id`, `config_machine_id`);
