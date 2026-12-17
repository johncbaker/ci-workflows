<?php

// Self-check for check.php with made-up results, no Jev calls: php jev-check/test.php

// $now and $new: the results each run writes, the last one repeating
$check = function (array $now, array $new, string $model = 'jev-2.0.0', ?string $command = null): array {
    $fake = tempnam(sys_get_temp_dir(), 'jev');
    file_put_contents($fake, '<?php $new = getenv("JEV_MODEL") && getenv("TYPESAFE_MODEL") === getenv("JEV_MODEL"); $runs = $new ? '.var_export($new, true).' : '.var_export($now, true).';
        $n = (int) @file_get_contents($count = __FILE__.($new ? ".new" : ".now")); file_put_contents($count, $n + 1);
        file_put_contents(getenv("JEV_RESULTS"), json_encode($runs[min($n, count($runs) - 1)])); exit(1);');
    // a model left in the shell must not leak into the "now" run
    exec('GITHUB_STEP_SUMMARY= JEV_MODEL=jev-9.9.9 php '.escapeshellarg(__DIR__.'/check.php').' '.escapeshellarg($model).' '.escapeshellarg($command ?? "php {$fake}").' 2>&1', $out, $code);

    return [$code, implode("\n", $out)];
};
$case = fn (bool $pass, string $model, string $id = 'a'): array => ['id' => $id, 'pass' => $pass, 'model' => $model, 'expect' => 'x', 'got' => $pass ? 'x' : 'y'];
$expect = function (string $what, array $got, int $code, string $text): void {
    if ($got[0] !== $code || ! str_contains($got[1], $text)) {
        fwrite(STDERR, "FAILED: {$what}\nexit {$got[0]}\n{$got[1]}\n");
        exit(1);
    }
};
$right = fn (string $model): array => [$case(true, $model)];
$wrong = fn (string $model): array => [$case(false, $model)];
[$old, $next] = ['jev-1.0.0', 'jev-2.0.0'];

$expect('same results pass', $check([$right($old)], [$right($next)]), 0, 'Same: 1');
$expect('a case that stops passing fails', $check([$right($old)], [$wrong($next)]), 1, '| Worse | a | x | 5/5: x | 0/5: y |');
$expect('one flip is ignored', $check([$right($old)], [$wrong($next), $right($next)]), 0, 'Same: 1');
$expect('two flips are not', $check([$right($old)], [$wrong($next), $wrong($next), $right($next)]), 1, '| 5/5: x | 3/5: y; x |');
$expect('a case that already fails is reported', $check([$wrong($old)], [$wrong($next)]), 0, 'Fails on both: 1');
$expect('a case that starts passing is reported', $check([$wrong($old)], [$right($next)]), 0, 'Better: 1');
$expect('an API error in any run is not a pass', $check([$right($old)], [[['id' => 'a', 'error' => '503']], $right($next)]), 1, 'Not checked: 1');
$expect('the command must ask the model it is given', $check([$right($old)], [$right($old)]), 1, 'told to ask jev-2.0.0 but asked jev-1.0.0');
$expect('every run needs the same cases', $check([$right($old)], [[$case(true, $next, 'b')]]), 1, 'different cases');
$expect('ids are unique', $check([[$case(true, $old), $case(true, $old)]], [$right($next)]), 1, 'id of its own');
$expect('a command that crashes fails', $check([], [], $next, 'echo boom; exit 3'), 1, 'boom');
$expect('an alias is refused', $check([], [], 'jev-latest'), 2, 'not an alias');
echo "ok\n";
