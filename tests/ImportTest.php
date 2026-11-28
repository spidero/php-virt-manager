<?php

use PHPUnit\Framework\TestCase;

final class ImportTest extends TestCase
{
    public function testOvfFromVmware(): void
    {
        $ovf = import_ovf_parse(file_get_contents(__DIR__.'/fixtures/vmware.ovf'));
        $this->assertSame(8192, $ovf['memory_mb']);
        $this->assertSame(4, $ovf['vcpus']);
        $this->assertSame(['win-disk1.vmdk', 'win-disk2.vmdk'], $ovf['disks'], 'order of the hardware items, not of the disk section');
        $this->assertTrue($ovf['windows']);
        $this->assertSame('efi', $ovf['firmware']);
        $this->assertSame('win-server', $ovf['name']);
    }

    public function testOvfFromVirtualBox(): void
    {
        $ovf = import_ovf_parse(file_get_contents(__DIR__.'/fixtures/virtualbox.ovf'));
        $this->assertSame(2048, $ovf['memory_mb']);
        $this->assertSame(2, $ovf['vcpus']);
        $this->assertSame(['ubuntu-disk001.vmdk'], $ovf['disks']);
        $this->assertFalse($ovf['windows']);
        $this->assertSame('bios', $ovf['firmware']);
    }

    public function testInvalidOvf(): void
    {
        $this->expectException(RuntimeException::class);
        import_ovf_parse('<Envelope><unclosed></Envelope>');
    }

    public function testFileTypeByContent(): void
    {
        $dir = sys_get_temp_dir().'/pvm-import-test-'.getmypid();
        @mkdir($dir);
        file_put_contents($dir.'/a.txt', 'x');
        exec('tar -cf '.escapeshellarg($dir.'/x.vmdk').' -C '.escapeshellarg($dir).' a.txt');
        $this->assertSame('ova', import_file_type($dir.'/x.vmdk'), 'by content, not the name');
        file_put_contents($dir.'/d.vhdx', 'vhdxfile'.str_repeat("\0", 600));
        $this->assertSame('vhdx', import_file_type($dir.'/d.vhdx'));
        file_put_contents($dir.'/i.img', str_repeat("\0", 32769).'CD001'.str_repeat("\0", 100));
        $this->assertSame('iso', import_file_type($dir.'/i.img'));
        file_put_contents($dir.'/q.qcow2', "QFI\xfb".str_repeat("\0", 600));
        $this->assertSame('disk', import_file_type($dir.'/q.qcow2'));
        exec('rm -rf '.escapeshellarg($dir));
    }

    public function testOvaExtractRejectsUnsafeNames(): void
    {
        $this->assertTrue(import_safe_member('disk1.vmdk'));
        $this->assertTrue(import_safe_member('dir/disk1.vmdk'));
        $this->assertFalse(import_safe_member('../etc/passwd'));
        $this->assertFalse(import_safe_member('a/../../x'));
        $this->assertFalse(import_safe_member('/etc/passwd'));
        $this->assertFalse(import_safe_member(''));
    }

    public function testOvaExtract(): void
    {
        $dir = sys_get_temp_dir().'/pvm-ova-test-'.getmypid();
        @mkdir($dir.'/src', 0777, true);
        copy(__DIR__.'/fixtures/virtualbox.ovf', $dir.'/src/ubuntu.ovf');
        file_put_contents($dir.'/src/ubuntu-disk001.vmdk', 'disk');
        file_put_contents($dir.'/src/extra.txt', 'not extracted');
        exec('tar -cf '.escapeshellarg($dir.'/a.ova').' -C '.escapeshellarg($dir.'/src').' ubuntu.ovf ubuntu-disk001.vmdk extra.txt');
        [$info, $paths] = import_ova_extract($dir.'/a.ova', $dir.'/out');
        $this->assertSame(2048, $info['memory_mb']);
        $this->assertSame([$dir.'/out/ubuntu-disk001.vmdk'], $paths);
        $this->assertSame('disk', file_get_contents($paths[0]));
        $this->assertFileDoesNotExist($dir.'/out/extra.txt', 'only the files of the OVF');
        exec('rm -rf '.escapeshellarg($dir));
    }
}
