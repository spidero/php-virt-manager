<?php

// translations: English source strings are the keys, lang/<code>.php maps them
// to the target language; missing entries fall back to English

const LANGUAGES = [
    'en' => 'English',
    'de' => 'Deutsch',
    'es' => 'Español',
    'nb' => 'Norsk (bokmål)',
    'pl' => 'Polski',
    'uk' => 'Українська',
];

// browser language codes mapped to a supported language
const LANGUAGE_ALIASES = ['no' => 'nb', 'nn' => 'nb'];

function i18n_set_language($lang) {
    global $i18n_lang, $i18n_strings;
    $i18n_lang = isset(LANGUAGES[$lang]) ? $lang : 'en';
    $file = __DIR__.'/../lang/'.$i18n_lang.'.php';
    $i18n_strings = ($i18n_lang !== 'en' && is_file($file)) ? require $file : [];
}

function i18n_language() {
    global $i18n_lang;
    return $i18n_lang ?? 'en';
}

// first supported language from the Accept-Language header
function i18n_detect($header) {
    foreach (explode(',', (string)$header) as $part) {
        $code = strtolower(substr(trim(explode(';', $part)[0]), 0, 2));
        $code = LANGUAGE_ALIASES[$code] ?? $code;
        if (isset(LANGUAGES[$code])) {
            return $code;
        }
    }
    return 'en';
}

// translated text; extra arguments fill sprintf placeholders
function t($text, ...$args) {
    global $i18n_strings;
    $translated = $i18n_strings[$text] ?? $text;
    return $args ? vsprintf($translated, $args) : $translated;
}

// strings translated at runtime from variables (states, roles, messages kept in arrays)
const I18N_DYNAMIC = [
    // chart ranges (templates/node.tpl, index.tpl)
    '1 h', '6 h', '24 h', '7 days', '30 days',
    'no state', 'running', 'blocked', 'paused', 'shutting down', 'shut off', 'crashed', 'suspended', 'unknown',
    'shutdown', 'shutoff', 'pmsuspended', 'disk-snapshot',
    'inactive', 'building', 'degraded', 'inaccessible',
    'user', 'localadmin', 'viewer', 'auditor', 'operator', 'admin',
    'Starting machine, it may take some time', 'Shutting down machine, it may take some time',
    'Machine forcibly stopped', 'Machine reset', 'Machine state saved; the next start restores it',
    'Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday',
    'NAT', 'routed', 'isolated', 'virtio', 'QXL', 'VGA', 'Bochs', 'none', 'Intel HDA (ich9)', 'Intel HDA (ich6)', 'AC97', 'reset', 'power off', 'pause', 'Linux / other', 'Windows 11', 'Windows 10', 'Windows Server 2022/2025', 'Directory', 'NFS share', 'LVM volume group', 'iSCSI target', 'Whole disk (partitions)', 'ZFS pool', 'Ceph RBD', 'Volume copy', 'Volume move', 'ISO download', 'Migration',
    'Backup', 'Restore from backup', 'Import',
    // notification events (NOTIFY_EVENTS)
    'Background task failed (backup, restore, import, clone, migration...)', 'Scheduled snapshot or backup failed',
    'Machine crashed', 'Low free space in a storage pool or the backup directory', 'New release of php-virt-manager',
    // looks (UI_THEMES)
    'Classic', 'Graphite', 'Amber', 'Terminal', 'Neon',
    'Cloning', 'Image download', 'Machine from cloud image', 'Hard disk', 'CD/DVD', 'Network (PXE)', 'Rebooting machine, it may take some time', 'Suspending machine', 'Resuming machine',
];

// all strings passed to t() in PHP files and to the |t modifier in templates
function i18n_collect_strings($root) {
    $strings = I18N_DYNAMIC;
    $files = array_merge(glob($root.'/*.php') ?: [], glob($root.'/lib/*.php') ?: [], glob($root.'/templates/*.tpl') ?: []);
    foreach ($files as $file) {
        $code = (string)file_get_contents($file);
        if (str_ends_with($file, '.tpl')) {
            preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'\\|t\\b/", $code, $m);
        }
        else {
            preg_match_all("/\\bt\\('((?:[^'\\\\]|\\\\.)*)'/", $code, $m);
        }
        foreach ($m[1] as $string) {
            $strings[] = stripcslashes($string);
        }
    }
    $strings = array_values(array_unique($strings));
    sort($strings);
    return $strings;
}
