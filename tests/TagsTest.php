<?php

use PHPUnit\Framework\TestCase;

final class TagsTest extends TestCase
{
    public function testParse(): void
    {
        $this->assertSame(['production', 'web'], tags_parse(' Web, production  web '));
        $this->assertSame(['a.b', 'team-a'], tags_parse(['team-a', 'A.B', '']));
        $this->assertSame([], tags_parse(''));
        foreach (['-x', 'with space', str_repeat('a', 33), 'zażółć', '<b>'] as $bad) {
            try {
                tags_parse([$bad]);
                $this->fail('accepted '.$bad);
            }
            catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(InvalidArgumentException::class);
        tags_parse(array_map(fn($i) => 't'.$i, range(1, TAG_MAX_PER_MACHINE + 1)));
    }

    public function testStoreCountRenameMove(): void
    {
        machine_tags_set('local', 'tag-vm1', ['web', 'prod']);
        machine_tags_set('local', 'tag-vm2', ['web']);
        machine_tags_set('local', 'tag-vm3', ['db']);
        $this->assertSame(['prod', 'web'], machine_tags('local', 'tag-vm1'));
        $by = tags_by_machine('local');
        $this->assertSame(['db' => 1, 'prod' => 1, 'web' => 2], tags_count($by, ['tag-vm1', 'tag-vm2', 'tag-vm3']));
        $this->assertSame(['web' => 1], tags_count($by, ['tag-vm2']), 'only the visible machines count');

        machine_tags_set('local', 'tag-vm1', ['web']);
        $this->assertSame(['web'], machine_tags('local', 'tag-vm1'), 'replaced');

        domain_rename_references('local', 'tag-vm1', 'tag-vm1b');
        $this->assertSame([], machine_tags('local', 'tag-vm1'));
        $this->assertSame(['web'], machine_tags('local', 'tag-vm1b'));
        domain_move_references('local', 'remote', 'tag-vm1b');
        $this->assertSame(['web'], machine_tags('remote', 'tag-vm1b'));

        machine_tags_set('local', 'tag-vm2', []);
        $this->assertSame([], machine_tags('local', 'tag-vm2'));
    }
}
