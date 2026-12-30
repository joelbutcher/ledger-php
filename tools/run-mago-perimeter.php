<?php

declare(strict_types=1);

/**
 * Wrapper around `mago guard`, for both the layering perimeter and the structural rules.
 *
 * `composer test:guard` calls this rather than mago directly, because a passing
 * exit code from mago is necessary but not sufficient: the rules are only
 * meaningful if they were actually *evaluated*. An unverified rule is not a
 * passing one.
 *
 * Five things are checked beyond mago's own verdict:
 *
 *  1. Every namespace in `guard.perimeter.layering` has at least one
 *     `[[guard.perimeter.rules]]` entry. This is a real, reproducible mistake:
 *     add a namespace to `layering` and forget the rule, and mago reports every
 *     dependency in it as "No matching architectural rule found" — a wall of
 *     errors that is tempting to silence by excluding the directory, which
 *     removes the check instead of satisfying it.
 *
 *  2. The perimeter and the structural rules are asked for by name, in two runs.
 *     A bare `mago guard` obeys `guard.mode`, and with `mode = "perimeter"` it
 *     skips the structural rules and still reports a clean run.
 *
 *  3. A clean run really said so. If mago exits 0 we require its success marker
 *     in the output, so a future version that changes exit-code semantics fails
 *     loudly here rather than silently reporting green. A run that found no files
 *     exits 0 as well, and has no marker.
 *
 *  4. A tripwire on "skip" in mago's output. Mago says it when the configuration
 *     has no perimeter or no structural rules, and when it cannot read a source
 *     directory, and it still exits 0.
 *
 *  5. Every structural rule still refuses something. Mago says nothing about a
 *     rule whose namespace no longer exists, or whose files are excluded. So each
 *     rule must govern at least one file, and must refuse an empty class planted in
 *     its namespace. The class goes in a temporary workspace that has a copy of
 *     `mago.toml`, never in this repository.
 *
 * Pass a directory as the first argument to guard another project root; the tests
 * in `tests/Tooling` do this.
 *
 * Exit codes: 0 pass, 1 a violation or a wrapper check failed.
 */

const SUCCESS_MARKER = 'No issues found';

/** The PSR-4 root that maps a rule's namespace to the directory it governs. */
const NAMESPACE_ROOT = 'JoelButcher\\Ledger\\';

const CANARY = 'GuardWrapperCanary';

$fail = static function (string $message): never {
    \fwrite(STDERR, "guard-wrapper: {$message}\n");
    exit(1);
};

/**
 * Extract the perimeter namespaces, the namespaces that have rules, and the
 * structural rules.
 *
 * Deliberately not a general TOML parser — it reads the specific constructs
 * this repo's `mago.toml` uses, and the checks below fail loudly when it finds
 * none of them rather than quietly reporting "all consistent" against nothing.
 *
 * @return array{layering: list<string>, ruled: list<string>, structural: list<array{on: string, musts: list<string>}>}
 */
$parse = static function (string $toml) use ($fail): array {
    if (\preg_match('/^layering\s*=\s*\[(.*?)^\]/ms', $toml, $block) !== 1) {
        $fail('could not find `layering = [...]` in mago.toml.');
    }

    \preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/', $block[1], $layeringMatches);
    \preg_match_all('/^namespace\s*=\s*"((?:[^"\\\\]|\\\\.)*)"/m', $toml, $ruleMatches);
    \preg_match_all('/^\[\[guard\.structural\.rules\]\]$(.*?)(?=^\[|\z)/ms', $toml, $structuralMatches);

    $structural = [];

    foreach ($structuralMatches[1] as $rule) {
        \preg_match('/^on\s*=\s*"((?:[^"\\\\]|\\\\.)*)"/m', $rule, $on);
        \preg_match_all('/^(must-[a-z-]+)\s*=/m', $rule, $musts);
        $structural[] = ['on' => \stripslashes($on[1] ?? ''), 'musts' => $musts[1]];
    }

    return [
        'layering' => \array_map(\stripslashes(...), $layeringMatches[1]),
        'ruled' => \array_map(\stripslashes(...), $ruleMatches[1]),
        'structural' => $structural,
    ];
};

$root = \rtrim($argv[1] ?? \dirname(__DIR__), '/');
$toml = @\file_get_contents("{$root}/mago.toml");

if ($toml === false) {
    $fail("could not read {$root}/mago.toml.");
}

['layering' => $layering, 'ruled' => $ruled, 'structural' => $structural] = $parse($toml);

if ($layering === []) {
    $fail('`layering` is empty — the perimeter would check nothing.');
}

$unruled = \array_values(\array_diff($layering, $ruled));

if ($unruled !== []) {
    $fail(
        'these namespaces are in `layering` but have no [[guard.perimeter.rules]] entry, so every '
        . "dependency in them will be reported as unmatched:\n  - "
        . \implode("\n  - ", $unruled),
    );
}

if ($structural === []) {
    $fail('mago.toml has no [[guard.structural.rules]] entry — the structural run would check nothing.');
}

/**
 * @return array{int, string} mago's exit code, and its stdout and stderr together
 */
$guard = static function (string $workspace, string ...$arguments) use ($root): array {
    // escapeshellarg, not escapeshellcmd: the latter leaves spaces unquoted, so a
    // checkout under a path containing one would split the command.
    $command = \sprintf(
        '%s --workspace %s guard %s 2>&1',
        \escapeshellarg("{$root}/vendor/bin/mago"),
        \escapeshellarg($workspace),
        \implode(' ', \array_map(\escapeshellarg(...), $arguments)),
    );
    \exec($command, $output, $exitCode);

    return [$exitCode, \implode("\n", $output)];
};

foreach (['--perimeter', '--structural'] as $kind) {
    [$exitCode, $rendered] = $guard($root, $kind);
    echo $rendered, "\n";

    if (\stripos($rendered, 'skip') !== false) {
        $fail(
            "mago reported skipped work for {$kind}. An unverified rule is not a passing one — "
            . 'investigate before trusting this run.',
        );
    }

    if ($exitCode !== 0) {
        exit(1);
    }

    if (!\str_contains($rendered, SUCCESS_MARKER)) {
        $fail(
            "mago exited 0 for {$kind} but did not report '"
            . SUCCESS_MARKER
            . "'. It found no files, or its output format has changed; the gate is not trustworthy until "
            . 'that is fixed.',
        );
    }
}

/**
 * Runs the structural rules over an empty class in `$namespace`, in a workspace of its own.
 *
 * @return array{int, string} see `$guard`
 */
$plant = static function (string $namespace, string $directory) use ($toml, $guard, $fail): array {
    $workspace = \sys_get_temp_dir() . '/guard-wrapper-' . \bin2hex(\random_bytes(8));
    $file = "{$workspace}/{$directory}/" . CANARY . '.php';
    $class = "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$namespace};\n\nclass " . CANARY . "\n{\n}\n";

    if (
        !\mkdir(\dirname($file), 0o700, true)
        || \file_put_contents("{$workspace}/mago.toml", $toml) === false
        || \file_put_contents($file, $class) === false
    ) {
        $fail("could not write the canary workspace {$workspace}.");
    }

    // In a GitHub workflow mago writes annotations by default. They name the rule in another way, and would
    // report the planted class on the pull request.
    $result = $guard($workspace, '--structural', '--reporting-format=medium');

    \unlink($file);
    \unlink("{$workspace}/mago.toml");

    for ($path = \dirname($file); \strlen($path) >= \strlen($workspace); $path = \dirname($path)) {
        \rmdir($path);
    }

    return $result;
};

foreach ($structural as ['on' => $on, 'musts' => $musts]) {
    if (!\str_starts_with($on, NAMESPACE_ROOT) || !\str_ends_with($on, '\\**') || $musts === []) {
        $fail("cannot verify the structural rule on '{$on}': it needs a namespace ending in \\** and a must-* key.");
    }

    $namespace = \substr($on, 0, -3);
    $directory = 'src/' . \str_replace('\\', '/', \substr($namespace, \strlen(NAMESPACE_ROOT)));
    $governed = \glob("{$root}/{$directory}/*.php");

    if ($governed === false || $governed === []) {
        $fail("the structural rule on '{$on}' governs no file: {$directory}/ has none.");
    }

    [$exitCode, $rendered] = $plant($namespace, $directory);

    foreach ($musts as $must) {
        if ($exitCode === 0 || !\str_contains($rendered, "[{$must}]")) {
            $fail(
                "the structural rule on '{$on}' did not refuse an empty class planted there for `{$must}`, "
                . "so it checks nothing. Mago said:\n{$rendered}",
            );
        }
    }
}

echo 'guard-wrapper: perimeter evaluated across ' . \count($layering) . " namespaces, all ruled.\n";
echo 'guard-wrapper: structural rules evaluated: ' . \count($structural) . ", each refusing a planted violation.\n";
exit(0);
