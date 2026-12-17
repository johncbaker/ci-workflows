<?php

/**
 * Runs an app's Jev cases on the model it uses now and on a new one, and fails if the new one gets a case right less
 * often than today.
 *
 *   php check.php jev-1.16.0 'php path/to/cases.php'
 *
 * Jev's answers move a little between identical requests, enough to flip a case near a threshold, so every case is
 * asked RUNS times on each model and one flip either way is ignored.
 *
 * The command is run RUNS times per model, one run at a time so that runs can share a test database. With JEV_MODEL and TYPESAFE_MODEL unset it must ask the app's
 * own pinned model; when they are set, that one. It writes a JSON list to the file named in JEV_RESULTS:
 *   {"id": "late_visit", "pass": true, "model": "jev-1.14.0", "expect": "handover", "got": "handover", "reason": null}
 * or {"id": "late_visit", "error": "503"} for a case Jev couldn't be asked. "model" is the one named in Jev's response.
 * The command's exit code is ignored: a case that already fails today is reported, but doesn't fail the check.
 */
const RUNS = 5;

[, $new, $command] = $argv + [1 => '', 2 => ''];
if (! preg_match('/^jev-\d+\.\d+\.\d+$/', $new) || $command === '') {
    fwrite(STDERR, "Usage: php check.php jev-X.Y.Z '<command>' (a versioned model, not an alias)\n");
    exit(2);
}

$stop = function (string $problem, string $log): never {
    fwrite(STDERR, "{$problem}\n\n".substr((string) file_get_contents($log), -3000)."\n");
    exit(1);
};
$cases = ['now' => [], 'new' => []]; // model => case id => its result in each run
$asked = ['now' => [], 'new' => []];
for ($i = 0; $i < RUNS; $i++) {
    foreach (['now' => [], 'new' => ['JEV_MODEL' => $new, 'TYPESAFE_MODEL' => $new]] as $run => $models) {
        $results = tempnam(sys_get_temp_dir(), 'jev');
        $log = tempnam(sys_get_temp_dir(), 'jev');
        $env = $models + ['JEV_RESULTS' => $results] + array_diff_key(getenv(), ['JEV_MODEL' => 0, 'TYPESAFE_MODEL' => 0]);
        proc_close(proc_open($command, [1 => ['file', $log, 'w'], 2 => ['redirect', 1]], $pipes, null, $env));

        $list = json_decode((string) file_get_contents($results), true);
        if (! is_array($list) || $list === []) {
            $stop("The command wrote no results ({$run}).", $log);
        }
        $ids = array_column($list, 'id');
        if (count(array_unique($ids)) !== count($list)) {
            $stop("Every case needs an id of its own ({$run}).", $log);
        }
        $first ??= $ids;
        if (array_diff($first, $ids) + array_diff($ids, $first) !== []) {
            $stop('The runs had different cases.', $log);
        }
        $asked[$run] = array_unique([...$asked[$run], ...array_column($list, 'model')]);
        // Without this, a command that ignores the model it is given would compare a model with itself and pass.
        if ($run === 'new' && array_diff($asked['new'], [$new]) !== []) {
            $stop("The command was told to ask {$new} but asked ".implode(', ', $asked['new']).'.', $log);
        }
        foreach ($list as $case) {
            $cases[$run][$case['id']][] = $case;
        }
    }
}
$old = implode(', ', $asked['now']) ?: 'no answer';

$count = ['Worse' => 0, 'Not checked' => 0, 'Better' => 0, 'Fails on both' => 0, 'Same' => 0];
$rows = '';
$passes = fn (array $runs): int => count(array_filter($runs, fn (array $case) => ! isset($case['error']) && $case['pass']));
// "3/5: handover (Asked for a person); visit_time": how often it was right, and every different result
$cell = fn (array $runs): string => $passes($runs).'/'.RUNS.': '.strtr(implode('; ', array_unique(array_map(
    fn (array $case) => isset($case['error']) ? "error: {$case['error']}" : ($case['got'] ?? '').(($case['reason'] ?? null) ? " ({$case['reason']})" : ''), $runs))), ['|' => '\|', "\n" => ' ']);
foreach ($cases['now'] as $id => $now) {
    $then = $cases['new'][$id];
    $change = $passes($then) - $passes($now);
    $result = match (true) {
        array_filter([...$now, ...$then], fn (array $case) => isset($case['error'])) !== [] => 'Not checked',
        $change <= -2 => 'Worse',
        $change >= 2 => 'Better',
        $passes($now) + $passes($then) < RUNS => 'Fails on both',
        default => 'Same',
    };
    $count[$result]++;
    if ($result !== 'Same') {
        $rows .= "| {$result} | {$id} | ".($now[0]['expect'] ?? '')." | {$cell($now)} | {$cell($then)} |\n";
    }
}

$failed = $count['Worse'] + $count['Not checked'] > 0;
$report = "## Jev: {$old} to {$new}\n\n".($failed ? '**Failed.** ' : '**Passed.** ')
    .implode(', ', array_map(fn (string $result, int $n) => "{$result}: {$n}", array_keys($count), $count)).'. Each case asked '.RUNS." times on each model.\n"
    .($rows === '' ? '' : "\n| Result | Case | Expected | {$old} | {$new} |\n|---|---|---|---|---|\n{$rows}");
echo $report;
if (getenv('GITHUB_STEP_SUMMARY')) {
    file_put_contents(getenv('GITHUB_STEP_SUMMARY'), $report, FILE_APPEND);
}
exit((int) $failed);
