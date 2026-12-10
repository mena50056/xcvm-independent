<?php
declare(strict_types=1);

/** Actual private SQLite scheduling; no MySQL, network, worker or real source. */
require dirname(__DIR__) . '/panel/src/vendor/autoload.php';
use XcVm\Domain\External\Mirror\Store;

$directory = sys_get_temp_dir() . '/catalog-scheduler-' . bin2hex(random_bytes(8));
$checks = 0;
function schedulerCheck(bool $condition, string $message): void {
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++; echo 'PASS ' . $message . PHP_EOL;
}
function scheduledSource(Store $store, int $minutes, ?int $lastSynced, int $nextAttempt = 0, bool $enabled = true): int {
    static $sequence = 0;
    // Isolate each case without erasing any jobs or creating a second active
    // scheduler candidate. Every row belongs to this private test directory.
    $store->db->exec('UPDATE sources SET enabled=0');
    $source = $store->save(['name' => 'Scheduler fixture ' . ++$sequence, 'url' => 'https://fixture.example',
        'username' => 'FIXTURE_ONLY', 'password' => 'FIXTURE_ONLY', 'refresh_minutes' => $minutes, 'enabled' => $enabled]);
    $query = $store->db->prepare('UPDATE sources SET last_synced=?,next_attempt=? WHERE id=?');
    $query->execute([$lastSynced, $nextAttempt, $source['id']]);
    return $source['id'];
}
function finishScheduledJob(Store $store, string $id): void {
    $store->finish($store->rawJob($id), ['live' => 0, 'movie' => 0, 'series' => 0, 'episode' => 0, 'categories' => 0]);
}
try {
    $store = new Store($directory);
    $fresh=$store->save(['name'=>'Manual by default','url'=>'https://optional.example','username'=>'FIXTURE_ONLY','password'=>'FIXTURE_ONLY']);
    schedulerCheck($fresh['refresh_minutes']===0,'A new source requires an explicit opt-in for automatic synchronization');
    $inFlight=$store->queue($fresh['id'],'sync');$before=$store->source($fresh['id']);$jobs=(int)$store->db->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
    $scheduled=$store->schedule($fresh['id'],360);
    schedulerCheck($scheduled['refresh_minutes']===360&&$scheduled['job']['id']===$inFlight['id'],'Scheduling can be enabled while the original job continues');
    $paused=$store->schedule($fresh['id'],0);$after=$store->source($fresh['id']);
    schedulerCheck($paused['refresh_minutes']===0&&$after['revision']===$before['revision']&&$after['active_job']===$before['active_job']&&$after['sealed']===$before['sealed'],'Disabling future automatic runs leaves the active job, credentials and frozen revision intact');
    schedulerCheck((int)$store->db->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===$jobs,'Changing a schedule never queues a provider scan or a preview');
    foreach([-1,1,15.5,true,'15.0',null] as $invalid){try{$store->schedule($fresh['id'],$invalid);throw new RuntimeException('Invalid schedule was accepted');}catch(RuntimeException $e){schedulerCheck($e->getMessage()==='MIRROR_SOURCE_INTERVAL','Invalid schedule is rejected: '.json_encode($invalid));}}
    finishScheduledJob($store,$inFlight['id']);$saved=$store->save(['id'=>$fresh['id'],'name'=>'Manual by default','url'=>'https://optional.example']);
    schedulerCheck($saved['refresh_minutes']===0,'Editing a source without a schedule field preserves manual mode');
    $recovery=json_decode(file_get_contents($directory.'/sources.recovery.json'),true);
    schedulerCheck($recovery['sources'][0]['refresh_minutes']===0,'The recovery file preserves the administrator manual scheduling choice');
    $sourceId = scheduledSource($store, 15, null);
    $job = $store->queue($sourceId, 'sync');
    finishScheduledJob($store, $job['id']);
    unset($query, $store);
    $store = new Store($directory); // A different timer invocation, not a cached object.
    schedulerCheck($store->next() === null, 'A recently completed real job is not restarted before its fifteen-minute interval');
    schedulerCheck((int) $store->db->query('SELECT COUNT(*) FROM jobs')->fetchColumn() === $jobs+1,
        'Polling a finished source creates no duplicate automatic synchronization');

    foreach ([15, 60, 360, 1440] as $minutes) {
        $sourceId = scheduledSource($store, $minutes, time() - $minutes * 60 + 30);
        schedulerCheck($store->next() === null, 'Interval ' . $minutes . ' minutes does not queue while its numeric deadline is still in the future');
        $query = $store->db->prepare('UPDATE sources SET last_synced=? WHERE id=?');
        $query->execute([time() - $minutes * 60, $sourceId]);
        $due = $store->next();
        schedulerCheck($due !== null && (int) $due['source_id'] === $sourceId && $due['operation'] === 'sync' && $due['state'] === 'queued',
            'Interval ' . $minutes . ' minutes becomes due at the exact elapsed threshold');
        $same = $store->next();
        schedulerCheck($same !== null && $same['id'] === $due['id'], 'Repeated scheduler calls reuse the active due job for interval ' . $minutes);
        finishScheduledJob($store, $due['id']);
    }

    $sourceId = scheduledSource($store, 15, time() - 10000, time() + 60);
    schedulerCheck($store->next() === null, 'A due source respects a future retry backoff');
    $query = $store->db->prepare('UPDATE sources SET next_attempt=? WHERE id=?');
    $query->execute([time(), $sourceId]);
    $due = $store->next();
    schedulerCheck($due !== null && (int) $due['source_id'] === $sourceId, 'Retry backoff permits a due source at the exact retry threshold');
    $store->change($due['id'], ['state' => 'running']);
    schedulerCheck($store->next()['id'] === $due['id'], 'A running job is resumed rather than creating another automatic job');
    $store->change($due['id'], ['state' => 'awaiting_approval', 'phase' => 'review_categories']);
    schedulerCheck($store->next() === null, 'A category-approval hold cannot be bypassed by the automatic scheduler');
    finishScheduledJob($store, $due['id']);

    scheduledSource($store, 15, time() - 10000, 0, false);
    schedulerCheck($store->next() === null, 'A disabled source is never automatically queued');
    scheduledSource($store, 15, null);
    schedulerCheck($store->next() === null, 'A source without its first completed synchronization is not automatically started');
    $sourceId = scheduledSource($store, 0, time() - 10000);
    schedulerCheck($store->next() === null, 'An interval of zero keeps automatic synchronization disabled');
    $manual = $store->queue($sourceId, 'sync');
    schedulerCheck($manual['state'] === 'queued' && $manual['operation'] === 'sync', 'Manual synchronization remains available when automatic synchronization is disabled');
    finishScheduledJob($store, $manual['id']);

    $sourceId = scheduledSource($store, 15, time() - 10000);
    $failed = $store->queue($sourceId, 'sync');
    $store->fail($store->rawJob($failed['id']), 'MIRROR_SOURCE_UNAVAILABLE');
    schedulerCheck($store->rawJob($failed['id'])['state'] === 'failed' && $store->next() === null,
        'A real failed job installs a retry cooldown that prevents immediate automatic retries');
    $manual = $store->queue($sourceId, 'sync');
    schedulerCheck($manual['id'] !== $failed['id'] && $manual['state'] === 'queued',
        'The administrator can explicitly retry a failed synchronization during its automatic cooldown');
    finishScheduledJob($store, $manual['id']);

    $sourceId = scheduledSource($store, 15, time(), time() + 900);
    $manual = $store->queue($sourceId, 'sync');
    schedulerCheck($manual['state'] === 'queued' && (int) $manual['source_id'] === $sourceId,
        'An explicit manual synchronization is allowed before the interval and retry-backoff deadlines');
    finishScheduledJob($store, $manual['id']);
    unset($store);
    $store = new Store($directory);
    schedulerCheck($store->next() === null, 'A fresh worker still leaves the manually completed source idle until it is genuinely due');
    echo json_encode(['accepted' => true, 'sqlite_scheduler_checks' => $checks, 'production_touched' => false,
        'network_used' => false, 'mysql_used' => false]) . PHP_EOL;
} finally {
    unset($query, $store);
    if (is_dir($directory)) {
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) { if ($item->isDir()) rmdir($item->getPathname()); else unlink($item->getPathname()); }
        rmdir($directory);
    }
}
