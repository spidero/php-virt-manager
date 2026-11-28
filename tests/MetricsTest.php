<?php

use PHPUnit\Framework\TestCase;

final class MetricsTest extends TestCase
{
    public function testRender(): void
    {
        $text = metrics_render([
            ['pvm_up', ['conn' => 'local'], 1],
            ['pvm_up', ['conn' => 'lab "x"'], 0],
            ['pvm_domain_cpu_seconds_total', ['conn' => 'local', 'domain' => "a\\b\nc"], 12.5],
            ['pvm_jobs', ['status' => 'failed'], 0],
        ]);
        $this->assertSame(1, substr_count($text, '# TYPE pvm_up gauge'), 'HELP and TYPE once per metric');
        $this->assertStringContainsString("pvm_up{conn=\"local\"} 1\n", $text);
        $this->assertStringContainsString('pvm_up{conn="lab \\"x\\""} 0', $text);
        $this->assertStringContainsString('# TYPE pvm_domain_cpu_seconds_total counter', $text);
        $this->assertStringContainsString('domain="a\\\\b\\nc"} 12.5', $text);
        $this->assertSame('3', metrics_number(3.0));
        $this->assertSame('0.000001', metrics_number(0.000001));
        $this->assertSame('NaN', metrics_number(NAN));
    }

    public function testDomainSamples(): void
    {
        $counters = ['state' => 1, 'cpu_ns' => 2500000000, 'vcpus' => 2, 'mem_rss' => 500000, 'mem_total' => 1048576,
            'mem_avail' => 0, 'mem_usable' => 0, 'disk_rd' => 10, 'disk_wr' => 20, 'net_rx' => 30, 'net_tx' => 40];
        $samples = metrics_domain(['conn' => 'local', 'domain' => 'web'], $counters, ['prod', 'web']);
        $by = [];
        foreach ($samples as [$name, $labels, $value]) {
            $by[$name] = [$labels, $value];
        }
        $this->assertSame('prod,web', $by['pvm_domain_info'][0]['tags']);
        $this->assertSame(2.5, $by['pvm_domain_cpu_seconds_total'][1]);
        $this->assertSame(1073741824, $by['pvm_domain_memory_bytes'][1]);
        $this->assertSame(512000000, $by['pvm_domain_memory_used_bytes'][1]);
        $this->assertSame(1, $by['pvm_domain_running'][1]);
        foreach (array_keys($by) as $name) {
            $this->assertArrayHasKey($name, METRICS_HELP);
        }
        $off = metrics_domain(['conn' => 'local', 'domain' => 'web'], ['state' => 5] + $counters, []);
        $this->assertNotContains('pvm_domain_cpu_seconds_total', array_column($off, 0), 'counters only while running');
    }
}
