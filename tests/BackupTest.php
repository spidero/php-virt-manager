<?php

use PHPUnit\Framework\TestCase;

final class BackupTest extends TestCase
{
    private string $saved;

    protected function setUp(): void
    {
        $this->saved = $GLOBALS['backup_dir'];
        $GLOBALS['backup_dir'] = sys_get_temp_dir().'/pvm-backup-test-'.getmypid();
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($GLOBALS['backup_dir']));
        $GLOBALS['backup_dir'] = $this->saved;
    }

    private function makeBackup(string $conn, string $name, string $id, int $created, ?int $schedule = null): string
    {
        $dir = backup_machine_dir($conn, $name).'/'.$id;
        mkdir($dir, 0700, true);
        file_put_contents($dir.'/vda.qcow2', str_repeat('x', 1000));
        file_put_contents($dir.'/domain.xml', '<domain/>');
        file_put_contents($dir.'/manifest.json', json_encode(['machine' => $name, 'created_at' => $created, 'consistency' => 'shutoff',
            'schedule' => $schedule, 'disks' => [['target' => 'vda', 'file' => 'vda.qcow2', 'format' => 'qcow2', 'capacity' => 1000, 'source' => '/p/vda']]]));
        return $dir;
    }

    public function testIdsAndDirectories(): void
    {
        $now = mktime(21, 5, 12, 11, 28, 2026);
        $this->assertSame('20261128-210512', backup_new_id($now));
        $this->assertSame('auto-7-20261128-210512', backup_new_id($now, 7));
        $this->assertMatchesRegularExpression(BACKUP_ID_PATTERN, backup_new_id($now, 7));
        $this->assertStringEndsWith('/local/azure%20linux', backup_machine_dir('local', 'azure linux'));
        $this->assertStringEndsWith('/local/%2E.%2Fx', backup_machine_dir('local', '../x'));
        $this->assertStringEndsWith('/local/%2E.', backup_machine_dir('local', '..'));
        $this->assertStringEndsWith('/%2E./%2E', backup_machine_dir('..', '.'));
        $this->assertSame('vda.qcow2', backup_disk_file('vda', 'qcow2'));
        $this->assertSame('sdb.img', backup_disk_file('sd/b', 'raw'));
    }

    public function testListFindAndDelete(): void
    {
        $this->makeBackup('local', 'web 1', '20261127-020000', 100, 3);
        $this->makeBackup('local', 'web 1', '20261128-020000', 200);
        $this->makeBackup('local', 'gone', '20261128-030000', 300);
        // unfinished backups (no manifest) and foreign directories are ignored
        mkdir(backup_machine_dir('local', 'web 1').'/20261128-040000.partial');
        mkdir(backup_machine_dir('local', 'web 1').'/notes');

        $list = backup_list('local', 'web 1');
        $this->assertSame(['20261128-020000', '20261127-020000'], array_column($list, 'id'), 'newest first');
        $this->assertSame(1000, $list[0]['size']);
        $this->assertSame(['gone', 'web 1'], array_keys(backup_list_all('local')));
        $this->assertSame([], backup_list_all('other'));

        $this->assertNull(backup_find('local', 'web 1', '../gone/20261128-030000'), 'ids are validated');
        $backup = backup_find('local', 'gone', '20261128-030000');
        $this->assertSame('gone', $backup['machine']);
        $this->assertTrue(backup_delete($backup));
        $this->assertDirectoryDoesNotExist(backup_machine_dir('local', 'gone'), 'empty machine directory removed');
        $this->assertSame([], backup_list('local', 'gone'));
    }

    public function testRetentionOnlyTouchesOwnSchedule(): void
    {
        $ids = ['auto-1-20261101-020000', 'auto-1-20261103-020000', 'auto-1-20261102-020000', 'auto-2-20261101-020000', '20261101-120000'];
        $this->assertSame(['auto-1-20261101-020000'], backup_expired($ids, 1, 2));
        $this->assertSame([], backup_expired($ids, 2, 1));
        $this->assertSame([], backup_expired($ids, 9, 1));
    }

    public function testDisksOfDefinition(): void
    {
        $xml = "<domain><devices>
            <disk type='file' device='disk'><source file='/var/lib/libvirt/images/a.qcow2'/><target dev='vda'/></disk>
            <disk type='block' device='disk'><source dev='/dev/vg/b'/><target dev='vdb'/></disk>
            <disk type='file' device='cdrom'><source file='/iso/x.iso'/><target dev='sda'/></disk>
        </devices></domain>";
        $this->assertSame(['vda' => '/var/lib/libvirt/images/a.qcow2', 'vdb' => '/dev/vg/b'], backup_disks($xml));

        $network = "<domain><devices><disk type='network' device='disk'><source protocol='rbd' name='pool/img'/><target dev='vda'/></disk></devices></domain>";
        $this->expectException(RuntimeException::class);
        backup_disks($network);
    }

    public function testSnapshotArguments(): void
    {
        $args = backup_snapshot_args('web', 'pvm-backup-5', ['vda' => '/img/a,b.qcow2.pvm-backup-5'], ['vda', 'sda'], true);
        $this->assertSame(['snapshot-create-as', 'web', '--name', 'pvm-backup-5', '--disk-only', '--atomic', '--no-metadata', '--quiesce',
            '--diskspec', 'vda,snapshot=external,file=/img/a,,b.qcow2.pvm-backup-5', '--diskspec', 'sda,snapshot=no'], $args);
        $this->assertNotContains('--quiesce', backup_snapshot_args('web', 's', [], ['vda'], false));
    }

    public function testBackupScheduleKind(): void
    {
        $id = schedule_create('local', 'web', 'daily', 2, 0, 3, 'admin', 'backup');
        $this->assertSame('backup', schedule_find($id)['kind']);
        $this->assertSame('snapshot', schedule_find(schedule_create('local', 'web', 'daily', 2, 0, 3, 'admin'))['kind']);
        $this->expectException(PDOException::class);
        schedule_create('local', 'web', 'daily', 2, 0, 3, 'admin', 'archive');
    }

    public function testRestoreEjectsMissingMedia(): void
    {
        $xml = "<domain><name>a</name><devices>
            <disk type='file' device='disk'><source file='/img/a.qcow2'/><target dev='vda'/></disk>
            <disk type='file' device='cdrom'><source file='/img/gone-seed.iso'/><target dev='sda'/></disk>
            <disk type='file' device='cdrom'><source file='/img/kept.iso'/><target dev='sdb'/></disk>
        </devices></domain>";
        $out = backup_eject_missing($xml, fn($path) => $path !== '/img/gone-seed.iso');
        $this->assertStringNotContainsString('gone-seed.iso', $out);
        $this->assertStringContainsString("/img/kept.iso", $out);
        $this->assertStringContainsString("/img/a.qcow2", $out, 'disks are untouched');
        $this->assertStringContainsString("dev=\"sda\"", $out, 'the drive stays, empty');
    }
}
