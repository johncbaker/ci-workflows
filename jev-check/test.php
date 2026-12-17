<?php

// Self-check for check.php with made-up results, no Jev calls: php jev-check/test.php

$check = function (array $now, array $new, string $model = 'jev-2.0.0', ?string $command = null): array {
    $fake = tempnam(sys_get_temp_dir(), 'jev');
    file_put_contents($fake, '<?php file_put_contents(getenv("JEV_RESULTS"), json_encode(getenv("JEV_MODEL") && getenv("TYPESAFE_MODEL") === getenv("JEV_MODEL") ? '
        .var_export($new, true).' : '.var_export($now, true).')); exit(1);');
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
[$old, $next] = ['jev-1.0.0', 'jev-2.0.0'];

$expect('same results pass', $check([$case(true, $old)], [$case(true, $next)]), 0, 'Passes on both: 1');
$expect('a case that stops passing fails', $check([$case(true, $old)], [$case(false, $next)]), 1, '| Breaks | a | x | x | y |');
$expect('a case that already fails does not', $check([$case(false, $old)], [$case(false, $next)]), 0, 'Fails on both: 1');
$expect('a case that starts passing is reported', $check([$case(false, $old)], [$case(true, $next)]), 0, 'Fixed: 1');
$expect('an API error is not a pass', $check([$case(true, $old)], [['id' => 'a', 'error' => '503']]), 1, 'Not checked: 1');
$expect('the command must ask the model it is given', $check([$case(true, $old)], [$case(true, $old)]), 1, 'told to ask jev-2.0.0 but asked jev-1.0.0');
$expect('both runs need the same cases', $check([$case(true, $old)], [$case(true, $next, 'b')]), 1, 'different cases');
$expect('ids are unique', $check([$case(true, $old), $case(true, $old)], [$case(true, $next)]), 1, 'id of its own');
$expect('a command that crashes fails', $check([], [], $next, 'echo boom; exit 3'), 1, 'boom');
$expect('an alias is refused', $check([], [], 'jev-latest'), 2, 'not an alias');
echo "ok\n";
