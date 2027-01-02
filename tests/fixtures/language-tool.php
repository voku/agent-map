<?php

declare(strict_types=1);

/** A program of a project that finds callers and renames for its own small language, see `LanguageTool`. */
$question = json_decode((string) stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($question) || !is_string($question['name'] ?? null) || !is_array($question['files'] ?? null) || !in_array($question['do'] ?? null, ['callers', 'rename'], true)) {
    fwrite(STDERR, 'This is no question.');
    exit(2);
}
$isRename = $question['do'] === 'rename';
$newName = $isRename && is_string($question['newName'] ?? null) ? $question['newName'] : '';
$uses = $places = $problems = [];
foreach (array_filter($question['files'], is_string(...)) as $file) {
    $text = (string) file_get_contents($file);
    preg_match_all('~\b' . $question['name'] . '\b~', $text, $names, PREG_OFFSET_CAPTURE);
    foreach ($names[0] as [, $at]) {
        $places[] = ['file' => $file, 'at' => $at, 'text' => $newName];
        if (!str_ends_with(substr($text, 0, $at), 'fn ')) {
            $uses[] = ['file' => $file, 'line' => substr_count($text, "\n", 0, $at) + 1];
        }
    }
    if ($isRename && preg_match('~^fn ' . $newName . '\b~m', $text) === 1) {
        $problems[] = $file . ' already has a ' . $newName . '.';
    }
}
echo json_encode($isRename ? ['places' => $places, 'unclear' => [], 'problems' => $problems] : ['uses' => $uses], JSON_THROW_ON_ERROR);
