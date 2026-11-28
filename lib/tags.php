<?php

// tags (labels) of machines, per connection: filter on the hypervisor page,
// shown in the machine table and in the API

const TAG_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,31}$/';
const TAG_MAX_PER_MACHINE = 20;

// tags from user input (list or text separated by commas/spaces): lowercase,
// unique, sorted; throws InvalidArgumentException naming an invalid tag
function tags_parse($input) {
    $items = is_array($input) ? $input : preg_split('/[\s,]+/', (string)$input);
    $tags = [];
    foreach ($items as $item) {
        $tag = mb_strtolower(trim((string)$item));
        if ($tag === '') {
            continue;
        }
        if (!preg_match(TAG_PATTERN, $tag)) {
            throw new InvalidArgumentException(t('Invalid tag "%s": up to 32 letters, digits, . _ - (starting with a letter or digit).', $tag));
        }
        $tags[$tag] = true;
    }
    if (count($tags) > TAG_MAX_PER_MACHINE) {
        throw new InvalidArgumentException(t('At most %d tags per machine.', TAG_MAX_PER_MACHINE));
    }
    $tags = array_keys($tags);
    sort($tags);
    return $tags;
}

function machine_tags($conn, $name) {
    return db_query('SELECT tag FROM machine_tags WHERE conn = ? AND name = ? ORDER BY tag', [$conn, $name])->fetchAll(PDO::FETCH_COLUMN);
}

function machine_tags_set($conn, $name, array $tags) {
    db()->beginTransaction();
    db_query('DELETE FROM machine_tags WHERE conn = ? AND name = ?', [$conn, $name]);
    foreach ($tags as $tag) {
        db_query('INSERT INTO machine_tags (conn, name, tag) VALUES (?, ?, ?)', [$conn, $name, $tag]);
    }
    db()->commit();
}

// [machine name => [tags]] of the connection
function tags_by_machine($conn) {
    $map = [];
    foreach (db_query('SELECT name, tag FROM machine_tags WHERE conn = ? ORDER BY tag', [$conn])->fetchAll() as $row) {
        $map[$row['name']][] = $row['tag'];
    }
    return $map;
}

// [tag => number of machines] among the given machine names (the visible ones)
function tags_count(array $by_machine, array $names) {
    $counts = [];
    foreach ($names as $name) {
        foreach ($by_machine[$name] ?? [] as $tag) {
            $counts[$tag] = ($counts[$tag] ?? 0) + 1;
        }
    }
    ksort($counts);
    return $counts;
}

function machine_tags_rename($conn, $old, $new) {
    db_query('UPDATE OR IGNORE machine_tags SET name = ? WHERE conn = ? AND name = ?', [$new, $conn, $old]);
}

function machine_tags_move($from_conn, $to_conn, $name) {
    db_query('UPDATE OR IGNORE machine_tags SET conn = ? WHERE conn = ? AND name = ?', [$to_conn, $from_conn, $name]);
}
