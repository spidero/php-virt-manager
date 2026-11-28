<?php

use PHPUnit\Framework\TestCase;

final class HistoryTest extends TestCase
{
    protected function setUp(): void
    {
        foreach (['stats_last', 'stats_minute', 'stats_hour'] as $table) {
            db_query('DELETE FROM '.$table);
        }
    }

    private function counters(int $cpu_s, int $rd_mb, int $state = 1): array
    {
        return stats_counters([
            'state.state' => $state, 'cpu.time' => $cpu_s * 1000000000, 'vcpu.current' => 2,
            'balloon.rss' => 512 * 1024, 'balloon.current' => 1048576,
            'block.count' => 1, 'block.0.rd.bytes' => $rd_mb * 1048576, 'block.0.wr.bytes' => 0,
            'net.count' => 0,
        ]);
    }

    public function testFirstSampleIsOnlyTheBase(): void
    {
        $t = 1800000000;
        $this->assertFalse(history_record('local', 'vm1', $this->counters(0, 0), $t));
        // 60 s later: 30 s of CPU on 2 vCPUs = 25 %, 60 MB read = 1 MB/s
        $this->assertTrue(history_record('local', 'vm1', $this->counters(30, 60), $t + 60));
        $series = history_series('local', 'vm1', '1h', $t + 61);
        $this->assertSame(60, $series['step']);
        $this->assertCount(1, $series['points']);
        $point = $series['points'][0];
        $this->assertSame($t + 60, $point['t']);
        $this->assertSame(25.0, $point['cpu']);
        $this->assertSame(1.0, $point['disk_rd']);
        $this->assertSame(512.0, $point['mem_mb']);
    }

    public function testRestartAndGapsStartAgain(): void
    {
        $t = 1800000000;
        history_record('local', 'vm1', $this->counters(100, 0), $t);
        $this->assertFalse(history_record('local', 'vm1', $this->counters(1, 0), $t + 60), 'counters reset by a restart');
        $this->assertFalse(history_record('local', 'vm1', $this->counters(2, 0), $t + 60 + HISTORY_MAX_GAP + 1), 'cron did not run');
        $this->assertTrue(history_record('local', 'vm1', $this->counters(3, 0), $t + 120 + HISTORY_MAX_GAP + 1));
    }

    public function testForgetStoppedMachines(): void
    {
        history_record('local', 'vm1', $this->counters(0, 0), 1800000000);
        history_record('local', 'vm2', $this->counters(0, 0), 1800000000);
        history_forget('local', ['vm2']);
        $this->assertSame(['vm2'], db_query('SELECT domain FROM stats_last')->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testHourlyAggregationAndRetention(): void
    {
        $hour = 1800000000 - 1800000000 % 3600;
        foreach ([10, 30, 20] as $i => $cpu) {
            history_insert('local', 'vm1', $hour + $i * 60, ['cpu' => $cpu, 'mem_mb' => 100]);
        }
        history_record_host('local', 50.0, 2 * 1073741824, $hour);
        history_aggregate($hour + 600);
        $row = db_query("SELECT * FROM stats_hour WHERE domain = 'vm1'")->fetch();
        $this->assertSame($hour, (int)$row['ts']);
        $this->assertEqualsWithDelta(20.0, (float)$row['cpu'], 0.001);
        $this->assertSame(30.0, (float)$row['cpu_max']);
        $this->assertNull($row['disk_rd']);
        $host = history_series('local', '', '7d', $hour + 600);
        $this->assertSame(3600, $host['step'], 'ranges beyond the minute data use hours');
        $this->assertSame(2048.0, $host['points'][0]['mem_mb']);
        $this->assertSame(50.0, $host['points'][0]['cpu_max']);

        // minute rows older than $stats_history_minute_hours, hour rows older than $stats_history_days
        $later = $hour + $GLOBALS['stats_history_minute_hours'] * 3600 + 7200;
        history_aggregate($later);
        $this->assertSame(0, (int)db_query('SELECT COUNT(*) FROM stats_minute')->fetchColumn());
        $this->assertSame(2, (int)db_query('SELECT COUNT(*) FROM stats_hour')->fetchColumn());
        history_aggregate($hour + $GLOBALS['stats_history_days'] * 86400 + 7200);
        $this->assertSame(0, (int)db_query('SELECT COUNT(*) FROM stats_hour')->fetchColumn());
    }

    public function testUnknownRange(): void
    {
        $this->assertNull(history_series('local', 'vm1', '2y', time()));
    }
}
