-- Pool Queue: Table Mode update (2026-12-23). Import ONCE in phpMyAdmin on the live database,
-- BEFORE extracting the update zip. Safe for existing data: games recorded before today keep
-- their ball-count meaning (play_mode = 'tally').
-- "Duplicate column name 'play_mode'" means it was already imported: nothing more to do.

ALTER TABLE `games`
  ADD COLUMN `play_mode` varchar(10) NOT NULL DEFAULT 'tally' AFTER `game_type`,
  ADD COLUMN `undo_stack` text NULL AFTER `notes`;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_23_000001_add_table_mode_to_games_table', COALESCE(MAX(`batch`), 0) + 1 FROM `migrations`;
