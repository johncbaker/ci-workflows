<?php

/**
 * Runs an app's Jev cases on the model it uses now and on a new one, and fails if the new one breaks a case that
 * passes today.
 *
 *   php check.php jev-1.16.0 'php path/to/cases.php'
 *
 * The command is run once per model, at the same time. With JEV_MODEL and TYPESAFE_MODEL unset it must ask the app's
 * own pinned model; when they are set, that one. It writes a JSON list to the file named in JEV_RESULTS:
 *   {"id": "late_visit", "pass": true, "model": "jev-1.14.0", "expect": "handover", "got": "handover", "reason": null}
 * or {"id": "late_visit", "error": "503"} for a case Jev couldn't be asked. "model" is the one named in Jev's response.
 * The command's exit code is ignored: a case that already fails today is reported, but doesn't fail the check.
 */
[, $new, $command] = $argv + [1 => '', 2 => ''];
if (! preg_match('/^jev-\d+\.\d+\.\d+$/', $new) || $command === '') {
    fwrite(STDERR, "Usage: php check.php jev-X.Y.Z '<command>' (a versioned model, not an alias)\n");
    exit(2);
}

$runs = [];
foreach (['now' => [], 'new' => ['JEV_MODEL' => $new, 'TYPESAFE_MODEL' => $new]] as $run => $models) {
    $results = tempnam(sys_get_temp_dir(), 'jev');
    $log = tempnam(sys_get_temp_dir(), 'jev');
    $env = $models + ['JEV_RESULTS' => $results] + array_diff_key(getenv(), ['JEV_MODEL' => 0, 'TYPESAFE_MODEL' => 0]);
    $runs[$run] = [proc_open($command, [1 => ['file', $log, 'w'], 2 => ['redirect', 1]], $pipes, null, $env), $results, $log];
}
array_map(fn (array $run) => proc_close($run[0]), $runs);

$stop = function (string $problem, string $log): never {
    fwrite(STDERR, "{$problem}\n\n".substr((string) file_get_contents($log), -3000)."\n");
    exit(1);
};
$cases = $asked = [];
foreach ($runs as $run => [, $results, $log]) {
    $list = json_decode((string) file_get_contents($results), true);
    if (! is_array($list) || $list === []) {
        $stop("The command wrote no results ({$run}).", $log);
    }
    $cases[$run] = array_column($list, null, 'id');
    if (count($cases[$run]) !== count($list)) {
        $stop("Every case needs an id of its own ({$run}).", $log);
    }
    $asked[$run] = implode(', ', array_unique(array_column($list, 'model'))) ?: 'no answer';
}
// Without this, a command that ignores the model it is given would compare a model with itself and pass.
if (! in_array($asked['new'], [$new, 'no answer'], true)) {
    $stop("The command was told to ask {$new} but asked {$asked['new']}.", $runs['new'][2]);
}
if (array_diff_key($cases['now'], $cases['new']) + array_diff_key($cases['new'], $cases['now']) !== []) {
    $stop('The two runs had different cases.', $runs['new'][2]);
}

$count = ['Breaks' => 0, 'Not checked' => 0, 'Fixed' => 0, 'Fails on both' => 0, 'Passes on both' => 0];
$rows = '';
$cell = fn (array $case): string => strtr(isset($case['error']) ? "error: {$case['error']}" : ($case['got'] ?? '').(($case['reason'] ?? null) ? " ({$case['reason']})" : ''), ['|' => '\|', "\n" => ' ']);
foreach ($cases['now'] as $id => $now) {
    $then = $cases['new'][$id];
    $result = match (true) {
        isset($now['error']) || isset($then['error']) => 'Not checked',
        $now['pass'] && ! $then['pass'] => 'Breaks',
        ! $now['pass'] && $then['pass'] => 'Fixed',
        ! $now['pass'] => 'Fails on both',
        default => 'Passes on both',
    };
    $count[$result]++;
    if ($result !== 'Passes on both') {
        $rows .= "| {$result} | {$id} | ".($now['expect'] ?? $then['expect'] ?? '')." | {$cell($now)} | {$cell($then)} |\n";
    }
}

$failed = $count['Breaks'] + $count['Not checked'] > 0;
$report = "## Jev: {$asked['now']} to {$new}\n\n".($failed ? '**Failed.** ' : '**Passed.** ')
    .implode(', ', array_map(fn (string $result, int $n) => "{$result}: {$n}", array_keys($count), $count)).".\n"
    .($rows === '' ? '' : "\n| Result | Case | Expected | {$asked['now']} | {$new} |\n|---|---|---|---|---|\n{$rows}");
echo $report;
if (getenv('GITHUB_STEP_SUMMARY')) {
    file_put_contents(getenv('GITHUB_STEP_SUMMARY'), $report, FILE_APPEND);
}
exit((int) $failed);
