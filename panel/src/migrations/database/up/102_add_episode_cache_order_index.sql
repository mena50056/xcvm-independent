-- Cover the episode-cache worker's existing display order. This nonunique
-- secondary index changes no episode, stream, membership or customer row.
-- MariaDB's online operation refuses a table-copy or write-lock fallback.
-- The install schema also includes it, so the migration is idempotent there.
ALTER TABLE `streams_episodes`
  ADD INDEX IF NOT EXISTS `idx_episode_cache_order` (`series_id`,`season_num`,`episode_num`,`stream_id`),
  ALGORITHM=INPLACE, LOCK=NONE;
