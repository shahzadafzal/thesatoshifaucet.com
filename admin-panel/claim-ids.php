<?php
// Strict claim-ID list, shared by the admin panel's bulk update and the scheduler's "only these IDs".
// Accepts ids and inclusive ranges separated by commas or spaces: "5919, 5927, 5940-5945". Any part that isn't
// an id or a range is an error, so a typo never runs half a list. Returns ['ids' => int[], 'error' => string].
function parse_claim_ids(string $input, int $max): array {
    $input = preg_replace('/\s*-\s*/', '-', trim($input));
    $ids = [];
    foreach (preg_split('/[\s,]+/', $input, -1, PREG_SPLIT_NO_EMPTY) as $part) {
        if (!preg_match('/^(\d{1,9})(?:-(\d{1,9}))?$/', $part, $m)) {
            return ['ids' => [], 'error' => "\"{$part}\" is not a claim ID or range."];
        }
        $from = min((int)$m[1], (int)($m[2] ?? $m[1]));
        $to   = max((int)$m[1], (int)($m[2] ?? $m[1]));
        if ($to - $from >= $max) {
            return ['ids' => [], 'error' => "The range {$part} is too big (max {$max} IDs at once)."];
        }
        for ($id = $from; $id <= $to; $id++) {
            $ids[$id] = $id;
        }
    }
    if (!$ids) {
        return ['ids' => [], 'error' => 'Enter at least one claim ID.'];
    }
    if (count($ids) > $max) {
        return ['ids' => [], 'error' => 'Too many IDs: ' . count($ids) . " (max {$max} at once)."];
    }
    return ['ids' => array_values($ids), 'error' => ''];
}
