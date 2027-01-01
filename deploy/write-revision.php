<?php

use App\Helpers\GitRevision;

require __DIR__.'/../app/Helpers/GitRevision.php';

$root = dirname(__DIR__);
$file = __DIR__.'/revision';
if (is_link($file)) {
    throw new RuntimeException('Refusing to write a symlinked revision.');
}

// A checkout (including a linked worktree) takes precedence over build metadata.
$source = false;
if (!file_exists($root.'/.git')) {
    $source = getenv('SOURCE_VERSION');
} elseif (function_exists('proc_open')) {
    $process = proc_open(
        ['git', '--git-dir=.git', 'rev-parse', '--verify', 'HEAD^{commit}'],
        [1 => ['pipe', 'w']],
        $pipes,
        $root
    );
    if (is_resource($process)) {
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($process) === 0 && $output !== false) {
            $source = rtrim($output, "\r\n");
        }
    }
}

$revision = GitRevision::validate($source) ?? '';
if (file_put_contents($file, $revision, LOCK_EX) !== strlen($revision)) {
    throw new RuntimeException('Could not write the release revision.');
}
if ($revision === '') {
    fwrite(STDERR, "Git revision unavailable for this build.\n");
}
