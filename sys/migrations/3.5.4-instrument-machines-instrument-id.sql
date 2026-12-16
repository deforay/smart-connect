-- Store the instrument of an instrument machine under vlsm's column name.
--
-- vlsm renamed instrument_machines.config_id to instrument_id, a text ID, and
-- sys/schema/init.sql builds the table that way. No migration renamed the
-- column on older installs, so they kept config_id, an integer that cannot be
-- empty. The metadata sync copies only the columns both sides share, so it
-- left config_id empty and every instrument machine row failed with
-- "Column 'config_id' cannot be null".
--
-- Nothing in the dashboard reads config_id. The next force sync of metadata
-- from vlsm (php bin/smart-connect/sync.php metadata --force) refills the
-- column with the real instrument IDs.
--
-- Replaying this file is safe. On an install that already has instrument_id,
-- bin/migrate turns the unknown column into a warning.

ALTER TABLE `instrument_machines` CHANGE `config_id` `instrument_id` varchar(50) NOT NULL;
