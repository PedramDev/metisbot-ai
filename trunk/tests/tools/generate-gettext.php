<?php
/**
 * Regenerates the gettext files in languages/ from the admin string tables (MetisBot_AI_Admin_Localization::catalog()),
 * so the .pot/.po/.mo files and the $this->t() tables never drift apart.
 *
 *   php tests/tools/generate-gettext.php           # write languages/metisbot-ai.pot, -fa_IR.po/.mo, -fr_FR.po/.mo
 *   php tests/tools/generate-gettext.php --check   # exit 1 when a committed file differs from the generated one
 *
 * msgid = the English text of a key, msgstr = the same key in fa / fr. When two keys share one English text, the first
 * key's translation wins (gettext keeps one translation per msgid). Entries are sorted by msgid (byte order).
 */
if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/');
}
$root = dirname(__DIR__, 2);
require_once $root . '/includes/class-metisbot-ai-admin-localization.php';

$main = (string) file_get_contents($root . '/metisbot-ai.php');
if (!preg_match('/^[ \t\/*#@]*Version:\s*([^\r\n]+)/mi', $main, $m)) {
    fwrite(STDERR, "Cannot determine plugin version.\n");
    exit(2);
}
$version = trim($m[1]);
$catalog = MetisBot_AI_Admin_Localization::catalog();

function metisbot_gettext_entries(array $catalog, $language)
{
    $entries = array();
    foreach ($catalog['en'] as $key => $english) {
        if (!is_string($english) || $english === '' || isset($entries[$english])) {
            continue;
        }
        $translation = '';
        if ($language !== '' && isset($catalog[$language][$key]) && is_string($catalog[$language][$key])) {
            $translation = $catalog[$language][$key];
        }
        $entries[$english] = $translation;
    }
    uksort($entries, 'strcmp');
    return $entries;
}

function metisbot_po_escape($text)
{
    return strtr($text, array('\\' => '\\\\', '"' => '\\"', "\n" => '\\n', "\r" => '\\r', "\t" => '\\t'));
}

function metisbot_po_file($version, $language_code, array $entries)
{
    $out = "msgid \"\"\nmsgstr \"\"\n";
    $out .= '"Project-Id-Version: MetisBot AI Connector ' . $version . "\\n\"\n";
    $out .= "\"MIME-Version: 1.0\\n\"\n";
    $out .= "\"Content-Type: text/plain; charset=UTF-8\\n\"\n";
    $out .= "\"Content-Transfer-Encoding: 8bit\\n\"\n";
    if ($language_code !== '') {
        $out .= '"Language: ' . $language_code . "\\n\"\n";
        $out .= "\"Plural-Forms: nplurals=2; plural=(n > 1);\\n\"\n";
    }
    foreach ($entries as $msgid => $msgstr) {
        $out .= "\nmsgid \"" . metisbot_po_escape($msgid) . "\"\nmsgstr \"" . metisbot_po_escape($msgstr) . "\"\n";
    }
    return $out;
}

/** Little-endian GNU MO file (revision 0) without a hash table. */
function metisbot_mo_file($version, $language_code, array $entries)
{
    $header = 'Project-Id-Version: MetisBot AI Connector ' . $version . "\n"
        . "MIME-Version: 1.0\nContent-Type: text/plain; charset=UTF-8\nContent-Transfer-Encoding: 8bit\n"
        . 'Language: ' . $language_code . "\nPlural-Forms: nplurals=2; plural=(n > 1);\n";
    $pairs = array('' => $header);
    foreach ($entries as $msgid => $msgstr) {
        if ($msgstr !== '') {
            $pairs[$msgid] = $msgstr;
        }
    }
    uksort($pairs, 'strcmp');
    $count = count($pairs);
    $originals_offset = 28;
    $translations_offset = $originals_offset + 8 * $count;
    $strings_offset = $translations_offset + 8 * $count;
    $originals = '';
    $translations = '';
    $originals_table = '';
    $translations_table = '';
    $offset = $strings_offset;
    foreach (array_keys($pairs) as $msgid) {
        $originals_table .= pack('VV', strlen((string) $msgid), $offset);
        $originals .= $msgid . "\0";
        $offset += strlen((string) $msgid) + 1;
    }
    foreach ($pairs as $msgstr) {
        $translations_table .= pack('VV', strlen($msgstr), $offset);
        $translations .= $msgstr . "\0";
        $offset += strlen($msgstr) + 1;
    }
    return pack('VVVVVVV', 0x950412de, 0, $count, $originals_offset, $translations_offset, 0, 0)
        . $originals_table . $translations_table . $originals . $translations;
}

$files = array(
    'languages/metisbot-ai.pot' => metisbot_po_file($version, '', metisbot_gettext_entries($catalog, '')),
);
foreach (array('fa' => 'fa_IR', 'fr' => 'fr_FR') as $language => $code) {
    $entries = metisbot_gettext_entries($catalog, $language);
    $files['languages/metisbot-ai-' . $code . '.po'] = metisbot_po_file($version, $code, $entries);
    $files['languages/metisbot-ai-' . $code . '.mo'] = metisbot_mo_file($version, $code, $entries);
}

$check = in_array('--check', $argv, true);
$drift = array();
foreach ($files as $relative => $content) {
    $path = $root . '/' . $relative;
    if ($check) {
        if (!is_file($path) || file_get_contents($path) !== $content) {
            $drift[] = $relative;
        }
        continue;
    }
    file_put_contents($path, $content);
    echo "wrote {$relative}\n";
}
if ($check) {
    if ($drift) {
        echo 'DRIFT: ' . implode(', ', $drift) . "\nRESULT=FAIL\n";
        exit(1);
    }
    echo "RESULT=PASS\n";
}
exit(0);
