<?php

use PHPUnit\Framework\TestCase;

final class ClusterTest extends TestCase
{
    private const INTEL = ['vendor' => 'Intel', 'model' => 'Skylake-Client-IBRS'];
    private const AMD = ['vendor' => 'AMD', 'model' => 'EPYC-IBPB'];

    protected function setUp(): void
    {
        i18n_set_language('en');
    }

    private static function domain(string $name = 'web1', string $memory = '2097152', string $extra = ''): string
    {
        return "<domain type='kvm'><name>$name</name><memory unit='KiB'>$memory</memory><currentMemory unit='KiB'>$memory</currentMemory>"
            ."<devices>"
            ."<disk type='file' device='disk'><source file='/var/lib/libvirt/images/$name.qcow2'/><target dev='vda'/></disk>"
            ."<interface type='network'><source network='default'/></interface>"
            ."</devices>$extra</domain>";
    }

    private static function dest(array $override = []): array
    {
        return $override + [
            'up'               => true,
            'domains'          => [],
            'networks'         => ['default'],
            'bridges'          => null,
            'pool_paths'       => ['/var/lib/libvirt/images'],
            'memory_available' => 8 * 1024 ** 3,
            'cpu'              => self::INTEL,
        ];
    }

    private static function levels(array $problems): array
    {
        return array_column($problems, 'level');
    }

    public function testMatchingDestinationHasNoProblems(): void
    {
        $this->assertSame([], cluster_migration_problems(self::domain(), true, false, self::dest(), self::INTEL));
    }

    public function testDestinationDown(): void
    {
        $problems = cluster_migration_problems(self::domain(), true, false, ['up' => false], self::INTEL);
        $this->assertSame(['error'], self::levels($problems));
    }

    public function testNameTakenOnDestination(): void
    {
        $problems = cluster_migration_problems(self::domain(), false, false, self::dest(['domains' => ['web1']]), self::INTEL);
        $this->assertSame(['error'], self::levels($problems));
        $this->assertStringContainsString('web1', $problems[0]['text']);
    }

    public function testNotEnoughMemoryOnlyForRunningMachine(): void
    {
        $dest = self::dest(['memory_available' => 1024 ** 3]);
        $this->assertSame(['error'], self::levels(cluster_migration_problems(self::domain(), true, false, $dest, self::INTEL)));
        $this->assertSame([], cluster_migration_problems(self::domain(), false, false, $dest, self::INTEL));
    }

    public function testMemoryUnits(): void
    {
        $xml = simplexml_load_string("<domain><memory unit='GiB'>4</memory><currentMemory unit='MiB'>2048</currentMemory></domain>");
        $this->assertSame(2 * 1024 ** 3, cluster_domain_memory($xml));
        $xml = simplexml_load_string('<domain><memory>1024</memory></domain>');
        $this->assertSame(1024 * 1024, cluster_domain_memory($xml));
    }

    public function testMissingNetwork(): void
    {
        $problems = cluster_migration_problems(self::domain(), true, false, self::dest(['networks' => ['lan']]), self::INTEL);
        $this->assertSame(['error'], self::levels($problems));
        $this->assertStringContainsString('default', $problems[0]['text']);
    }

    public function testBridgeCheckedOnlyWhenKnown(): void
    {
        $xml = str_replace("<interface type='network'><source network='default'/></interface>",
            "<interface type='bridge'><source bridge='br0'/></interface>", self::domain());
        $this->assertSame([], cluster_migration_problems($xml, true, false, self::dest(), self::INTEL));
        $this->assertSame([], cluster_migration_problems($xml, true, false, self::dest(['bridges' => ['br0']]), self::INTEL));
        $this->assertSame(['error'], self::levels(cluster_migration_problems($xml, true, false, self::dest(['bridges' => ['virbr0']]), self::INTEL)));
    }

    public function testDiskOutsideDestinationPools(): void
    {
        $dest = self::dest(['pool_paths' => ['/srv/vm']]);
        // copied disks need a pool at the same path
        $this->assertSame(['error'], self::levels(cluster_migration_problems(self::domain(), true, true, $dest, self::INTEL)));
        // without copying they may be on shared storage mounted outside libvirt
        $this->assertSame(['warning'], self::levels(cluster_migration_problems(self::domain(), true, false, $dest, self::INTEL)));
    }

    public function testShutOffMachineWithCopyWarns(): void
    {
        $this->assertSame(['warning'], self::levels(cluster_migration_problems(self::domain(), false, true, self::dest(), self::INTEL)));
    }

    public function testHostPassthroughBetweenVendors(): void
    {
        $xml = self::domain('web1', '2097152', "<cpu mode='host-passthrough'/>");
        $dest = self::dest(['cpu' => self::AMD]);
        $this->assertSame(['error'], self::levels(cluster_migration_problems($xml, true, false, $dest, self::INTEL)));
        // a shut off machine only moves its definition
        $this->assertSame(['warning'], self::levels(cluster_migration_problems($xml, false, false, $dest, self::INTEL)));
        // same vendor, other model: a warning
        $dest = self::dest(['cpu' => ['vendor' => 'Intel', 'model' => 'Broadwell']]);
        $this->assertSame(['warning'], self::levels(cluster_migration_problems($xml, true, false, $dest, self::INTEL)));
    }

    public function testHostCpuFromCapabilities(): void
    {
        $caps = '<capabilities><host><cpu><arch>x86_64</arch><model>EPYC-IBPB</model><vendor>AMD</vendor></cpu></host></capabilities>';
        $this->assertSame(self::AMD, cluster_host_cpu($caps));
        $this->assertSame(['vendor' => '', 'model' => ''], cluster_host_cpu(''));
    }

    public function testEvacuationPicksHostWithMostMemoryAndCountsEarlierPicks(): void
    {
        $machines = [
            'a' => [self::domain('a', (string)(3 * 1024 ** 2)), true],
            'b' => [self::domain('b', (string)(3 * 1024 ** 2)), true],
            'c' => [self::domain('c', (string)(3 * 1024 ** 2)), false],
        ];
        $targets = [
            'kvm2' => self::dest(['memory_available' => 5 * 1024 ** 3]),
            'kvm3' => self::dest(['memory_available' => 4 * 1024 ** 3]),
        ];
        $plan = cluster_evacuation_plan($machines, $targets, false, self::INTEL);
        $this->assertSame('kvm2', $plan['a']['dest']);
        // kvm2 has 2 GiB left after "a", kvm3 still 4 GiB
        $this->assertSame('kvm3', $plan['b']['dest']);
        // a shut off machine needs no memory: kvm3 is down to 1 GiB, kvm2 has 2 GiB
        $this->assertSame('kvm2', $plan['c']['dest']);
    }

    public function testEvacuationLeavesMachineWithoutSuitableHost(): void
    {
        $machines = ['a' => [self::domain('a'), true]];
        $plan = cluster_evacuation_plan($machines, ['kvm2' => self::dest(['networks' => []])], false, self::INTEL);
        $this->assertNull($plan['a']['dest']);
        $this->assertSame(['error'], self::levels($plan['a']['problems']));
        $this->assertNull(cluster_evacuation_plan($machines, [], false, self::INTEL)['a']['dest']);
    }
}
